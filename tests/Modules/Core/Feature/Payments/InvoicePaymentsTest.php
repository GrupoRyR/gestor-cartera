<?php

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Dataset;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;
use Tests\Fakes\FakeInvoicePayments;
use Tests\Modules\Core\Support\RobotBatches;

/*
 * InvoicePayments::appliedTo() (docs/arquitectura.md, Core contracts): the
 * same cases run against Core's implementation, fed by the robot's recaudos
 * batch, and against Tests\Fakes\FakeInvoicePayments, so the fake answers
 * as Core does. The circularization of 2026-11-30 asks for the payments
 * dated up to the close and created after the snapshot of 12-01 00:02.
 */

/**
 * A payment as [company, invoice, payment number, paid on, created at, cancelled].
 *
 * @return array{CompanyCode, string, int, string, string, bool}
 */
function paymentSpec(string $invoice, int $number, string $paidOn = '2026-11-30', string $createdAt = '2026-12-01 14:00:00', bool $cancelled = false, CompanyCode $company = CompanyCode::SGX): array
{
    return [$company, $invoice, $number, $paidOn, $createdAt, $cancelled];
}

/**
 * Builds an InvoicePayments that holds $specs, through Core or through the fake.
 *
 * @var array<string, Closure(list<array{CompanyCode, string, int, string, string, bool}>): InvoicePayments>
 */
dataset('invoice payments', [
    'Core, from the recaudos batch' => [function (array $specs): InvoicePayments {
        $robot = RobotBatches::install(app());

        foreach ($specs as $index => [$company, $invoice, $number, $paidOn, $createdAt, $cancelled]) {
            $created = CarbonImmutable::parse($createdAt, 'America/Bogota');
            $robot->send(Dataset::Collections, $company, '2026-12-07', [RobotBatches::payment([
                'doc_entry_pago' => 9000 + $index,
                'numero_pago' => $number,
                'numero_factura' => (int) $invoice,
                'fecha_pago' => $paidOn,
                'estado_pago' => $cancelled ? 'anulado' : 'vigente',
                'valor_aplicado' => '1000.00',
                'fecha_creacion' => $created->format('Y-m-d'),
                'hora_creacion' => (int) $created->format('His'),
            ])]);
        }

        return app(InvoicePayments::class);
    }],
    'the fake' => [function (array $specs): InvoicePayments {
        $fake = new FakeInvoicePayments;

        foreach ($specs as [$company, $invoice, $number, $paidOn, $createdAt, $cancelled]) {
            $fake->add($company, new InvoicePayment(
                invoiceNumber: $invoice,
                paymentNumber: $number,
                line: 0,
                paidOn: CarbonImmutable::parse($paidOn, 'America/Bogota'),
                appliedAmount: 1000.0,
                createdAt: CarbonImmutable::parse($createdAt, 'America/Bogota'),
            ), $cancelled);
        }

        return $fake;
    }],
]);

/**
 * The payment numbers appliedTo() returns for the close of 2026-11-30.
 *
 * @param  list<string>  $invoices
 * @return list<int>
 */
function closePaymentNumbers(InvoicePayments $payments, array $invoices, CompanyCode $company = CompanyCode::SGX): array
{
    return array_map(
        fn (InvoicePayment $payment): int => $payment->paymentNumber,
        $payments->appliedTo(
            $company,
            $invoices,
            CarbonImmutable::parse('2026-11-30', 'America/Bogota'),
            CarbonImmutable::parse('2026-12-01 00:02:00', 'America/Bogota'),
        ),
    );
}

it('gives the payments made by the close and created after the snapshot', function (Closure $holding) {
    $payments = $holding([
        paymentSpec('1201', 5003, '2026-11-30', '2026-12-01 14:00:00'),
        paymentSpec('1201', 5001, '2026-11-28', '2026-12-01 09:00:00'),
        paymentSpec('1202', 5002, '2026-11-30', '2026-12-01 00:02:01'),
    ]);

    expect(closePaymentNumbers($payments, ['1201', '1202']))->toBe([5001, 5002, 5003]);
})->with('invoice payments');

it('leaves out what the snapshot already had, what came after the close and what was cancelled', function (Closure $holding) {
    $payments = $holding([
        // Created before the snapshot: the snapshot already subtracted it.
        paymentSpec('1201', 5001, '2026-11-30', '2026-11-30 16:00:00'),
        // Created at the very moment of the snapshot: not after it.
        paymentSpec('1201', 5002, '2026-11-30', '2026-12-01 00:02:00'),
        // Dated after the close: it belongs to December.
        paymentSpec('1201', 5003, '2026-12-01', '2026-12-01 14:00:00'),
        paymentSpec('1201', 5004, '2026-11-30', '2026-12-01 14:00:00', cancelled: true),
        // Another invoice and another company.
        paymentSpec('1300', 5005),
        paymentSpec('1201', 5006, company: CompanyCode::SDC),
    ]);

    expect(closePaymentNumbers($payments, ['1201']))->toBe([])
        ->and(closePaymentNumbers($payments, ['1201'], CompanyCode::SDC))->toBe([5006]);
})->with('invoice payments');

it('gives nothing for an empty list of invoices', function (Closure $holding) {
    $payments = $holding([paymentSpec('1201', 5001)]);

    expect(closePaymentNumbers($payments, []))->toBe([]);
})->with('invoice payments');
