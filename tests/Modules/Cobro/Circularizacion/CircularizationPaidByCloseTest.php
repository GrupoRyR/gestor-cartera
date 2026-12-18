<?php

use App\Models\User;
use App\Modules\Cobro\Circularizacion\CircularizationRun;
use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Domain\Runs\Candidate;
use App\Modules\Cobro\Domain\Runs\PlannedItem;
use App\Modules\Core\Contracts\Data\ClientDetail;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Data\OutgoingMail;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;
use Tests\Modules\Cobro\Support\CobroUsers;
use Tests\Modules\Cobro\Support\VisibleText;

/*
 * The circularization of the close of November 2026, prepared on its 5th
 * business day (Monday 7 December): the SAP payments dated by 2026-11-30
 * and created after the closing snapshot (received 2026-12-01 00:02) are
 * taken off the preview, the planned run and the mail.
 *
 * - pagado (CN0192): two invoices paid in full on 11-30;
 * - parcial (CN0300): one invoice, 400,000 of 1,000,000 paid;
 * - cuotas (CN0400): one invoice in three installments, 1,500,000 paid;
 * - intacto (CN0500): one invoice, no payment.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-11-30', 'America/Bogota');

    $this->pagado = cobroPaidClient('CN0192', 'Cliente Pagado SAS', [['2001', 1_500_000, '2026-10-15'], ['2002', 800_000, '2026-11-15']]);
    $this->parcial = cobroPaidClient('CN0300', 'Cliente Parcial SAS', [['3001', 1_000_000, '2026-10-20']]);
    $this->cuotas = cobroPaidClient('CN0400', 'Cliente Cuotas SAS', [['4001', 1_000_000, '2026-09-10'], ['4001', 1_000_000, '2026-10-10'], ['4001', 1_000_000, '2026-11-10']]);
    $this->intacto = cobroPaidClient('CN0500', 'Cliente Intacto SAS', [['5001', 700_000, '2026-11-01']]);

    $this->fakes->invoicePayments
        ->closeTakenAt(CompanyCode::SGX, 2026, 11, CarbonImmutable::parse('2026-12-01 00:02', 'America/Bogota'))
        ->add(CompanyCode::SGX, cobroCloseRunPayment('2001', 'CN0192', 1_500_000, 7001))
        ->add(CompanyCode::SGX, cobroCloseRunPayment('2002', 'CN0192', 800_000, 7001, line: 1))
        ->add(CompanyCode::SGX, cobroCloseRunPayment('3001', 'CN0300', 400_000, 7002))
        ->add(CompanyCode::SGX, cobroCloseRunPayment('4001', 'CN0400', 1_500_000, 7003));
});

/**
 * An SGX client with an e-mail and its SAP invoices (type 13), each given as
 * [number, balance, due date].
 *
 * @param  list<array{string, int, string}>  $invoices
 */
function cobroPaidClient(string $code, string $name, array $invoices, CompanyCode $company = CompanyCode::SGX): ClientDetail
{
    $total = array_sum(array_map(fn (array $invoice): int => $invoice[1], $invoices));
    $client = Make::clientDetail(
        Make::client(company: $company, code: $code, name: $name, balance: $total, overdue: $total, maxDaysOverdue: 30),
        contacts: [Make::contact(email: strtolower($code).'@cliente.example', isPrimary: true)],
    );

    test()->fakes->cartera->addClient($client, ...array_map(fn (array $invoice): Invoice => Make::invoice(
        company: $company,
        clientId: $client->summary->id,
        documentNumber: $invoice[0],
        documentType: '13',
        dueAt: CarbonImmutable::parse($invoice[2], 'America/Bogota'),
        amount: $invoice[1],
        daysOverdue: 30,
    ), $invoices));

    return $client;
}

function cobroCloseRunPayment(string $invoiceNumber, string $clientCode, float $amount, int $paymentNumber, string $paidOn = '2026-11-30', string $createdAt = '2026-12-01 14:00', int $line = 0): InvoicePayment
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

function cobroCloseRunAnalyst(): User
{
    $analyst = User::query()->where('email', 'analista@segurex.com')->first();

    if ($analyst === null) {
        $analyst = CobroUsers::create(Role::PortfolioAnalyst, email: 'analista@segurex.com');
        $analyst->companies()->attach(CompanyCode::SGX->value);
    }

    return $analyst;
}

/**
 * The preview of /cobro/circularizacion for SGX: its planned items by
 * client id, and the amount it shows.
 *
 * @return array{array<int, PlannedItem>, float}
 */
function cobroCloseRunPreview(): array
{
    $response = test()->actingAs(cobroCloseRunAnalyst())->get('/cobro/circularizacion?empresa=SGX')->assertOk();
    $planned = [];

    foreach ($response->viewData('planned') as $item) {
        $planned[$item->candidate->client->id] = $item;
    }

    return [$planned, $response->viewData('amount')];
}

/**
 * The mail the fake sender got for $client, or null.
 */
function cobroCloseRunMail(ClientDetail $client): ?OutgoingMail
{
    return collect(test()->fakes->mail->sent())->first(fn (OutgoingMail $mail): bool => $mail->clientId === $client->summary->id);
}

