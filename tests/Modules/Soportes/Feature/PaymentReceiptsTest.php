<?php

use App\Models\User;
use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use App\Modules\Core\Contracts\PaymentReceipts;
use App\Modules\Soportes\Domain\ReceiptStatus;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use Carbon\CarbonImmutable;
use Tests\Fakes\FakePaymentReceipts;

/*
 * PaymentReceipts::byClose() (Core contract, implemented by Soportes): the
 * same cases run against Soportes' implementation, fed by the soportes
 * table, and against Tests\Fakes\FakePaymentReceipts, so the fake answers
 * as Soportes does.
 */

/**
 * A receipt as [company, client id, paid at, status, invoice numbers].
 *
 * @param  list<string>  $invoices
 * @return array{CompanyCode, int, string, ReceiptStatus, list<string>}
 */
function receiptSpec(int $clientId, string $paidAt = '2026-11-30', ReceiptStatus $status = ReceiptStatus::Pending, array $invoices = ['1001'], CompanyCode $company = CompanyCode::SGX): array
{
    return [$company, $clientId, $paidAt, $status, $invoices];
}

/**
 * Builds a PaymentReceipts that holds $specs, through Soportes or through
 * the fake. A reviewed receipt was reviewed on 2026-12-01 14:00 (Bogotá).
 *
 * @var array<string, Closure(list<array{CompanyCode, int, string, ReceiptStatus, list<string>}>): PaymentReceipts>
 */
dataset('payment receipts', [
    'Soportes, from the receipts table' => [function (array $specs): PaymentReceipts {
        $uploader = User::factory()->create();

        foreach ($specs as [$company, $clientId, $paidAt, $status, $invoices]) {
            $receipt = Receipt::query()->create([
                'company' => $company,
                'client_id' => $clientId,
                'client_code' => "C{$clientId}",
                'client_name' => 'Cliente de prueba SAS',
                'amount' => '25439478.50',
                'paid_at' => $paidAt,
                'status' => $status,
                'uploaded_by' => $uploader->id,
                'reviewed_by' => $status === ReceiptStatus::Pending ? null : $uploader->id,
                'reviewed_at' => $status === ReceiptStatus::Pending ? null : CarbonImmutable::parse('2026-12-01 14:00:00', 'America/Bogota'),
            ]);

            foreach ($invoices as $number) {
                $receipt->invoices()->create([
                    'document_number' => $number,
                    'document_type' => 'Factura',
                    'due_at' => '2026-10-01',
                    'balance' => '1000.00',
                    'days_overdue' => 60,
                ]);
            }
        }

        return app(PaymentReceipts::class);
    }],
    'the fake' => [function (array $specs): PaymentReceipts {
        $fake = new FakePaymentReceipts;

        foreach ($specs as $index => [$company, $clientId, $paidAt, $status, $invoices]) {
            $fake->add($company, new PaymentReceipt(
                id: $index + 1,
                clientId: $clientId,
                clientCode: "C{$clientId}",
                amount: 25439478.5,
                paidAt: CarbonImmutable::parse($paidAt, 'America/Bogota'),
                status: $status === ReceiptStatus::Applied ? PaymentReceiptStatus::Applied : PaymentReceiptStatus::Pending,
                reviewedAt: $status === ReceiptStatus::Pending ? null : CarbonImmutable::parse('2026-12-01 14:00:00', 'America/Bogota'),
                invoiceNumbers: $invoices,
            ), rejected: $status === ReceiptStatus::Rejected);
        }

        return $fake;
    }],
]);

/**
 * The client ids of $receipts, in order.
 *
 * @param  list<PaymentReceipt>  $receipts
 * @return list<int>
 */
function receiptClients(array $receipts): array
{
    return array_map(fn (PaymentReceipt $receipt): int => $receipt->clientId, $receipts);
}

$close = fn (): CarbonImmutable => CarbonImmutable::parse('2026-11-30', 'America/Bogota');

