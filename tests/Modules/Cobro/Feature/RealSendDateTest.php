<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Domain\Runs\RunStatus;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * The collection report, its export and the delivery report date a run by
 * the day it really went out (cobro_runs.started_at), not by its slot
 * (scheduled_for, which stays the uniqueness rule). A circularization sent
 * early with «Enviar circularización ahora» (slot Monday 2026-11-09, sent
 * Wednesday the 4th) shows from the 4th; a scheduled run, sent at its slot,
 * keeps its date.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-05 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst);
});

/**
 * A completed SGX run of $kind at slot $scheduledFor, started at
 * $startedAt (both Bogotá), with one sent item for $client.
 */
function realSendDateRun(RunKind $kind, string $scheduledFor, string $startedAt, string $client): Run
{
    $timezone = (string) config('app.timezone');
    $started = CarbonImmutable::parse($startedAt, 'America/Bogota')->setTimezone($timezone);

    $run = Run::query()->create([
        'company' => CompanyCode::SGX,
        'kind' => $kind,
        'status' => RunStatus::Completed,
        'scheduled_for' => CarbonImmutable::parse($scheduledFor, 'America/Bogota')->setTimezone($timezone),
        'started_at' => $started,
        'finished_at' => $started->addMinutes(5),
    ]);

    RunItem::query()->create([
        'run_id' => $run->id,
        'client_id' => 8000 + $run->id,
        'client_code' => 'C'.$run->id,
        'client_name' => $client,
        'tax_id' => '900'.$run->id,
        'recipients' => ['tesoreria@cliente.example'],
        'amount' => '1000000.00',
        'invoice_count' => 1,
        'status' => ItemStatus::Sent,
        'sent_at' => $started->addMinute(),
    ]);

    return $run;
}

function realSendDateEarly(): Run
{
    return realSendDateRun(RunKind::Circularization, '2026-11-09 09:00', '2026-11-04 10:00', 'Cliente Anticipado SAS');
}

it('lists an early circularization from the day it was sent, with that date', function () {
    realSendDateEarly();

    $this->actingAs($this->analyst)->get('/cobro/informe')->assertOk()
        ->assertSeeText('Cliente Anticipado SAS')
        ->assertSeeText('04/11/2026')
        ->assertDontSeeText('09/11/2026');

    $this->actingAs($this->analyst)->get('/cobro/informe?desde=2026-11-04&hasta=2026-11-04')->assertOk()
        ->assertSeeText('Cliente Anticipado SAS');

    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00:00', 'America/Bogota'));

    $this->actingAs($this->analyst)->get('/cobro/informe?desde=2026-11-09&hasta=2026-11-09')->assertOk()
        ->assertDontSeeText('Cliente Anticipado SAS');
});

it('keeps a scheduled run on its scheduled day', function () {
    realSendDateRun(RunKind::Weekly, '2026-10-27 17:00', '2026-10-27 17:00:20', 'Cliente Semanal SAS');

    $this->actingAs($this->analyst)->get('/cobro/informe?desde=2026-10-27&hasta=2026-10-27')->assertOk()
        ->assertSeeText('Cliente Semanal SAS')
        ->assertSeeText('27/10/2026');

    $this->actingAs($this->analyst)->get('/cobro/informe?desde=2026-10-28&hasta=2026-11-05')->assertOk()
        ->assertDontSeeText('Cliente Semanal SAS');
});

it('dates the export by the day each run was sent', function () {
    realSendDateEarly();
    realSendDateRun(RunKind::Weekly, '2026-10-27 17:00', '2026-10-27 17:00:20', 'Cliente Semanal SAS');

    $response = $this->actingAs($this->analyst)->get('/cobro/informe/exportar')->assertOk();

    $reader = new Reader;
    $reader->open($response->baseResponse->getFile()->getPathname());
    $dates = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $first = $row->toArray()[0] ?? null;
            $dates[] = $first instanceof DateTimeInterface ? $first->format('Y-m-d') : $first;
        }
    }

    $reader->close();

    expect(array_slice($dates, 1))->toBe(['2026-11-04', '2026-10-27']);
});

it('orders and dates the delivery report by the day each run was sent', function () {
    $early = realSendDateEarly();
    $weekly = realSendDateRun(RunKind::Weekly, '2026-11-04 17:00', '2026-11-04 17:00:15', 'Cliente Semanal SAS');

    $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()
        ->assertSeeInOrder(['data-run="'.$weekly->id.'"', 'data-run="'.$early->id.'"'], false)
        ->assertDontSeeText('09/11/2026');

    $this->actingAs($this->analyst)->get('/cobro/lotes/'.$early->id)->assertOk()
        ->assertSeeText('Circularización del 04/11/2026');
});
