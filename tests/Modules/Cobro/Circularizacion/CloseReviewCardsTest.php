<?php

use App\Models\User;
use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Core\Contracts\Data\ClientDetail;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use App\Modules\Core\Contracts\Enums\Role;
use App\Support\Formatting\Money;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * The two cards of the circularization preview for the close of November
 * 2026 (Monday 7 December): «Pagadas hasta el cierre, aplicadas después de
 * la foto» and the supports by the close that SAP may not have applied.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-11-30', 'America/Bogota');

    $this->pagado = cobroCardsClient('CN0192', 'Ferretería <b>Pagada</b> SAS', [['2001', 1_500_000]]);
    $this->parcial = cobroCardsClient('CN0300', 'Cliente Parcial SAS', [['3001', 1_000_000]]);
    $this->intacto = cobroCardsClient('CN0500', 'Cliente Intacto SAS', [['5001', 700_000]]);

    $this->fakes->invoicePayments->closeTakenAt(CompanyCode::SGX, 2026, 11, CarbonImmutable::parse('2026-12-01 00:02', 'America/Bogota'));

    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst, email: 'analista@segurex.com');
    $this->analyst->companies()->attach(CompanyCode::SGX->value);
});

/**
 * @param  list<array{string, int}>  $invoices
 */
function cobroCardsClient(string $code, string $name, array $invoices): ClientDetail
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

function cobroCardsPayment(string $invoiceNumber, string $clientCode, float $amount, int $paymentNumber, string $paidOn = '2026-11-30'): InvoicePayment
{
    return new InvoicePayment(
        invoiceNumber: $invoiceNumber,
        clientCode: $clientCode,
        paymentNumber: $paymentNumber,
        line: 0,
        paidOn: CarbonImmutable::parse($paidOn, 'America/Bogota'),
        appliedAmount: $amount,
        createdAt: CarbonImmutable::parse('2026-12-01 14:00', 'America/Bogota'),
    );
}

/**
 * @param  list<string>  $invoiceNumbers
 */
function cobroCardsReceipt(int $id, ClientDetail $client, string $paidOn, array $invoiceNumbers, float $amount): PaymentReceipt
{
    return new PaymentReceipt(
        id: $id,
        clientId: $client->summary->id,
        clientCode: $client->summary->code,
        amount: $amount,
        paidAt: CarbonImmutable::parse($paidOn, 'America/Bogota'),
        status: PaymentReceiptStatus::Pending,
        reviewedAt: null,
        invoiceNumbers: $invoiceNumbers,
    );
}

function cobroCardsPreview(?User $user = null, string $path = '/cobro/circularizacion?empresa=SGX'): TestResponse
{
    return test()->actingAs($user ?? test()->analyst)->get($path)->assertOk();
}

function cobroCardsClose(): void
{
    test()->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, test()->fakes->cartera->asSystem());
}

/**
 * The SAP payments and the supports of the close of November.
 */
function cobroCardsPayments(): void
{
    test()->fakes->invoicePayments
        ->add(CompanyCode::SGX, cobroCardsPayment('2001', 'CN0192', 1_500_000, 7001))
        ->add(CompanyCode::SGX, cobroCardsPayment('3001', 'CN0300', 250_000, 7002))
        ->add(CompanyCode::SGX, cobroCardsPayment('3001', 'CN0300', 150_000, 7003, paidOn: '2026-11-29'));
    test()->fakes->paymentReceipts
        ->add(CompanyCode::SGX, cobroCardsReceipt(21, test()->intacto, '2026-11-28', ['5001'], 700_000))
        ->add(CompanyCode::SGX, cobroCardsReceipt(22, test()->pagado, '2026-11-30', ['2001'], 1_500_000));
}

it('lists each payment the close took off, with its total', function () {
    cobroCardsClose();
    cobroCardsPayments();

    cobroCardsPreview()
        ->assertSeeText('Pagadas hasta el cierre, aplicadas después de la foto')
        ->assertSeeInOrder([
            'Pagadas hasta el cierre, aplicadas después de la foto',
            // In the cartera's client order, then by payment date.
            'Cliente Parcial SAS', 'CN0300', '3001', '7003', '29/11/2026', Money::format(150_000),
            'Cliente Parcial SAS', 'CN0300', '3001', '7002', '30/11/2026', Money::format(250_000),
            'Ferretería &lt;b&gt;Pagada&lt;/b&gt; SAS', 'CN0192', '2001', '7001', '30/11/2026', Money::format(1_500_000),
            Money::format(1_900_000),
        ], false)
        ->assertDontSee('Ferretería <b>Pagada</b> SAS', false);
});

it('lists the supports by the close of clients still in the mail', function () {
    cobroCardsClose();
    cobroCardsPayments();

    cobroCardsPreview()
        ->assertSeeInOrder([
            'Soportes hasta el cierre por revisar',
            'Soportes pendientes, o aplicados, a los que no les corresponde un pago de SAP descontado',
            'Cliente Intacto SAS', 'CN0500', '28/11/2026', '5001', Money::format(700_000), 'Pendiente',
        ], false)
        ->assertDontSee('data-receipt="22"', false)
        ->assertSee('data-receipt="21"', false);
});

it('says so when there is nothing to check', function () {
    cobroCardsClose();

    cobroCardsPreview()
        ->assertSeeText('Ningún pago de SAP hasta el cierre quedó aplicado después de la foto.')
        ->assertSeeText('No hay soportes hasta el cierre por revisar.');
});

it('shows no review without the closing snapshot', function () {
    cobroCardsPayments();
    cobroCardsPreview()
        ->assertDontSeeText('Pagadas hasta el cierre, aplicadas después de la foto')
        ->assertDontSeeText('Soportes hasta el cierre por revisar');
});

it('shows no review in the weekly collection', function () {
    cobroCardsClose();
    cobroCardsPayments();

    cobroCardsPreview(path: '/cobro/semanal?empresa=SGX')
        ->assertDontSeeText('Pagadas hasta el cierre, aplicadas después de la foto')
        ->assertDontSeeText('Soportes hasta el cierre por revisar');
});
