<?php

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Dataset;
use App\Modules\Core\Contracts\Events\BatchAccepted;
use App\Modules\Core\Contracts\InvoicePayments;
use App\Modules\Core\Infrastructure\Persistence\SapPaymentRecord;
use Carbon\CarbonImmutable;
use Tests\Modules\Core\Support\RobotBatches;

/*
 * The recaudos batch of the robot (etl/queries/recaudos.sql) in Core: the SAP
 * payments of SGX and SDC applied to invoices, kept by (company, payment,
 * line). Each batch is a moving window (the month so far plus the last 7
 * days of the previous one), so the payments add up batch after batch.
 */
beforeEach(function () {
    $this->robot = RobotBatches::install($this->app);

    // The closing snapshots of November, received at 2026-12-01 00:02.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:02:00', 'America/Bogota'));
    $this->robot->receivables(CompanyCode::SGX, '2026-12-01', [RobotBatches::receivable()]);
    $this->robot->receivables(CompanyCode::SDC, '2026-12-01', [RobotBatches::receivable()]);
});

/**
 * The payments of $company applied to invoice 1201 that the November
 * circularization subtracts.
 *
 * @return list<InvoicePayment>
 */
function paymentsOf1201(CompanyCode $company = CompanyCode::SGX): array
{
    return app(InvoicePayments::class)->appliedAfterClose($company, ['1201'], 2026, 11);
}

it('keeps the SAP payments of both companies from the recaudos batch', function (CompanyCode $company) {
    $this->robot->send(Dataset::Collections, $company, '2026-12-01', [RobotBatches::payment()]);

    $payments = paymentsOf1201($company);

    expect($payments)->toHaveCount(1)
        ->and($payments[0]->invoiceNumber)->toBe('1201')
        ->and($payments[0]->clientCode)->toBe('C900123456')
        ->and($payments[0]->paymentNumber)->toBe(5001)
        ->and($payments[0]->line)->toBe(0)
        ->and($payments[0]->paidOn->format('Y-m-d'))->toBe('2026-11-30')
        ->and($payments[0]->appliedAmount)->toBe(1_190_000.0)
        ->and($payments[0]->createdAt->format('Y-m-d H:i:s e'))->toBe('2026-12-01 14:00:00 America/Bogota')
        ->and(paymentsOf1201($company === CompanyCode::SGX ? CompanyCode::SDC : CompanyCode::SGX))->toBe([]);
})->with([CompanyCode::SGX, CompanyCode::SDC]);

it('leaves the same row when the same payment comes again', function () {
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-01', [RobotBatches::payment()]);
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-02', [RobotBatches::payment(['valor_aplicado' => '1000000.00'])]);

    expect(SapPaymentRecord::query()->count())->toBe(1)
        ->and(paymentsOf1201()[0]->appliedAmount)->toBe(1_000_000.0);
});

it('keeps the payments a newer window no longer brings', function () {
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-01', [RobotBatches::payment()]);
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-08', [
        RobotBatches::payment(['doc_entry_pago' => 9002, 'numero_pago' => 5002, 'numero_factura' => 1300]),
    ]);

    expect(SapPaymentRecord::query()->count())->toBe(2)
        ->and(paymentsOf1201())->toHaveCount(1);
});

it('stops counting a payment cancelled in SAP', function () {
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-01', [RobotBatches::payment()]);
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-02', [RobotBatches::payment(['estado_pago' => 'anulado'])]);

    expect(paymentsOf1201())->toBe([]);
});

it('never lets an older batch retried late undo a newer one', function () {
    $older = $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-01', [RobotBatches::payment()]);
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-02', [RobotBatches::payment(['estado_pago' => 'anulado'])]);

    event(new BatchAccepted($older));

    expect(paymentsOf1201())->toBe([]);
});

it('reads the creation time as HHMMSS in Bogotá, and leaves out a payment without it', function (mixed $date, mixed $time, ?string $createdAt) {
    $this->robot->send(Dataset::Collections, CompanyCode::SGX, '2026-12-01', [
        RobotBatches::payment(['fecha_creacion' => $date, 'hora_creacion' => $time]),
    ]);

    $stored = SapPaymentRecord::query()->sole();

    expect($stored->sap_created_at)->toBe($createdAt)
        ->and(paymentsOf1201())->toHaveCount($createdAt === null ? 0 : 1);
})->with([
    'morning, as an integer' => ['2026-12-01', 93005, '2026-12-01 09:30:05'],
    'evening, as text' => ['2026-12-01', '235959', '2026-12-01 23:59:59'],
    'just after midnight' => ['2026-12-01', 2500, '2026-12-01 00:25:00'],
    'no date' => [null, 140000, null],
    'no time' => ['2026-12-01', null, null],
    'not a time of day' => ['2026-12-01', 246000, null],
]);

it('ignores the other batches', function () {
    $this->robot->send(Dataset::Sales, CompanyCode::SGX, '2026-12-01', []);
    $this->robot->send(Dataset::Advisors, CompanyCode::SGX, '2026-12-01', [RobotBatches::advisor()]);

    expect(SapPaymentRecord::query()->count())->toBe(0);
});
