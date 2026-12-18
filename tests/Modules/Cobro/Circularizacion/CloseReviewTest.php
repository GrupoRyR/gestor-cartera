<?php

use App\Modules\Cobro\Circularizacion\CircularizationRun;
use App\Modules\Cobro\Circularizacion\CloseReview;
use App\Modules\Cobro\Circularizacion\PaidInvoice;
use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Runs\RunPlanner;
use App\Modules\Core\Contracts\Data\ClientDetail;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use Carbon\CarbonImmutable;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;

/*
 * The review of the close of November 2026 that the circularization
 * preview shows next to its plan: what the SAP payments took off, and the
 * supports dated by the close of clients still in the mail.
 *
 * - pagado (CN0192): two invoices paid in full on 11-30;
 * - parcial (CN0300): invoice 3001, paid 250,000 and 150,000 of 1,000,000;
 * - intacto (CN0500): invoices 5001 and 5002, no payment.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-11-30', 'America/Bogota');
    $this->close = CarbonImmutable::parse('2026-11-30', 'America/Bogota');

    $this->pagado = cobroReviewClient('CN0192', 'Cliente Pagado SAS', [['2001', 1_500_000], ['2002', 800_000]]);
    $this->parcial = cobroReviewClient('CN0300', 'Cliente Parcial SAS', [['3001', 1_000_000]]);
    $this->intacto = cobroReviewClient('CN0500', 'Cliente Intacto SAS', [['5001', 700_000], ['5002', 300_000]]);
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());

    $this->fakes->invoicePayments
        ->closeTakenAt(CompanyCode::SGX, 2026, 11, CarbonImmutable::parse('2026-12-01 00:02', 'America/Bogota'))
        ->add(CompanyCode::SGX, cobroReviewPayment('2001', 'CN0192', 1_500_000, 7001))
        ->add(CompanyCode::SGX, cobroReviewPayment('2002', 'CN0192', 800_000, 7001, line: 1))
        ->add(CompanyCode::SGX, cobroReviewPayment('3001', 'CN0300', 250_000, 7002))
        ->add(CompanyCode::SGX, cobroReviewPayment('3001', 'CN0300', 150_000, 7003));
});

/**
 * An SGX client with its SAP invoices (type 13), each [number, balance].
 *
 * @param  list<array{string, int}>  $invoices
 */
function cobroReviewClient(string $code, string $name, array $invoices): ClientDetail
{
    $total = array_sum(array_map(fn (array $invoice): int => $invoice[1], $invoices));
    $client = Make::clientDetail(
        Make::client(code: $code, name: $name, balance: $total, overdue: $total, maxDaysOverdue: 30),
        contacts: [Make::contact(email: strtolower($code).'@cliente.example', isPrimary: true)],
    );

    test()->fakes->cartera->addClient($client, ...array_map(fn (array $invoice): Invoice => Make::invoice(
        clientId: $client->summary->id,
        documentNumber: $invoice[0],
        documentType: '13',
        amount: $invoice[1],
        daysOverdue: 30,
    ), $invoices));

    return $client;
}

function cobroReviewPayment(string $invoiceNumber, string $clientCode, float $amount, int $paymentNumber, int $line = 0): InvoicePayment
{
    return new InvoicePayment(
        invoiceNumber: $invoiceNumber,
        clientCode: $clientCode,
        paymentNumber: $paymentNumber,
        line: $line,
        paidOn: CarbonImmutable::parse('2026-11-30', 'America/Bogota'),
        appliedAmount: $amount,
        createdAt: CarbonImmutable::parse('2026-12-01 14:00', 'America/Bogota'),
    );
}

/**
 * A support of $client paid on $paidOn for $invoiceNumbers; an applied one
 * is reviewed at $reviewedAt, by default at 15:00 the day it was paid.
 *
 * @param  list<string>  $invoiceNumbers
 */
function cobroReviewReceipt(int $id, ClientDetail $client, string $paidOn, array $invoiceNumbers, float $amount = 100_000, PaymentReceiptStatus $status = PaymentReceiptStatus::Pending, ?string $reviewedAt = null): PaymentReceipt
{
    return new PaymentReceipt(
        id: $id,
        clientId: $client->summary->id,
        clientCode: $client->summary->code,
        amount: $amount,
        paidAt: CarbonImmutable::parse($paidOn, 'America/Bogota'),
        status: $status,
        reviewedAt: $status === PaymentReceiptStatus::Applied ? CarbonImmutable::parse($reviewedAt ?? $paidOn.' 15:00', 'America/Bogota') : null,
        invoiceNumbers: $invoiceNumbers,
    );
}

function cobroReviewRun(): CircularizationRun
{
    return app(CircularizationRun::class);
}

/**
 * Plans SGX with the close of November, as the preview does, and returns
 * the review it leaves.
 */
function cobroPlannedReview(?CircularizationRun $run = null): ?CloseReview
{
    $run ??= cobroReviewRun();
    app(RunPlanner::class)->plan($run, CompanyCode::SGX, cutoff: test()->close);

    return $run->closeReview(CompanyCode::SGX, test()->close);
}

