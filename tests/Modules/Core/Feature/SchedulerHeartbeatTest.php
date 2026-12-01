<?php

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/*
 * deploy/deploy.sh waits for this file after a deploy: a fresh heartbeat
 * proves that the cron line runs the scheduler of the new code.
 */
beforeEach(function () {
    $this->storage = sys_get_temp_dir().'/scheduler-heartbeat-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->storage.'/app');
    $this->app->useStoragePath($this->storage);
});

afterEach(function () {
    File::deleteDirectory($this->storage);
});

function heartbeatEvent(): ScheduledEvent
{
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (ScheduledEvent $event): bool => $event->description === 'core:latido',
    ));

    expect($events)->toHaveCount(1);

    return $events[0];
}

it('runs every minute under a name schedule:list shows, without an overlap lock', function () {
    $heartbeat = heartbeatEvent();

    expect($heartbeat->expression)->toBe('* * * * *')
        ->and($heartbeat->withoutOverlapping)->toBeFalse();
});

it('writes the current time to storage/app/scheduler-heartbeat', function () {
    $this->travelTo(Carbon::parse('2026-12-01 10:15:00', 'America/Bogota'));

    heartbeatEvent()->run(app());

    expect(file_get_contents($this->storage.'/app/scheduler-heartbeat'))->toBe('2026-12-01T10:15:00-05:00');
});

it('overwrites the previous heartbeat', function () {
    file_put_contents($this->storage.'/app/scheduler-heartbeat', 'old');
    $this->travelTo(Carbon::parse('2026-12-01 10:16:00', 'America/Bogota'));

    heartbeatEvent()->run(app());

    expect(file_get_contents($this->storage.'/app/scheduler-heartbeat'))->toBe('2026-12-01T10:16:00-05:00');
});