it('leaves out of the preview a client who paid everything by the close, and the count and the total drop', function () {
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());

    [$planned, $amount] = cobroCloseRunPreview();

    expect(array_keys($planned))->toEqualCanonicalizing([$this->parcial->summary->id, $this->cuotas->summary->id, $this->intacto->summary->id])
        ->and($planned[$this->parcial->summary->id]->candidate->amount)->toBe(600_000.0)
        ->and($planned[$this->parcial->summary->id]->candidate->invoiceCount)->toBe(1)
        ->and($planned[$this->cuotas->summary->id]->candidate->amount)->toBe(1_500_000.0)
        ->and($planned[$this->cuotas->summary->id]->candidate->invoiceCount)->toBe(2)
        ->and($amount)->toBe(2_800_000.0);
});

it('builds each mail with the same items and total as its preview row', function () {
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());
    [$planned] = cobroCloseRunPreview();
    $close = CarbonImmutable::parse('2026-11-30', 'America/Bogota');

    foreach ([$this->parcial, $this->cuotas] as $client) {
        $notice = app(CircularizationRun::class)->notice($client->summary->id, $close);
        $row = $planned[$client->summary->id]->candidate;

        expect($notice?->total())->toBe($row->amount)
            ->and(count($notice->invoices))->toBe($row->invoiceCount);
    }

    expect(array_map(fn (Invoice $invoice): array => [$invoice->dueAt->toDateString(), $invoice->balance], app(CircularizationRun::class)->notice($this->cuotas->summary->id, $close)->invoices))
        ->toBe([['2026-10-10', 500_000.0], ['2026-11-10', 1_000_000.0]])
        ->and(app(CircularizationRun::class)->notice($this->pagado->summary->id, $close))->toBeNull();
});

it('asks for the payments once per company while planning the preview', function () {
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());
    $counting = new class($this->fakes->invoicePayments) implements InvoicePayments
    {
        public int $calls = 0;

        public function __construct(private readonly InvoicePayments $inner) {}

        public function appliedAfterClose(CompanyCode $company, array $invoiceNumbers, int $year, int $month): array
        {
            $this->calls++;

            return $this->inner->appliedAfterClose($company, $invoiceNumbers, $year, $month);
        }
    };
    $this->app->instance(InvoicePayments::class, $counting);

    cobroCloseRunPreview();

    expect($counting->calls)->toBe(1);
});

it('sends by the button with the payments SAP has when it sends', function () {
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());
    [$planned] = cobroCloseRunPreview();
    expect($planned)->toHaveKey($this->intacto->summary->id);

    // Applied in SAP after cartera reviewed the preview, dated on the close.
    $this->fakes->invoicePayments->add(CompanyCode::SGX, cobroCloseRunPayment('5001', 'CN0500', 700_000, 7004, createdAt: '2026-12-07 08:30'));

    $this->actingAs(cobroCloseRunAnalyst())
        ->from('/cobro/circularizacion?empresa=SGX')
        ->post('/cobro/circularizacion/SGX/enviar-ahora')
        ->assertSessionHas('status', 'Segurex Latam: circularización en cola para 2 clientes.');

    $parcial = VisibleText::of(cobroCloseRunMail($this->parcial)->html);
    $cuotas = VisibleText::of(cobroCloseRunMail($this->cuotas)->html);

    expect(cobroCloseRunMail($this->pagado))->toBeNull()
        ->and(cobroCloseRunMail($this->intacto))->toBeNull()
        ->and($parcial)->toContain('$ 600.000')
        ->and($parcial)->not->toContain('$ 1.000.000')
        ->and($cuotas)->toContain('$ 500.000')
        ->and($cuotas)->toContain('$ 1.500.000');
});

it('subtracts nothing without the closing snapshot or with the latest load', function () {
    // No closing snapshot: the preview waits and plans with the latest load.
    [$planned, $amount] = cobroCloseRunPreview();

    expect($planned)->toHaveKey($this->pagado->summary->id)
        ->and($amount)->toBe(7_000_000.0);

    $this->artisan('cobro:circularizacion', ['--empresa' => ['SGX'], '--con-corte-actual' => true])->assertSuccessful();

    expect(cobroCloseRunMail($this->pagado))->not->toBeNull()
        ->and(VisibleText::of(cobroCloseRunMail($this->parcial)->html))->toContain('$ 1.000.000');
});

it('subtracts the payments of Soluciones y Derivados from its own close', function () {
    $quimicos = cobroPaidClient('CD0100', 'Químicos del Norte SAS', [['6001', 900_000, '2026-11-05']], CompanyCode::SDC);
    $this->fakes->invoicePayments
        ->closeTakenAt(CompanyCode::SDC, 2026, 11, CarbonImmutable::parse('2026-12-01 00:05', 'America/Bogota'))
        ->add(CompanyCode::SDC, cobroCloseRunPayment('6001', 'CD0100', 300_000, 9001))
        // The same payment number at Segurex does not count for Derivados.
        ->add(CompanyCode::SGX, cobroCloseRunPayment('6001', 'CD0100', 600_000, 9001));
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SDC, 2026, 11, $this->fakes->cartera->asSystem());

    $notice = app(CircularizationRun::class)->notice($quimicos->summary->id, CarbonImmutable::parse('2026-11-30', 'America/Bogota'));

    expect($notice?->total())->toBe(600_000.0);
});

it('keeps the items of a run not planned with a month-end close', function () {
    $this->fakes->cartera->addClosingSnapshot(CompanyCode::SGX, 2026, 11, $this->fakes->cartera->asSystem());

    $amounts = array_map(fn (Candidate $candidate): float => $candidate->amount, iterator_to_array(app(CircularizationRun::class)->candidates(CompanyCode::SGX), false));

    expect(array_sum($amounts))->toBe(7_000_000.0);
});
