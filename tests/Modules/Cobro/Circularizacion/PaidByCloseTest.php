<?php

use App\Modules\Cobro\Circularizacion\PaidByClose;
use App\Modules\Cobro\Circularizacion\PaidInvoice;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;
use Tests\Fakes\FakeInvoicePayments;
use Tests\Fakes\Make;

/*
 * PaidByClose: the circularization of the close of November 2026 takes off
 * each invoice the SAP payments dated on or before 2026-11-30 that SAP
 * created after the closing snapshot (received 2026-12-01 00:02, Bogotá).
 */

beforeEach(function () {
    $this->payments = (new FakeInvoicePayments)
        ->closeTakenAt(CompanyCode::SGX, 2026, 11, CarbonImmutable::parse('2026-12-01 00:02', 'America/Bogota'))
        ->closeTakenAt(CompanyCode::SDC, 2026, 11, CarbonImmutable::parse('2026-12-01 00:05', 'America/Bogota'));
    $this->close = CarbonImmutable::parse('2026-11-30', 'America/Bogota');
});

/**
 * A payment of $clientCode applied to invoice $invoiceNumber.
 */
function cobroSapPayment(string $invoiceNumber, float $amount, string $clientCode = 'CN0192', string $paidOn = '2026-11-30', string $createdAt = '2026-12-01 14:00', int $paymentNumber = 5001, int $line = 0): InvoicePayment
{
    return new InvoicePayment(
        invoiceNumber: $invoiceNumber,
        clientCode: $clientCode,
        paymentNumber: $paymentNumber,
        line: $line,
        paidOn: CarbonImmutable::parse($paidOn, 'America/Bogota'),
        appliedAmount: $amount,
        createdAt: CarbonImmutable::parse($createdAt, 'America/Bogota'),
    );
}

/**
 * An SAP invoice (document type 13) of client 1.
 */
function cobroSapInvoice(string $number, float $balance, string $dueAt = '2026-10-10', string $type = '13', CompanyCode $company = CompanyCode::SGX): Invoice
{
    return Make::invoice(
        company: $company,
        clientId: 1,
        documentNumber: $number,
        documentType: $type,
        dueAt: CarbonImmutable::parse($dueAt, 'America/Bogota'),
        amount: $balance,
        balance: $balance,
    );
}

/**
 * The balances PaidByClose leaves for client 1 (code $clientCode).
 *
 * @param  list<Invoice>  $items
 * @return list<array{string, float}>
 */
function cobroPaidByClose(InvoicePayments $payments, array $items, string $clientCode = 'CN0192', CompanyCode $company = CompanyCode::SGX, ?CarbonImmutable $close = null): array
{
    $left = (new PaidByClose($payments))->subtract($company, $close ?? test()->close, [1 => ['code' => $clientCode, 'items' => $items]]);

    return array_map(fn (Invoice $invoice): array => [$invoice->documentNumber, $invoice->balance], $left['items'][1]);
}

/**
 * What PaidByClose took off client 1, per payment line: [invoice, payment
 * number, line, cents].
 *
 * @param  list<Invoice>  $items
 * @return list<array{string, int, int, int}>
 */
function cobroPaidLines(InvoicePayments $payments, array $items): array
{
    $result = (new PaidByClose($payments))->subtract(CompanyCode::SGX, test()->close, [1 => ['code' => 'CN0192', 'items' => $items]]);

    return array_map(fn (PaidInvoice $paid): array => [$paid->invoiceNumber, $paid->paymentNumber, $paid->line, $paid->cents], $result['paid']);
}

it('takes out an invoice paid in full on the close and applied after the snapshot', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000), cobroSapInvoice('2002', 400_000)]))
        ->toBe([['2002', 400_000.0]]);
});

it('leaves an invoice paid after the close as it is', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000, paidOn: '2026-12-01'));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)]))->toBe([['2001', 1_500_000.0]]);
});

it('does not subtract a payment SAP created before the snapshot, which the snapshot already reflects', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000, createdAt: '2026-11-30 16:00'));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)]))->toBe([['2001', 1_500_000.0]]);
});

it('shows the rest of a partly paid invoice', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 600_000));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)]))->toBe([['2001', 900_000.0]]);
});

it('takes a payment off the installments of an invoice, oldest due date first', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_000_000, line: 0))
        ->add(CompanyCode::SGX, cobroSapPayment('2001', 500_000, line: 1));

    // Listed out of due order: the order of the mail stays.
    expect(cobroPaidByClose($this->payments, [
        cobroSapInvoice('2001', 1_000_000, dueAt: '2026-10-10'),
        cobroSapInvoice('2001', 1_000_000, dueAt: '2026-09-10'),
        cobroSapInvoice('2001', 1_000_000, dueAt: '2026-11-10'),
    ]))->toBe([['2001', 500_000.0], ['2001', 1_000_000.0]]);
});

it('does not take a payment of another client with the same invoice number', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000, clientCode: 'CN0500'));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)]))->toBe([['2001', 1_500_000.0]]);
});

