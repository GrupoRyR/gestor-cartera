<?php

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Dataset;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;
use Tests\Fakes\FakeInvoicePayments;
use Tests\Modules\Core\Support\RobotBatches;

/*
 * InvoicePayments::appliedAfterClose() (docs/arquitectura.md, Core
 * contracts): the same cases run against Core's implementation, fed by the
 * robot's cartera and recaudos batches, and against
 * Tests\Fakes\FakeInvoicePayments, so the fake answers as Core does. The
 * closing snapshot of November is received at 2026-12-01 00:02.
 */

/**
 * A payment as [company, invoice, payment number, paid on, created at, cancelled, applied amount].
 *
 * @return array{CompanyCode, string, int, string, string, bool, string}
 */
function paymentSpec(string $invoice, int $number, string $paidOn = '2026-11-30', string $createdAt = '2026-12-01 14:00:00', bool $cancelled = false, CompanyCode $company = CompanyCode::SGX, string $amount = '1000.00'): array
{
    return [$company, $invoice, $number, $paidOn, $createdAt, $cancelled, $amount];
}

/**
 * Builds an InvoicePayments that holds $specs and, for each company in
 * $closes, the November closing snapshot, through Core or through the fake.
 *
 * @var array<string, Closure(list<array{CompanyCode, string, int, string, string, bool, string}>, list<CompanyCode>): InvoicePayments>
 */
dataset('invoice payments', [
    'Core, from the robot batches' => [function (array $specs, array $closes = [CompanyCode::SGX, CompanyCode::SDC]): InvoicePayments {
        $robot = RobotBatches::install(app());
        test()->travelTo(CarbonImmutable::parse('2026-12-01 00:02:00', 'America/Bogota'));

        foreach ($closes as $company) {
            $robot->receivables($company, '2026-12-01', [RobotBatches::receivable()]);
        }

        foreach ($specs as $index => [$company, $invoice, $number, $paidOn, $createdAt, $cancelled, $amount]) {
            $created = CarbonImmutable::parse($createdAt, 'America/Bogota');
            $robot->send(Dataset::Collections, $company, '2026-12-07', [RobotBatches::payment([
                'doc_entry_pago' => 9000 + $index,
                'numero_pago' => $number,
                'numero_factura' => (int) $invoice,
                'fecha_pago' => $paidOn,
                'estado_pago' => $cancelled ? 'anulado' : 'vigente',
                'valor_aplicado' => $amount,
                'fecha_creacion' => $created->format('Y-m-d'),
                'hora_creacion' => (int) $created->format('His'),
            ])]);
        }

        return app(InvoicePayments::class);
    }],
    'the fake' => [function (array $specs, array $closes = [CompanyCode::SGX, CompanyCode::SDC]): InvoicePayments {
        $fake = new FakeInvoicePayments;

        foreach ($closes as $company) {
            $fake->closeTakenAt($company, 2026, 11, CarbonImmutable::parse('2026-12-01 00:02:00', 'America/Bogota'));
        }

        foreach ($specs as [$company, $invoice, $number, $paidOn, $createdAt, $cancelled, $amount]) {
            $fake->add($company, new InvoicePayment(
                invoiceNumber: $invoice,
                clientCode: 'C900123456',
                paymentNumber: $number,
                line: 0,
                paidOn: CarbonImmutable::parse($paidOn, 'America/Bogota'),
                appliedAmount: (float) $amount,
                createdAt: CarbonImmutable::parse($createdAt, 'America/Bogota'),
            ), $cancelled);
        }

        return $fake;
    }],
]);

/**
 * The payment numbers the November circularization subtracts.
 *
 * @param  list<string>  $invoices
 * @return list<int>
 */
function novemberPaymentNumbers(InvoicePayments $payments, array $invoices, CompanyCode $company = CompanyCode::SGX): array
{
    return array_map(
        fn (InvoicePayment $payment): int => $payment->paymentNumber,
        $payments->appliedAfterClose($company, $invoices, 2026, 11),
    );
}

it('gives the payments made by the close and created after the snapshot', function (Closure $holding) {
    $payments = $holding([
        paymentSpec('1201', 5003, '2026-11-30', '2026-12-01 14:00:00'),
        paymentSpec('1201', 5001, '2026-11-28', '2026-12-01 09:00:00'),
        paymentSpec('1202', 5002, '2026-11-30', '2026-12-01 00:02:01'),
    ]);

    expect(novemberPaymentNumbers($payments, ['1201', '1202']))->toBe([5001, 5002, 5003]);
})->with('invoice payments');

it('leaves out what the snapshot already had, what came after the close and what was cancelled', function (Closure $holding) {
    $payments = $holding([
        // Created before the snapshot: the snapshot already subtracted it.
        paymentSpec('1201', 5001, '2026-11-30', '2026-11-30 16:00:00'),
        // Created at the very moment the snapshot was received: not after it.
        paymentSpec('1201', 5002, '2026-11-30', '2026-12-01 00:02:00'),
        // Dated after the close: it belongs to December.
        paymentSpec('1201', 5003, '2026-12-01', '2026-12-01 14:00:00'),
        paymentSpec('1201', 5004, '2026-11-30', '2026-12-01 14:00:00', cancelled: true),
        // Another invoice and another company.
        paymentSpec('1300', 5005),
        paymentSpec('1201', 5006, company: CompanyCode::SDC),
    ]);

    expect(novemberPaymentNumbers($payments, ['1201']))->toBe([])
        ->and(novemberPaymentNumbers($payments, ['1201'], CompanyCode::SDC))->toBe([5006]);
})->with('invoice payments');

it('leaves out reversals: lines applying nothing or a negative amount', function (Closure $holding) {
    $payments = $holding([
        paymentSpec('1201', 5001, amount: '-1000.00'),
        paymentSpec('1201', 5002, amount: '0.00'),
        paymentSpec('1201', 5003, amount: '0.01'),
    ]);

    expect(novemberPaymentNumbers($payments, ['1201']))->toBe([5003]);
})->with('invoice payments');

it('gives nothing without the closing snapshot of the month, or for no invoices', function (Closure $holding) {
    $payments = $holding([paymentSpec('1201', 5001), paymentSpec('1201', 5002, company: CompanyCode::SDC)], [CompanyCode::SGX]);

    expect(novemberPaymentNumbers($payments, []))->toBe([])
        ->and(novemberPaymentNumbers($payments, ['1201'], CompanyCode::SDC))->toBe([])
        ->and($payments->appliedAfterClose(CompanyCode::SGX, ['1201'], 2026, 10))->toBe([]);
})->with('invoice payments');

it('refuses a month out of range', function (Closure $holding) {
    expect(fn () => $holding([])->appliedAfterClose(CompanyCode::SGX, ['1201'], 2026, 13))
        ->toThrow(InvalidArgumentException::class);
})->with('invoice payments');
