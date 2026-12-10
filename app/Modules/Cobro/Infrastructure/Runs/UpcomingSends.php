<?php

namespace App\Modules\Cobro\Infrastructure\Runs;

use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\SlotCancellation;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;

/**
 * The weekly collection sends of the next DAYS days (today included) that
 * have not started yet, for the given companies of cobro.weekly.companies,
 * each with its cancellation if it has one, and whether it is still open
 * to cancel or resume (SlotCancellations::isOpen(): until 2 minutes
 * before). «Próximos envíos» lists them, and only these can be cancelled
 * or resumed from the screen.
 */
final class UpcomingSends
{
    public const int DAYS = 14;

    public function __construct(
        private readonly RunPlanner $planner,
        private readonly RunDefinitions $definitions,
    ) {}

    /**
     * @param  list<CompanyCode>  $companies
     * @return list<array{company: CompanyCode, slot: CarbonImmutable, cancellation: SlotCancellation|null, open: bool}>
     */
    public function for(array $companies, CarbonImmutable $now): array
    {
        $definition = $this->definitions->for(RunKind::Weekly);
        $today = $now->setTimezone(CobroServiceProvider::TIMEZONE)->startOfDay();
        $sends = [];

        foreach (WeeklyCollection::configuredCompanies() as $company) {
            if (! in_array($company, $companies, true)) {
                continue;
            }

            $schedule = WeeklyCollection::schedule($company);

            for ($offset = 0; $offset < self::DAYS; $offset++) {
                $day = $today->addDays($offset);

                if (! in_array($day->dayOfWeek, $schedule->days, true)) {
                    continue;
                }

                $slot = $schedule->slotOn($day);

                if ($slot->greaterThan($now) && ! $this->planner->hasStarted($definition, $company, $slot)) {
                    $sends[] = ['company' => $company, 'slot' => $slot, 'cancellation' => null, 'open' => SlotCancellations::isOpen($slot, $now)];
                }
            }
        }

        usort($sends, fn (array $a, array $b): int => [$a['slot'], $a['company']->value] <=> [$b['slot'], $b['company']->value]);

        return $this->withCancellations($sends);
    }

    /**
     * The send of $company at $slot (to the minute) when it is one of
     * for([$company], $now); null otherwise.
     */
    public function find(CompanyCode $company, CarbonImmutable $slot, CarbonImmutable $now): ?CarbonImmutable
    {
        foreach ($this->for([$company], $now) as $send) {
            if ($send['slot']->equalTo($slot->startOfMinute())) {
                return $send['slot'];
            }
        }

        return null;
    }

    /**
     * @param  list<array{company: CompanyCode, slot: CarbonImmutable, cancellation: SlotCancellation|null, open: bool}>  $sends
     * @return list<array{company: CompanyCode, slot: CarbonImmutable, cancellation: SlotCancellation|null, open: bool}>
     */
    private function withCancellations(array $sends): array
    {
        if ($sends === []) {
            return [];
        }

        $cancellations = SlotCancellation::query()
            ->with('canceller')
            ->where('kind', RunKind::Weekly)
            ->whereIn('company', array_values(array_unique(array_map(fn (array $send): string => $send['company']->value, $sends))))
            ->whereBetween('scheduled_for', [RunPlanner::slot($sends[0]['slot']), RunPlanner::slot($sends[count($sends) - 1]['slot'])])
            ->get();

        foreach ($sends as $index => $send) {
            $sends[$index]['cancellation'] = $cancellations->first(
                fn (SlotCancellation $cancellation): bool => $cancellation->company === $send['company']
                    && $cancellation->scheduled_for->equalTo($send['slot']),
            );
        }

        return $sends;
    }
}
