<?php

namespace App\Modules\Core\Infrastructure\Portfolio;

use App\Modules\Core\Domain\Status\ClientStatusRules;
use App\Modules\Core\Infrastructure\Persistence\ClientRecord;
use App\Modules\Core\Infrastructure\Persistence\InvoiceRecord;
use App\Modules\Core\Infrastructure\Persistence\PortfolioLoadRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;

/**
 * The clients table as it would be if a given snapshot were the latest one:
 * every column current, except balance, overdue and max_days_overdue, taken
 * from that snapshot as RecomputeClientStatuses caches them (ClientPosition).
 * A client without items in the snapshot owes nothing there.
 *
 * The result is aliased "clients", so ClientListing, PortfolioScope and the
 * soft-delete scope work on it unchanged. Portable SQL only.
 *
 * Given one client id, both inner queries read only that client, so a
 * lookup groups its own items instead of the whole snapshot. The columns of
 * "clients" are read once per process and connection: the schema only
 * changes on a deploy, which starts new processes.
 */
final class SnapshotClients
{
    /**
     * Columns replaced by the snapshot's figures.
     */
    private const array FIGURES = ['balance', 'overdue', 'max_days_overdue'];

    /**
     * The current columns of "clients", qualified, by connection name.
     *
     * @var array<string, list<string>>
     */
    private static array $columns = [];

    /**
     * @param  int|null  $clientId  Only this client, for a lookup.
     * @return Builder<ClientRecord>
     */
    public static function of(PortfolioLoadRecord $snapshot, ?int $clientId = null): Builder
    {
        $cents = 'ROUND(invoices.balance * 100)';
        $tolerance = number_format(ClientStatusRules::BALANCE_TOLERANCE, 2, '.', '');

        $figures = InvoiceRecord::query()->toBase()
            ->select('invoices.client_id')
            ->selectRaw("SUM({$cents}) AS balance_cents")
            ->selectRaw("SUM(CASE WHEN invoices.days_overdue > 0 AND invoices.balance > 0 THEN {$cents} ELSE 0 END) AS overdue_cents")
            ->selectRaw("MAX(CASE WHEN invoices.balance > {$tolerance} THEN invoices.days_overdue END) AS max_days")
            ->where('invoices.portfolio_load_id', $snapshot->id)
            ->when($clientId !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('invoices.client_id', $clientId))
            ->groupBy('invoices.client_id');

        $clients = ClientRecord::withTrashed()->toBase()
            ->select(self::currentColumns())
            ->selectRaw('COALESCE(snapshot.balance_cents, 0) / 100.0 AS balance')
            ->selectRaw('COALESCE(snapshot.overdue_cents, 0) / 100.0 AS overdue')
            ->selectRaw('COALESCE(snapshot.max_days, 0) AS max_days_overdue')
            ->leftJoinSub($figures, 'snapshot', 'snapshot.client_id', '=', 'clients.id')
            ->when($clientId !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('clients.id', $clientId));

        return ClientRecord::query()->fromSub($clients, 'clients');
    }

    /**
     * The columns of "clients" that keep their current value.
     *
     * @return list<string>
     */
    private static function currentColumns(): array
    {
        $connection = (new ClientRecord)->getConnectionName() ?? config('database.default');
        $key = is_string($connection) ? $connection : '';

        return self::$columns[$key] ??= array_map(
            fn (string $column): string => "clients.{$column}",
            array_values(array_diff(Schema::connection($connection)->getColumnListing('clients'), self::FIGURES)),
        );
    }
}
