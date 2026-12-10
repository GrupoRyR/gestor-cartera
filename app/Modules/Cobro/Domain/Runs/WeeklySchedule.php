<?php

namespace App\Modules\Cobro\Domain\Runs;

use Carbon\CarbonImmutable;

/**
 * When one company's weekly collection runs: its days of the week (cron
 * numbering, 0 = Sunday … 6 = Saturday) at one time ("HH:MM"), in the
 * timezone of the moment it is asked about.
 */
final readonly class WeeklySchedule
{
    /**
     * @param  list<int>  $days
     */
    public function __construct(
        public array $days,
        public string $time,
    ) {}

    /**
     * The next run at or after $now (RunCalendar::nextWeekly()).
     */
    public function next(CarbonImmutable $now): CarbonImmutable
    {
        return RunCalendar::nextWeekly($now, $this->days, $this->time);
    }

    /**
     * The run of the day of $now: that day at the schedule's time.
     */
    public function slotOn(CarbonImmutable $now): CarbonImmutable
    {
        return RunCalendar::at($now, $this->time);
    }
}
