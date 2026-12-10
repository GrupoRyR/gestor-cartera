<?php

namespace App\Modules\Cobro\Infrastructure\Runs;

use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\SlotCancellation;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Cancels a company's weekly collection of one slot before it starts, and
 * resumes it. StartRunCommand skips a cancelled slot, scheduled or run by
 * hand. Each change is audited (cobro.weekly.slot_cancelled and
 * cobro.weekly.slot_resumed, with the reason), since resuming deletes the
 * row. Both close CLOSES_MINUTES_BEFORE minutes before the slot: checking
 * and saving are not atomic with the scheduled run, so a cancel at 16:59:59
 * could otherwise be saved after the 17:00 run already looked for it.
 * The row and its audit entry are saved in one transaction, so a
 * failing audit log changes nothing.
 */
final class SlotCancellations
{
    public const int CLOSES_MINUTES_BEFORE = 2;

    private const RunKind KIND = RunKind::Weekly;

    public function __construct(
        private readonly RunPlanner $planner,
        private readonly RunDefinitions $definitions,
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $database,
    ) {}

    /**
     * The cancellation of $company's $kind run at $slot, if any.
     */
    public function find(RunKind $kind, CompanyCode $company, CarbonImmutable $slot): ?SlotCancellation
    {
        return SlotCancellation::query()
            ->where('company', $company)
            ->where('kind', $kind)
            ->where('scheduled_for', RunPlanner::slot($slot))
            ->first();
    }

    /**
     * @throws CannotChangeSlot When the reason is empty, or the slot started, passed or is already cancelled.
     */
    public function cancel(CompanyCode $company, CarbonImmutable $slot, string $reason, ?int $userId): SlotCancellation
    {
        if (trim($reason) === '') {
            throw CannotChangeSlot::withoutReason();
        }

        $this->assertChangeable($company, $slot);

        if ($this->find(self::KIND, $company, $slot) !== null) {
            throw CannotChangeSlot::alreadyCancelled();
        }

        try {
            return $this->saving(fn (): SlotCancellation => $this->database->transaction(function () use ($company, $slot, $reason, $userId): SlotCancellation {
                $cancellation = SlotCancellation::query()->create([
                    'company' => $company,
                    'kind' => self::KIND,
                    'scheduled_for' => RunPlanner::slot($slot),
                    'reason' => mb_substr(trim($reason), 0, 500),
                    'cancelled_by' => $userId,
                ]);
                $this->record('cobro.weekly.slot_cancelled', $cancellation);

                return $cancellation;
            }));
        } catch (UniqueConstraintViolationException) {
            // Someone else cancelled it a moment ago.
            throw CannotChangeSlot::alreadyCancelled();
        }
    }

    /**
     * @throws CannotChangeSlot When the slot started, passed or is not cancelled.
     */
    public function resume(CompanyCode $company, CarbonImmutable $slot): void
    {
        $this->assertChangeable($company, $slot);
        $cancellation = $this->find(self::KIND, $company, $slot) ?? throw CannotChangeSlot::notCancelled();

        $this->saving(fn () => $this->database->transaction(function () use ($cancellation): void {
            $cancellation->delete();
            $this->record('cobro.weekly.slot_resumed', $cancellation);
        }));
    }

    /**
     * Runs $save (a transaction that writes the row and its audit entry).
     * When it fails for any reason but a duplicate cancellation, nothing
     * was saved: reports the error and tells the user so.
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     *
     * @throws CannotChangeSlot
     * @throws UniqueConstraintViolationException
     */
    private function saving(callable $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw CannotChangeSlot::notSaved();
        }
    }

    private function assertChangeable(CompanyCode $company, CarbonImmutable $slot): void
    {
        if ($this->planner->hasStarted($this->definitions->for(self::KIND), $company, $slot)) {
            throw CannotChangeSlot::started();
        }

        if (RunPlanner::slot($slot)->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw CannotChangeSlot::passed();
        }

        if (! self::isOpen($slot, CarbonImmutable::now())) {
            throw CannotChangeSlot::closing();
        }
    }

    /**
     * Whether $slot can still be cancelled or resumed at $now: until
     * CLOSES_MINUTES_BEFORE minutes before it.
     */
    public static function isOpen(CarbonImmutable $slot, CarbonImmutable $now): bool
    {
        return $now->lessThan(RunPlanner::slot($slot)->subMinutes(self::CLOSES_MINUTES_BEFORE));
    }

    private function record(string $action, SlotCancellation $cancellation): void
    {
        $this->audit->record($action, 'cobro_cancelacion', $cancellation->id, context: [
            'company' => $cancellation->company->value,
            'kind' => $cancellation->kind->value,
            'slot' => $cancellation->scheduled_for->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m-d H:i'),
            'reason' => $cancellation->reason,
        ]);
    }
}
