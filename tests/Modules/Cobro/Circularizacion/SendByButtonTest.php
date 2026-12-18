<?php

use App\Models\User;
use App\Modules\Cobro\Circularizacion\Console\PrepareCircularizationCommand;
use App\Modules\Cobro\Circularizacion\ManualCircularization;
use App\Modules\Cobro\Circularizacion\ReadyNotice;
use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Core\Contracts\AvisoService;
use App\Modules\Core\Contracts\Data\Aviso;
use App\Modules\Core\Contracts\Data\Notice;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroPortfolio;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * The circularization goes out only by the «Enviar circularización»
 * button. From the 5th business day of the month (Monday 7 December 2026)
 * the scheduled cobro:circularizacion-lista rings the cartera managers of
 * each company whose close arrived, once a month, and sends no mail.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->portfolio = CobroPortfolio::seed($this->fakes);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-12-06', 'America/Bogota');
});

/**
 * An active user with $role assigned to $companies.
 *
 * @param  list<CompanyCode>  $companies
 */
function cobroManagerOf(Role $role, array $companies, string $email): User
{
    $user = CobroUsers::create($role, email: $email);

    foreach ($companies as $company) {
        $user->companies()->attach($company->value);
    }

    return $user;
}

/**
 * @return list<Aviso>
 */
function cobroReadyNotices(): array
{
    return array_values(array_filter(test()->fakes->avisos->sent(), fn (Aviso $aviso): bool => $aviso->kind === ReadyNotice::KIND));
}

function cobroScheduledEvent(string $command): ?ScheduledEvent
{
    return collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_ends_with((string) $event->command, $command));
}

it('no longer schedules the circularization send', function () {
    expect(cobroScheduledEvent('cobro:circularizacion'))->toBeNull();
});

it('schedules the ready notice every day at 09:00, Bogotá time', function (string $moment) {
    $event = cobroScheduledEvent('cobro:circularizacion-lista');
    $this->travelTo(CarbonImmutable::parse($moment, 'America/Bogota'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 9 * * *')
        ->and($event->timezone)->toBe('America/Bogota')
        ->and($event->filtersPass($this->app))->toBeTrue();
})->with([
    'Tue 1 December 2026, before the business day' => ['2026-12-01 09:00'],
    'Mon 7 December 2026, the business day' => ['2026-12-07 09:00'],
    'Fri 1 January 2027' => ['2027-01-01 09:00'],
]);

it('rings the new month only from its business day', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Bogota'));
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();
    expect(cobroReadyNotices())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();
    expect(cobroReadyNotices())->toHaveCount(1);
});

it('resolves the open notice of the month before as soon as the new month starts', function () {
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SGX]);
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    // Friday 4 December, before the 5th business day: the preview already
    // shows December, so November's notice can no longer be sent.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Bogota'));
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect($this->fakes->avisos->resolvedKeys())->toContain('cobro.circularizacion.SGX.2026-11')
        ->and(cobroReadyNotices())->toHaveCount(1);
});

it('resolves the earlier notices also in a month without close or without recipients', function (bool $close) {
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SGX]);
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));

    if ($close) {
        CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
        $analyst->forceFill(['is_active' => false])->save();
    }

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect($this->fakes->avisos->resolvedKeys())->toContain('cobro.circularizacion.SGX.2026-11')
        ->and(cobroReadyNotices())->toHaveCount(1);
})->with([
    'the close of November never arrives' => [false],
    'nobody to ring in December' => [true],
]);

it('says the preview waits for the close instead of being ready while it has not arrived', function () {
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    $this->actingAs($analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('Espera la foto del cierre del 30/11/2026; cuando llegue, la revisas y la envías con el botón')
        ->assertDontSeeText('Lista para revisar');
});

it('rings the cartera managers of the company once the close arrived, and sends no mail', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $manager = cobroManagerOf(Role::PortfolioManager, [CompanyCode::SGX, CompanyCode::SDC], 'gerente@segurex.com');
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SDC], 'otra.empresa@segurex.com');
    cobroManagerOf(Role::SalesAdvisor, [CompanyCode::SGX], 'asesor@segurex.com');
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'inactiva@segurex.com')->forceFill(['is_active' => false])->save();

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    $notices = cobroReadyNotices();

    expect($notices)->toHaveCount(1)
        ->and($notices[0]->recipients)->toBe([$analyst->id, $manager->id])
        ->and($notices[0]->company)->toBe('SGX')
        ->and($notices[0]->key)->toBe('cobro.circularizacion.SGX.2026-12')
        ->and($notices[0]->title)->toBe('La circularización de Segurex Latam al cierre del 30/11/2026 está lista para revisar')
        ->and($notices[0]->body)->toBe('Revisa la vista previa y envíala con el botón «Enviar circularización».')
        ->and(Run::query()->count())->toBe(0);
    $this->fakes->mail->assertNothingSent();
});

it('rings once a month, however many days it runs', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 09:00:00', 'America/Bogota'));
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect(cobroReadyNotices())->toHaveCount(1);
});

