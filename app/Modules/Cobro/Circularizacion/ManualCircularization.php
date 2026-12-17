<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\PlannedItem;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Runs\RunDefinitions;
use App\Modules\Cobro\Infrastructure\Runs\RunPlanner;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Calendar\ColombianHolidays;
use Carbon\CarbonImmutable;

/**
 * «Enviar circularización»: starts a company's circularization of the
 * current month. It is the only way it goes out: the schedule only rings
 * cartera that it is ready (cobro:circularizacion-lista), and the start
 * resolves that notice.
 *
 * It is the run of the month's slot (CircularizationRun::slotOf), so the
 * unique company + kind + slot of cobro_runs keeps it to one run a month
 * and cobro:circularizacion skips that company. It follows the run's
 * rules: the closing snapshot, the company's copies and exclusions (those
 * active today) and the draft hold.
 * Each start goes to the audit log ("cobro.circularization.manual_started",
 * with the company, the month and the cutoff; the logger adds the user).
 */
final class ManualCircularization
{
    public const string AUDIT_ACTION = 'cobro.circularization.manual_started';

    public function __construct(
        private readonly RunDefinitions $definitions,
        private readonly RunPlanner $planner,
        private readonly AuditLogger $audit,
        private readonly ColombianHolidays $holidays,
        private readonly ReadyNotice $notice,
    ) {}

    /**
     * What a send now would do for $company; the blockers in order: the
     * draft hold, a run of the month already started, a missing close.
     * Counting the clients plans the company (RunPlanner::plan, the slow
     * part), so a caller that already planned passes that list:
     *
     * @param  list<PlannedItem>|null  $planned  Clients planned today for $plannedCutoff (the preview's list); reused when the send reads that same cutoff.
     * @param  bool  $countPending  false skips the count (pending stays 0): the POST, whose start() plans.
     */
    public function check(CompanyCode $company, ?array $planned = null, ?CarbonImmutable $plannedCutoff = null, bool $countPending = true): ManualSend
    {
        $definition = $this->definition();
        $slot = CircularizationRun::slotOf(CarbonImmutable::now(), $this->holidays);
        $close = CircularizationRun::closeBefore($slot);
        $blocked = fn (ManualBlocker $blocker): ManualSend => new ManualSend($company, $slot, $close, $blocker);

        if (! $definition->sendsOnSchedule()) {
            return $blocked(ManualBlocker::Draft);
        }

        if ($this->planner->hasStarted($definition, $company, $slot)) {
            return $blocked(ManualBlocker::Started);
        }

        $cutoff = $definition->cutoffFor($company, $slot);

        if ($cutoff === null) {
            return $blocked(ManualBlocker::NoClose);
        }

        if (! $countPending) {
            return new ManualSend($company, $slot, $close);
        }

        if ($planned === null || $plannedCutoff === null || ! $plannedCutoff->equalTo($cutoff)) {
            $planned = $this->planner->plan($definition, $company, self::today(), $cutoff);
        }

        $pending = count(array_filter($planned, fn (PlannedItem $item): bool => $item->status === ItemStatus::Pending));

        return new ManualSend($company, $slot, $close, pending: $pending);
    }

    /**
     * Starts the run $send checked, by $userId; null when $send is blocked
     * or another process started it first. The audit entry is written in
     * the transaction that saves the run: when it fails, it throws and no
     * run is saved or mail queued.
     */
    public function start(ManualSend $send, int $userId): ?Run
    {
        if (! $send->canSend()) {
            return null;
        }

        $run = $this->planner->start(
            $this->definition(), $send->company, $send->slot, $userId, $send->close, self::today(),
            onSaved: fn (Run $run) => $this->audit->record(self::AUDIT_ACTION, 'cobro_run', $run->id, context: [
                'company' => $send->company->value,
                'month' => $send->slot->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m'),
                'cutoff' => $send->close->toDateString(),
            ]),
        );

        // After the run is saved, outside its transaction: the bell notice
        // never decides whether the circularization goes out.
        if ($run !== null) {
            $this->notice->resolve($send->company, $send->slot);
        }

        return $run;
    }

    /**
     * The slot the preview of $company shows: the month's while its run has
     * not started (the button still sends it after the business day), else
     * the next month's.
     */
    public function pendingSlot(CompanyCode $company): CarbonImmutable
    {
        $definition = $this->definition();
        $now = CarbonImmutable::now();
        $slot = CircularizationRun::slotOf($now, $this->holidays);

        return $this->planner->hasStarted($definition, $company, $slot) ? $definition->nextRunAt($company, $now) : $slot;
    }

    private function definition(): RunDefinition
    {
        return $this->definitions->for(RunKind::Circularization);
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(CobroServiceProvider::TIMEZONE)->startOfDay();
    }
}