it('gives the pending and applied receipts paid on or before the close, never the rejected ones', function (Closure $receipts) use ($close) {
    $found = $receipts([
        receiptSpec(1, '2026-11-30', ReceiptStatus::Pending),
        receiptSpec(2, '2026-11-12', ReceiptStatus::Applied),
        receiptSpec(3, '2026-11-20', ReceiptStatus::Rejected),
    ])->byClose(CompanyCode::SGX, $close());

    expect(receiptClients($found))->toBe([2, 1]);
})->with('payment receipts');

it('leaves out the receipts paid after the close', function (Closure $receipts) use ($close) {
    $found = $receipts([
        receiptSpec(1, '2026-11-30'),
        receiptSpec(2, '2026-12-01'),
    ])->byClose(CompanyCode::SGX, $close());

    expect(receiptClients($found))->toBe([1]);
})->with('payment receipts');

it('compares the close as a calendar day in Bogotá, whatever its time or zone', function (Closure $receipts) {
    $service = $receipts([receiptSpec(1, '2026-11-30'), receiptSpec(2, '2026-12-01')]);

    expect(receiptClients($service->byClose(CompanyCode::SGX, CarbonImmutable::parse('2026-11-30 23:59:59', 'America/Bogota'))))->toBe([1])
        ->and(receiptClients($service->byClose(CompanyCode::SGX, CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC'))))->toBe([1])
        ->and(receiptClients($service->byClose(CompanyCode::SGX, CarbonImmutable::parse('2026-11-30 00:00:00', 'America/Bogota'))))->toBe([1]);
})->with('payment receipts');

it('gives only the receipts of the company asked for', function (Closure $receipts) use ($close) {
    $service = $receipts([
        receiptSpec(1, '2026-11-30', company: CompanyCode::SGX),
        receiptSpec(2, '2026-11-30', company: CompanyCode::SDC),
    ]);

    expect(receiptClients($service->byClose(CompanyCode::SGX, $close())))->toBe([1])
        ->and(receiptClients($service->byClose(CompanyCode::SDC, $close())))->toBe([2]);
})->with('payment receipts');

it('orders the receipts by payment date and then by receipt', function (Closure $receipts) use ($close) {
    $found = $receipts([
        receiptSpec(1, '2026-11-30'),
        receiptSpec(2, '2026-11-05'),
        receiptSpec(3, '2026-11-30'),
    ])->byClose(CompanyCode::SGX, $close());

    expect(receiptClients($found))->toBe([2, 1, 3]);
})->with('payment receipts');

it('gives each receipt with its client, amount, dates, status and invoices', function (Closure $receipts) use ($close) {
    [$pending, $applied] = $receipts([
        receiptSpec(41, '2026-11-29', ReceiptStatus::Pending, ['1001', '1002']),
        receiptSpec(42, '2026-11-30', ReceiptStatus::Applied, []),
    ])->byClose(CompanyCode::SGX, $close());

    expect($pending->id)->toBeInt()
        ->and($pending->clientId)->toBe(41)
        ->and($pending->clientCode)->toBe('C41')
        ->and($pending->amount)->toBe(25439478.5)
        ->and($pending->paidAt->format('Y-m-d'))->toBe('2026-11-29')
        ->and($pending->paidAt->timezone->getName())->toBe('America/Bogota')
        ->and($pending->status)->toBe(PaymentReceiptStatus::Pending)
        ->and($pending->reviewedAt)->toBeNull()
        ->and($pending->invoiceNumbers)->toBe(['1001', '1002'])
        ->and($applied->clientId)->toBe(42)
        ->and($applied->status)->toBe(PaymentReceiptStatus::Applied)
        ->and($applied->reviewedAt?->equalTo(CarbonImmutable::parse('2026-12-01 14:00:00', 'America/Bogota')))->toBeTrue()
        ->and($applied->invoiceNumbers)->toBe([]);
})->with('payment receipts');

it('gives no receipts when the company has none by the close', function (Closure $receipts) use ($close) {
    expect($receipts([receiptSpec(1, '2026-12-02')])->byClose(CompanyCode::SGX, $close()))->toBe([]);
})->with('payment receipts');

it('binds the contract to Soportes', function () {
    expect(app(PaymentReceipts::class))->toBeInstanceOf(PaymentReceipts::class)
        ->and(app(PaymentReceipts::class))->not->toBeInstanceOf(FakePaymentReceipts::class);
});
