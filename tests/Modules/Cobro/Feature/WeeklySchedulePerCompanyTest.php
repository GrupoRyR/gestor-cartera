<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Runs\RunDefinitions;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroPortfolio;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * Each company has its own weekly days (cobro.weekly.schedules): Segurex
 * on Tuesdays and Fridays, Derivados on Tuesdays and Thursdays, both at
 * 17:00 Bogotá time. A company outside cobro.weekly.companies gets no
 * scheduled event, whatever its schedule says.
 */

beforeEach(function () {
    $this->fakes = ContractFakes::install($this->app);
    $this->portfolio = CobroPortfolio::seed($this->fakes);
});

/**
 * The weekly events of the schedule built from the current config, by
 * company.
 *
 * @return Collection<string, ScheduledEvent>
 */
function weeklyEvents(): Collection
{
    app()->forgetInstance(Schedule::class);

    return collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'cobro:cobro-semanal'))
        ->keyBy(fn (ScheduledEvent $event): string => preg_match('/--empresa=["\']?(\w+)/', (string) $event->command, $match) === 1 ? $match[1] : '');
}

it('keeps Segurex on Tuesdays and Fridays and gives Derivados Tuesdays and Thursdays, at 17:00', function () {
    expect(config('cobro.weekly.schedules'))->toBe([
        'SGX' => ['days' => [2, 5], 'time' => '17:00'],
        'SDC' => ['days' => [2, 4], 'time' => '17:00'],
    ]);
});

it('schedules one event per company of the weekly collection, at its own days', function () {
    expect(config('cobro.weekly.companies'))->toBe(['SGX', 'SDC']);

    $events = weeklyEvents();

    expect($events->keys()->sort()->values()->all())->toBe(['SDC', 'SGX'])
        ->and($events['SGX']->expression)->toBe('0 17 * * 2,5')
        ->and($events['SDC']->expression)->toBe('0 17 * * 2,4');

    foreach ($events as $event) {
        expect($event->timezone)->toBe('America/Bogota')
            ->and($event->withoutOverlapping)->toBeTrue();
    }

    expect($events['SGX']->mutexName())->not->toBe($events['SDC']->mutexName());
});

it('schedules and sends nothing for Derivados while it is out of the weekly collection', function () {
    config(['cobro.weekly.companies' => ['SGX']]);
    $this->travelTo(CarbonImmutable::parse('2026-10-22 17:00:00', 'America/Bogota'));

    expect(weeklyEvents()->keys()->all())->toBe(['SGX']);

    $this->artisan('cobro:cobro-semanal')->assertSuccessful();

    expect(Run::query()->where('company', CompanyCode::SDC)->exists())->toBeFalse()
        ->and(collect($this->fakes->mail->sent())->contains(fn ($mail): bool => $mail->company === CompanyCode::SDC))->toBeFalse();
});

it('sends Derivados on Tuesday and Thursday and Segurex on Tuesday and Friday, once a day', function () {
    $events = weeklyEvents();

    foreach (['2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23'] as $day) {
        $this->travelTo(CarbonImmutable::parse("{$day} 17:00:00", 'America/Bogota'));

        foreach ($events as $company => $event) {
            if ($event->isDue($this->app)) {
                $this->artisan("cobro:cobro-semanal --empresa={$company}")->assertSuccessful();
            }
        }
    }

    $slots = fn (CompanyCode $company): array => Run::query()->where('company', $company)->orderBy('scheduled_for')->get()
        ->map(fn (Run $run): string => $run->scheduled_for->setTimezone('America/Bogota')->format('Y-m-d H:i'))->all();

    expect($slots(CompanyCode::SGX))->toBe(['2026-10-20 17:00', '2026-10-23 17:00'])
        ->and($slots(CompanyCode::SDC))->toBe(['2026-10-20 17:00', '2026-10-22 17:00']);
});

it('uses the days of Segurex for a company without days', function () {
    config(['cobro.weekly.schedules.SDC' => ['days' => [], 'time' => '16:30']]);

    expect(app(RunDefinitions::class)->for(RunKind::Weekly)->nextRunAt(CompanyCode::SDC, CarbonImmutable::parse('2026-10-21 10:00', 'America/Bogota'))->format('Y-m-d H:i'))
        ->toBe('2026-10-23 16:30');
});

it('falls back to Tuesdays and Fridays at 17:00 when Segurex has no days either', function () {
    config(['cobro.weekly.schedules' => [
        'SGX' => ['days' => []],
        'SDC' => ['days' => []],
    ]]);

    $events = weeklyEvents();

    expect($events['SGX']->expression)->toBe('0 17 * * 2,5')
        ->and($events['SDC']->expression)->toBe('0 17 * * 2,5')
        ->and(app(RunDefinitions::class)->for(RunKind::Weekly)->nextRunAt(CompanyCode::SDC, CarbonImmutable::parse('2026-10-21 10:00', 'America/Bogota'))->format('Y-m-d H:i'))
        ->toBe('2026-10-23 17:00');
});

it('runs each company at its own time', function () {
    config(['cobro.weekly.schedules.SDC' => ['days' => [2, 4], 'time' => '16:30']]);
    $this->travelTo(CarbonImmutable::parse('2026-10-22 16:30:00', 'America/Bogota'));

    expect(weeklyEvents()['SDC']->isDue($this->app))->toBeTrue();

    $this->artisan('cobro:cobro-semanal --empresa=SDC')->assertSuccessful();

    expect(Run::query()->sole()->scheduled_for->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-10-22 16:30');
});

it('gives each company its own next run', function (string $now, string $sgx, string $sdc) {
    $definition = app(RunDefinitions::class)->for(RunKind::Weekly);
    $at = CarbonImmutable::parse($now, 'America/Bogota');

    expect($definition->nextRunAt(CompanyCode::SGX, $at)->format('Y-m-d H:i'))->toBe($sgx)
        ->and($definition->nextRunAt(CompanyCode::SDC, $at)->format('Y-m-d H:i'))->toBe($sdc);
})->with([
    'monday' => ['2026-10-19 10:00', '2026-10-20 17:00', '2026-10-20 17:00'],
    'tuesday after the run' => ['2026-10-20 17:01', '2026-10-23 17:00', '2026-10-22 17:00'],
    'thursday after the run' => ['2026-10-22 18:00', '2026-10-23 17:00', '2026-10-27 17:00'],
]);

it('shows the next run of the company on the preview', function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'America/Bogota'));
    $analyst = CobroUsers::create(Role::PortfolioAnalyst);

    $this->actingAs($analyst)->get('/cobro/semanal?empresa=SGX')->assertOk()
        ->assertSeeText('23/10/2026 a las 17:00 (hora de Colombia)');

    $this->actingAs($analyst)->get('/cobro/semanal?empresa=SDC')->assertOk()
        ->assertSeeText('22/10/2026 a las 17:00 (hora de Colombia)');
});