it('waits for the close, and rings the day it arrives', function () {
    Log::spy();
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    $this->artisan(PrepareCircularizationCommand::class, ['--empresa' => ['SGX']])->assertSuccessful();

    expect(cobroReadyNotices())->toBe([]);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'Circularization not ready')
            && $context === ['company' => 'SGX', 'close' => '2026-11-30'])
        ->once();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $this->artisan(PrepareCircularizationCommand::class, ['--empresa' => ['SGX']])->assertSuccessful();

    expect(cobroReadyNotices())->toHaveCount(1);
});

it('does not ring a company whose circularization of the month was already sent', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->actingAs($analyst)->post('/cobro/circularizacion/SGX/enviar-ahora')->assertSessionHas('status');

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect(cobroReadyNotices())->toBe([]);
});

it('does not ring while the format is a draft', function () {
    config(['cobro.circularizacion.draft' => true]);
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect(cobroReadyNotices())->toBe([]);
});

it('resolves the notice of an earlier month that was never sent when it rings the new month', function () {
    cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SGX]);
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect(cobroReadyNotices())->toHaveCount(2)
        ->and($this->fakes->avisos->resolvedKeys())->toContain('cobro.circularizacion.SGX.2026-11')
        ->not->toContain('cobro.circularizacion.SGX.2026-12');
});

it('resolves its own notice when the button sends the circularization while it rings', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');

    // Open notices by key, as Core keeps them. The button sends between the
    // command's hasStarted() and its notice: its resolve() finds nothing open.
    $avisos = new class($analyst->id) implements AvisoService
    {
        /** @var array<string, bool> */
        public array $open = [];

        private bool $raced = false;

        public function __construct(private readonly int $userId) {}

        public function send(Aviso $aviso): void
        {
            if (! $this->raced) {
                $this->raced = true;
                $manual = app(ManualCircularization::class);
                $manual->start($manual->check(CompanyCode::SGX, countPending: false), $this->userId);
            }

            $this->open[(string) $aviso->key] = true;
        }

        public function resolve(string $key): int
        {
            $count = isset($this->open[$key]) && $this->open[$key] ? 1 : 0;

            if (isset($this->open[$key])) {
                $this->open[$key] = false;
            }

            return $count;
        }

        public function linkUsing(string $kind, Closure $resolver): void {}
    };
    $this->app->instance(AvisoService::class, $avisos);

    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    expect(Run::query()->count())->toBe(1)
        ->and($avisos->open)->toBe(['cobro.circularizacion.SGX.2026-12' => false]);
});

it('resolves the notice when the button sends the circularization', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->artisan(PrepareCircularizationCommand::class)->assertSuccessful();

    $this->actingAs($analyst)->post('/cobro/circularizacion/SGX/enviar-ahora')->assertSessionHas('status');

    $this->fakes->avisos->assertResolved('cobro.circularizacion.SGX.2026-12');
});

it('sends the circularization even when the notice cannot be resolved', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->app->instance(AvisoService::class, new class implements AvisoService
    {
        public function send(Aviso $aviso): void {}

        public function resolve(string $key): int
        {
            throw new RuntimeException('The notices table is locked.');
        }

        public function linkUsing(string $kind, Closure $resolver): void {}
    });

    $this->actingAs($analyst)->post('/cobro/circularizacion/SGX/enviar-ahora')
        ->assertSessionHas('status', 'Segurex Latam: circularización en cola para 2 clientes.');

    expect(Run::query()->count())->toBe(1)
        ->and($this->fakes->mail->sent())->toHaveCount(2);
});

it('resolves the notice when the console sends the circularization', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);

    $this->artisan('cobro:circularizacion --empresa=SGX')->assertSuccessful();

    $this->fakes->avisos->assertResolved('cobro.circularizacion.SGX.2026-12');
});

it('opens the preview of the company from the bell', function () {
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->actingAs($analyst);

    $notice = new Notice(1, $analyst->id, 'SGX', ReadyNotice::KIND, 'Lista', null, null, null, 'cobro.circularizacion.SGX.2026-12', [], null, null, CarbonImmutable::now());

    expect(ReadyNotice::link($notice))->toBe(route('cobro.circularizacion.show', ['empresa' => 'SGX']));

    $this->actingAs(CobroUsers::create(Role::SalesAdvisor, email: 'asesor@segurex.com'));
    expect(ReadyNotice::link($notice))->toBeNull();
});

it('keeps the month of the preview and the button until the circularization is sent', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 11, [CompanyCode::SGX]);
    $analyst = cobroManagerOf(Role::PortfolioAnalyst, [CompanyCode::SGX], 'analista@segurex.com');
    $this->travelTo(CarbonImmutable::parse('2026-12-14 11:00:00', 'America/Bogota'));

    $this->actingAs($analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('Lista para revisar el 07/12/2026; la envías tú con el botón')
        ->assertSeeText('Corte de la cartera: 30/11/2026')
        ->assertSeeText('Enviar circularización')
        ->assertDontSeeText('Enviar circularización ahora')
        ->assertDontSeeText('El envío programado')
        ->assertSee('data-modal-open="circularizacion-enviar-ahora"', false);
});
