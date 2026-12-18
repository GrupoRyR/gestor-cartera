<?php

namespace App\Modules\Cobro\Infrastructure\Runs;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\PlannedItem;
use App\Modules\Cobro\Domain\Runs\RunStatus;
use App\Modules\Cobro\Infrastructure\Copies\CopyStore;
use App\Modules\Cobro\Infrastructure\Exclusions\ExclusionList;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\Data\ClientQuery;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Plans and starts runs.
 *
 * plan() is what a run would do right now (the preview): each candidate of
 * the definition, excluded when the exclusion list of its run says so,
 * without e-mail when the client has no contact address, else pending.
 *
 * start() saves that plan as a run with one item per client and queues one
 * SendRunItem job per pending item. There is at most one run per company,
 * kind and scheduled moment: starting it again does nothing. A run of a
 * company that never saved its copies in /cobro/copias goes out without
 * copies and logs cobro.copies.not_saved (audit S-31).
 */
final class RunPlanner
{
    public function __construct(
        private readonly ExclusionList $exclusions,
        private readonly CarteraRepository $cartera,
        private readonly RunFinisher $finisher,
        private readonly ConnectionInterface $database,
        private readonly CopyStore $copies,
    ) {}

    /**
     * @param  CarbonImmutable|null  $cutoff  The snapshot the run reads (RunDefinition::cutoffFor()); null = the latest load.
     * @return list<PlannedItem>
     */
    public function plan(RunDefinition $definition, CompanyCode $company, ?CarbonImmutable $today = null, ?CarbonImmutable $cutoff = null): array
    {
        $today ??= CarbonImmutable::now(CobroServiceProvider::TIMEZONE)->startOfDay();
        $excluded = $this->exclusions->activeFor($company, $today, $definition->kind());
        $planned = [];

        foreach ($definition->candidates($company, $cutoff) as $candidate) {
            $planned[] = PlannedItem::for($candidate, $excluded[$candidate->client->id]->reason ?? null);
        }

        return $planned;
    }

    /**
     * Saves and queues the run of $company at $scheduledFor, reading the
     * snapshot of $cutoff (saved as the run's cutoff_date; null = the latest
     * load, whose cutoff is saved); null when that run already exists.
     * The exclusions are those active on $today (default: the day of
     * $scheduledFor; a run sent before its slot passes the day it leaves).
     * $onSaved runs inside the transaction that saves the run, before any
     * mail is queued: if it throws, nothing is saved or sent.
     *
     * @param  (Closure(Run): void)|null  $onSaved
     */
    public function start(RunDefinition $definition, CompanyCode $company, CarbonImmutable $scheduledFor, ?int $userId = null, ?CarbonImmutable $cutoff = null, ?CarbonImmutable $today = null, ?Closure $onSaved = null): ?Run
    {
        $scheduledFor = self::slot($scheduledFor);

        if ($this->exists($definition, $company, $scheduledFor)) {
            return null;
        }

        $today ??= $scheduledFor->setTimezone(CobroServiceProvider::TIMEZONE)->startOfDay();
        $planned = $this->plan($definition, $company, $today, $cutoff);
        $cutoffDate = $cutoff?->toDateString()
            ?? $this->cartera->asSystem()->totals(new ClientQuery(companies: [$company]))->cutoffDate?->setTimezone(CobroServiceProvider::TIMEZONE)->toDateString();

        try {
            $run = $this->database->transaction(function () use ($definition, $company, $scheduledFor, $userId, $planned, $cutoffDate, $onSaved): Run {
                $run = Run::query()->create([
                    'company' => $company,
                    'kind' => $definition->kind(),
                    'status' => RunStatus::Sending,
                    'scheduled_for' => $scheduledFor,
                    'cutoff_date' => $cutoffDate,
                    'triggered_by' => $userId,
                    'started_at' => CarbonImmutable::now(),
                ]);

                foreach ($planned as $item) {
                    $client = $item->candidate->client;

                    RunItem::query()->create([
                        'run_id' => $run->id,
                        'client_id' => $client->id,
                        'client_code' => mb_substr($client->code, 0, 50),
                        'client_name' => mb_substr($client->name, 0, 255),
                        'tax_id' => mb_substr($client->taxId, 0, 50),
                        'recipients' => $item->candidate->emails,
                        'amount' => number_format($item->candidate->amount, 2, '.', ''),
                        'invoice_count' => $item->candidate->invoiceCount,
                        'status' => $item->status,
                        'exclusion_reason' => $item->exclusionReason === null ? null : mb_substr($item->exclusionReason, 0, 500),
                    ]);
                }

                if ($onSaved !== null) {
                    $onSaved($run);
                }

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            // Another process started the same run a moment ago.
            return null;
        }

        if ($this->copies->for($company)->isDefault) {
            Log::warning('cobro.copies.not_saved', ['company' => $company->value, 'kind' => $definition->kind()->value, 'run' => $run->id]);
        }

        $pending = RunItem::query()->where('run_id', $run->id)->where('status', ItemStatus::Pending)->orderBy('id')->pluck('id');
        $perMinute = max(1, (int) config('cobro.send_per_minute', 25));

        // Spread the jobs at the send rate, so the worker does not keep
        // picking up and releasing jobs the rate limiter would hold back;
        // the limiter stays as the safety net.
        foreach ($pending->values() as $position => $itemId) {
            SendRunItem::dispatch((int) $itemId)->delay(now()->addMinutes(intdiv((int) $position, $perMinute)));
        }

        $this->finisher->finishIfDone($run->id);

        return $run->refresh();
    }

    /**
     * Whether the run of $company at $scheduledFor was already started
     * (sending or completed). It reads the database, so another process may
     * change the answer between two calls.
     *
     * @phpstan-impure
     */
    public function hasStarted(RunDefinition $definition, CompanyCode $company, CarbonImmutable $scheduledFor): bool
    {
        return $this->exists($definition, $company, self::slot($scheduledFor));
    }

    /**
     * $scheduledFor as saved: the app timezone, to the minute.
     */
    public static function slot(CarbonImmutable $scheduledFor): CarbonImmutable
    {
        return $scheduledFor->setTimezone((string) config('app.timezone'))->startOfMinute();
    }

    private function exists(RunDefinition $definition, CompanyCode $company, CarbonImmutable $scheduledFor): bool
    {
        return Run::query()
            ->where('company', $company)
            ->where('kind', $definition->kind())
            ->where('scheduled_for', $scheduledFor)
            ->exists();
    }
}
