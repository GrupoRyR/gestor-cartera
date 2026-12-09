<?php

use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\Enums\ClientStatus;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Infrastructure\Persistence\PortfolioLoadRecord;
use App\Modules\Core\Infrastructure\Portfolio\SnapshotClients;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Core\Support\CarteraRecords;

/*
 * One client read from a pinned snapshot (closingSnapshot()): the planners of
 * Cobro read client() and openInvoices() for every client of a run, so each
 * lookup reads only that client's items and the clients columns once per
 * process, with the same figures as the full listing.
 */
beforeEach(function () {
    $this->closing = PortfolioLoadRecord::factory()->create([
        'company' => CompanyCode::SGX,
        'cutoff_date' => '2026-11-01',
        'created_at' => CarteraRecords::at('2026-11-01 00:06:00'),
    ]);

    $this->agro = CarteraRecords::client('Agro Arango', ['status' => ClientStatus::Overdue, 'balance' => '900.00', 'overdue' => '0.00']);
    $this->banco = CarteraRecords::client('Banco Bolívar');
    $this->cafe = CarteraRecords::client('Café Cárdenas', ['balance' => '50.00', 'overdue' => '50.00', 'max_days_overdue' => 3]);

    CarteraRecords::invoice($this->closing, $this->agro, '1500.00', daysOverdue: 12);
    CarteraRecords::invoice($this->closing, $this->agro, '500.00', daysOverdue: -5);
    CarteraRecords::invoice($this->closing, $this->banco, '300.00', daysOverdue: 40);
});

function pinnedClosing(): CarteraRepository
{
    return CarteraRecords::repository()->closingSnapshot(CompanyCode::SGX, 2026, 10)
        ?? throw new RuntimeException('The closing of October is missing.');
}

/**
 * @return list<string> The SQL of every query $read runs, without identifier quotes.
 */
function queriesOf(Closure $read): array
{
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = str_replace(['"', '`'], '', $query->sql);
    });

    $read();

    return $queries;
}

it('reads the figures of one client from the snapshot as the listing does', function () {
    $closing = pinnedClosing();
    $agro = $closing->client($this->agro->id)?->summary;
    $banco = $closing->client($this->banco->id)?->summary;
    $cafe = $closing->client($this->cafe->id)?->summary;

    expect($agro?->balance)->toBe(2000.0)
        ->and($agro?->overdue)->toBe(1500.0)
        ->and($agro?->maxDaysOverdue)->toBe(12)
        ->and($agro?->name)->toBe('Agro Arango')
        ->and($banco?->balance)->toBe(300.0)
        ->and($banco?->overdue)->toBe(300.0)
        ->and($banco?->maxDaysOverdue)->toBe(40)
        ->and($cafe?->balance)->toBe(0.0)
        ->and($cafe?->overdue)->toBe(0.0)
        ->and($cafe?->maxDaysOverdue)->toBe(0)
        ->and($closing->openInvoices($this->agro->id))->toHaveCount(2);
});

it('does not find a deleted client, an unknown one or one of another company', function () {
    $granos = CarteraRecords::client('Granos Giraldo', ['company' => CompanyCode::SDC]);
    $this->banco->delete();
    $closing = pinnedClosing();

    expect($closing->client($this->banco->id))->toBeNull()
        ->and($closing->openInvoices($this->banco->id))->toBe([])
        ->and($closing->client($granos->id))->toBeNull()
        ->and($closing->client(999_999))->toBeNull();
});

it('groups only the items of the client it reads', function () {
    $closing = pinnedClosing();

    $grouped = array_values(array_filter(
        queriesOf(fn () => $closing->client($this->agro->id)),
        fn (string $sql): bool => str_contains(strtolower($sql), 'group by'),
    ));

    expect($grouped)->toHaveCount(1)
        ->and($grouped[0])->toContain('invoices.client_id = ?');
});

it('reads the columns of the clients table once', function () {
    $closing = pinnedClosing();
    (new ReflectionProperty(SnapshotClients::class, 'columns'))->setValue(null, []);

    $listings = array_filter(
        queriesOf(function () use ($closing): void {
            foreach ([$this->agro, $this->banco, $this->cafe] as $client) {
                $closing->client($client->id);
                $closing->openInvoices($client->id);
            }
        }),
        fn (string $sql): bool => str_contains($sql, 'pragma_table_xinfo') || str_contains(strtolower($sql), 'information_schema.columns'),
    );

    expect($listings)->toHaveCount(1);
});