it('has no review before the close is planned', function () {
    expect(cobroReviewRun()->closeReview(CompanyCode::SGX, $this->close))->toBeNull();
});

it('has no review of another company or another close than the one planned', function () {
    $run = cobroReviewRun();
    cobroPlannedReview($run);

    expect($run->closeReview(CompanyCode::SDC, $this->close))->toBeNull()
        ->and($run->closeReview(CompanyCode::SGX, CarbonImmutable::parse('2026-10-31', 'America/Bogota')))->toBeNull();
});

it('has no review of a run planned with the latest load', function () {
    $run = cobroReviewRun();
    app(RunPlanner::class)->plan($run, CompanyCode::SGX);

    expect($run->closeReview(CompanyCode::SGX, $this->close))->toBeNull();
});

it('lists what each payment took off, with its client, adding up to the subtraction', function () {
    $review = cobroPlannedReview();

    expect(array_map(fn (PaidInvoice $paid): array => [$review->clientName($paid->clientId), $paid->invoiceNumber, $paid->paymentNumber, $paid->cents], $review->paid))
        ->toBe([
            ['Cliente Pagado SAS', '2001', 7001, 150_000_000],
            ['Cliente Pagado SAS', '2002', 7001, 80_000_000],
            ['Cliente Parcial SAS', '3001', 7002, 25_000_000],
            ['Cliente Parcial SAS', '3001', 7003, 15_000_000],
        ])
        ->and($review->paidCents())->toBe(270_000_000);
});

it('lists the supports by the close whose invoices are still in the mail, oldest first', function () {
    $this->fakes->paymentReceipts
        // Still in the mail: 5001 is listed, and a support without invoices.
        ->add(CompanyCode::SGX, cobroReviewReceipt(12, $this->intacto, '2026-11-29', ['5001'], 700_000))
        ->add(CompanyCode::SGX, cobroReviewReceipt(11, $this->parcial, '2026-10-15', [], 50_000))
        // The client left the mail: every invoice was paid.
        ->add(CompanyCode::SGX, cobroReviewReceipt(13, $this->pagado, '2026-11-30', ['2001', '2002']))
        // Its invoice is not in the mail any more.
        ->add(CompanyCode::SGX, cobroReviewReceipt(14, $this->intacto, '2026-11-20', ['4999']))
        // Dated after the close.
        ->add(CompanyCode::SGX, cobroReviewReceipt(15, $this->intacto, '2026-12-01', ['5002']))
        // Rejected.
        ->add(CompanyCode::SGX, cobroReviewReceipt(16, $this->intacto, '2026-11-25', ['5002']), rejected: true)
        // Another company.
        ->add(CompanyCode::SDC, cobroReviewReceipt(17, $this->intacto, '2026-11-25', ['5002']));

    $review = cobroPlannedReview();

    expect(array_map(fn (PaymentReceipt $receipt): int => $receipt->id, $review->receipts))->toBe([11, 12])
        ->and($review->receiptCents())->toBe(75_000_000)
        ->and($review->clientName($this->parcial->summary->id))->toBe('Cliente Parcial SAS');
});

it('lists an applied support only when it is paid in the month of the close or applied after it', function () {
    $this->fakes->paymentReceipts
        // Pending, from an earlier month: cartera still has to check it.
        ->add(CompanyCode::SGX, cobroReviewReceipt(31, $this->intacto, '2026-09-10', ['5001']))
        // Applied before the close, paid in an earlier month: checked already.
        ->add(CompanyCode::SGX, cobroReviewReceipt(32, $this->intacto, '2026-10-15', ['5001'], status: PaymentReceiptStatus::Applied))
        ->add(CompanyCode::SGX, cobroReviewReceipt(33, $this->intacto, '2026-10-28', ['5001'], status: PaymentReceiptStatus::Applied, reviewedAt: '2026-11-30 23:59'))
        // Applied, paid in the month of the close.
        ->add(CompanyCode::SGX, cobroReviewReceipt(34, $this->intacto, '2026-11-20', ['5001'], status: PaymentReceiptStatus::Applied))
        // Applied after the close, paid in an earlier month.
        ->add(CompanyCode::SGX, cobroReviewReceipt(35, $this->intacto, '2026-10-25', ['5001'], status: PaymentReceiptStatus::Applied, reviewedAt: '2026-12-01 08:00'));

    expect(array_map(fn (PaymentReceipt $receipt): int => $receipt->id, cobroPlannedReview()->receipts))->toBe([31, 35, 34]);
});

it('keeps the review of the plan read last for each company and close', function () {
    $run = cobroReviewRun();
    cobroPlannedReview($run);
    $this->fakes->invoicePayments->add(CompanyCode::SGX, cobroReviewPayment('5002', 'CN0500', 300_000, 7004));

    expect(cobroPlannedReview($run)->paidCents())->toBe(300_000_000);
});