it('leaves a credit note with the paid invoice number untouched', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', -200_000, type: '14'), cobroSapInvoice('2001', 1_500_000)]))
        ->toBe([['2001', -200_000.0]]);
});

it('subtracts in exact cents and takes out an invoice left at 0.00', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 0.1, line: 0))
        ->add(CompanyCode::SGX, cobroSapPayment('2001', 0.2, line: 1))
        ->add(CompanyCode::SGX, cobroSapPayment('2002', 100.1));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 0.3), cobroSapInvoice('2002', 250.35)]))
        ->toBe([['2002', 150.25]]);
});

it('never leaves a negative balance nor carries an overpayment to another invoice', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 2_000_000));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000), cobroSapInvoice('2002', 400_000)]))
        ->toBe([['2002', 400_000.0]]);
});

it('keeps an installment with a negative balance of a paid invoice as it is', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 400_000));

    expect(cobroPaidByClose($this->payments, [
        cobroSapInvoice('2001', -50_000, dueAt: '2026-09-10'),
        cobroSapInvoice('2001', 1_000_000, dueAt: '2026-10-10'),
    ]))->toBe([['2001', -50_000.0], ['2001', 600_000.0]]);
});

it('reads the payments of the company of the close', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000))
        ->add(CompanyCode::SDC, cobroSapPayment('2001', 700_000, createdAt: '2026-12-02 08:00'));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_000_000, company: CompanyCode::SDC)], company: CompanyCode::SDC))
        ->toBe([['2001', 300_000.0]]);
});

it('subtracts nothing for a cutoff that is not a month end', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000));

    expect(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)], close: CarbonImmutable::parse('2026-11-20', 'America/Bogota')))
        ->toBe([['2001', 1_500_000.0]]);
});

it('asks for the payments once for every client of the company', function () {
    $counting = new class($this->payments) implements InvoicePayments
    {
        /** @var list<list<string>> */
        public array $calls = [];

        public function __construct(private readonly InvoicePayments $inner) {}

        public function appliedAfterClose(CompanyCode $company, array $invoiceNumbers, int $year, int $month): array
        {
            $this->calls[] = $invoiceNumbers;

            return $this->inner->appliedAfterClose($company, $invoiceNumbers, $year, $month);
        }
    };
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_500_000))
        ->add(CompanyCode::SGX, cobroSapPayment('3001', 100_000, clientCode: 'CN0500'));

    $left = (new PaidByClose($counting))->subtract(CompanyCode::SGX, $this->close, [
        1 => ['code' => 'CN0192', 'items' => [cobroSapInvoice('2001', 1_500_000)]],
        2 => ['code' => 'CN0500', 'items' => [cobroSapInvoice('3001', 300_000), cobroSapInvoice('3002', -50_000, type: '14')]],
        3 => ['code' => 'CN0600', 'items' => []],
    ]);

    expect($counting->calls)->toBe([['2001', '3001']])
        ->and($left['items'][1])->toBe([])
        ->and(array_map(fn (Invoice $invoice): float => $invoice->balance, $left['items'][2]))->toBe([200_000.0, -50_000.0])
        ->and($left['items'][3])->toBe([])
        ->and(array_map(fn (PaidInvoice $paid): array => [$paid->clientId, $paid->clientCode, $paid->invoiceNumber], $left['paid']))
        ->toBe([[1, 'CN0192', '2001'], [2, 'CN0500', '3001']]);
});

it('reports what each payment took off, adding up to the subtraction', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 250_000.25, paymentNumber: 5001))
        ->add(CompanyCode::SGX, cobroSapPayment('2001', 149_999.75, paymentNumber: 5002));

    expect(cobroPaidLines($this->payments, [cobroSapInvoice('2001', 1_500_000)]))
        ->toBe([['2001', 5001, 0, 25_000_025], ['2001', 5002, 0, 14_999_975]])
        ->and(cobroPaidByClose($this->payments, [cobroSapInvoice('2001', 1_500_000)]))->toBe([['2001', 1_100_000.0]]);
});

it('reports only what an overpayment could take off, in payment order', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 1_000_000, paidOn: '2026-11-28', paymentNumber: 5001))
        ->add(CompanyCode::SGX, cobroSapPayment('2001', 1_000_000, paidOn: '2026-11-30', paymentNumber: 5002))
        ->add(CompanyCode::SGX, cobroSapPayment('2001', 300_000, paidOn: '2026-11-30', paymentNumber: 5003));

    expect(cobroPaidLines($this->payments, [cobroSapInvoice('2001', 1_500_000)]))
        ->toBe([['2001', 5001, 0, 100_000_000], ['2001', 5002, 0, 50_000_000]]);
});

it('reports nothing taken off a credit note or an over-applied installment', function () {
    $this->payments->add(CompanyCode::SGX, cobroSapPayment('2001', 400_000));

    expect(cobroPaidLines($this->payments, [cobroSapInvoice('2001', -50_000), cobroSapInvoice('2001', -10_000, type: '14')]))->toBe([]);
});
