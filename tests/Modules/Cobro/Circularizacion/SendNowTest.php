<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Exclusions\ExclusionList;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\AuditEntry;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroPortfolio;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * «Enviar circularización ahora»: when the close of October arrives before
 * the 5th business day of November 2026 (Monday the 9th), a cartera
 * manager sends that company's circularization at once. It is the same
 * run as the scheduled one (one run per company, kind and slot), so the
 * scheduled command skips that company.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    // Wednesday, before the 5th business day.
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->portfolio = CobroPortfolio::seed($this->fakes);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-10-31', 'America/Bogota');
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst, email: 'maria.rojas@segurex.com');
});

function cobroSendNow(string $company = 'SGX'): TestResponse
{
    return test()->actingAs(test()->analyst)
        ->from('/cobro/circularizacion?empresa='.$company)
        ->post('/cobro/circularizacion/'.$company.'/enviar-ahora');
}

it('serves the button only for the circularization', function () {
    expect(route('cobro.circularizacion.enviar-ahora', ['empresa' => 'SGX'], absolute: false))->toBe('/cobro/circularizacion/SGX/enviar-ahora')
        ->and(Route::has('cobro.semanal.enviar-ahora'))->toBeFalse();

    $this->actingAs($this->analyst)->get('/cobro/semanal')->assertOk()
        ->assertDontSeeText('Enviar circularización ahora');
});

it('asks for confirmation, saying how many clients get it and which close', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);

    $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('Enviar circularización ahora')
        ->assertSee('data-modal-open="circularizacion-enviar-ahora"', false)
        ->assertSeeText('Se envía ya a 2 clientes de Segurex Latam, con la cartera al cierre del 31/10/2026.')
        ->assertSeeText('El envío programado del 09/11/2026 ya no sale para esta empresa.')
        ->assertSee('action="'.route('cobro.circularizacion.enviar-ahora', ['empresa' => 'SGX']).'"', false);
});

it('starts the run of the month at once, and the scheduled run skips that company', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);

    cobroSendNow()->assertRedirect('/cobro/circularizacion?empresa=SGX')
        ->assertSessionHas('status', 'Segurex Latam: circularización en cola para 2 clientes.');

    $run = Run::query()->sole();

    expect($run->company)->toBe(CompanyCode::SGX)
        ->and($run->kind)->toBe(RunKind::Circularization)
        ->and($run->scheduled_for->equalTo(CarbonImmutable::parse('2026-11-09 09:00', 'America/Bogota')))->toBeTrue()
        ->and($run->cutoff_date?->toDateString())->toBe('2026-10-31')
        ->and($run->triggered_by)->toBe($this->analyst->id)
        ->and($this->fakes->mail->sent())->toHaveCount(2);

    Log::spy();
    $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00:00', 'America/Bogota'));

    $this->artisan('cobro:circularizacion')
        ->expectsOutputToContain('Segurex Latam: el envío de Circularización de esta fecha ya se preparó; no se envía de nuevo.')
        ->expectsOutputToContain('Soluciones y Derivados: Circularización en cola para 1 clientes')
        ->assertSuccessful();

    expect(Run::query()->where('company', CompanyCode::SGX)->count())->toBe(1)
        ->and(Run::query()->where('company', CompanyCode::SDC)->count())->toBe(1)
        ->and($this->fakes->mail->sent())->toHaveCount(3);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'already exists')
        && $context === ['company' => 'SGX', 'kind' => 'circularizacion', 'slot' => '2026-11-09 09:00']);
});

it('sends nothing when the audit cannot be written', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);
    $this->app->instance(AuditLogger::class, new class implements AuditLogger
    {
        public function record(string $action, ?string $subjectType = null, int|string|null $subjectId = null, array $changes = [], array $context = []): void
        {
            throw new RuntimeException('The audit log is down.');
        }
    });

    cobroSendNow()->assertRedirect('/cobro/circularizacion?empresa=SGX')
        ->assertSessionHas('error', 'No se pudo enviar la circularización. No salió ningún correo; inténtalo de nuevo.');

    expect(Run::query()->count())->toBe(0);
    $this->fakes->mail->assertNothingSent();
});

it('does not claim nothing went out when it fails after the run was saved', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);
    // Thrown after the commit, where RunPlanner warns that SGX has no saved copies.
    Log::spy();
    Log::shouldReceive('warning')->with('cobro.copies.not_saved', Mockery::any())->andThrow(new RuntimeException('Queue down.'));

    cobroSendNow()->assertRedirect('/cobro/circularizacion?empresa=SGX')
        ->assertSessionHas('error', 'La circularización de Segurex Latam quedó guardada, pero algo falló al ponerla en cola. Revisa el informe de entrega antes de volver a intentarlo.');

    expect(Run::query()->count())->toBe(1);
});

it('audits who started it, the company and the month', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SDC]);

    cobroSendNow('SDC')->assertRedirect();

    $run = Run::query()->sole();

    $this->fakes->audit->assertRecorded('cobro.circularization.manual_started', fn (AuditEntry $entry): bool => $entry->subjectType === 'cobro_run'
        && $entry->subjectId === $run->id
        && $entry->context === ['company' => 'SDC', 'month' => '2026-11', 'cutoff' => '2026-10-31']);
});

it('applies the circularization exclusions active on the day it leaves', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SGX]);
    // Active today (the 4th), expired by the slot (the 9th).
    app(ExclusionList::class)->exclude([$this->portfolio->tornillo->summary], [RunKind::Circularization], 'Paga el viernes', CarbonImmutable::parse('2026-11-06', 'America/Bogota'), null);

    $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('Se envía ya a 1 cliente de Segurex Latam, con la cartera al cierre del 31/10/2026.');

    cobroSendNow()->assertSessionHas('status', 'Segurex Latam: circularización en cola para 1 cliente.');

    expect(RunItem::query()->where('client_id', $this->portfolio->tornillo->summary->id)->sole()->status)->toBe(ItemStatus::Excluded);
});

it('sends the month that was held back once its close arrives after the slot', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00:00', 'America/Bogota'));
    CobroPortfolio::closeMonth($this->fakes, 2026, 10, [CompanyCode::SGX]);

    cobroSendNow()->assertSessionHas('status');

    expect(Run::query()->sole()->scheduled_for->equalTo(CarbonImmutable::parse('2026-11-09 09:00', 'America/Bogota')))->toBeTrue();
});

it('is disabled, with the reason, until the close of the month before arrives', function () {
    $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('Todavía no llega la foto del cierre del 31/10/2026.')
        ->assertDontSee('data-modal-open="circularizacion-enviar-ahora"', false);

    cobroSendNow()->assertRedirect('/cobro/circularizacion?empresa=SGX')
        ->assertSessionHas('error', 'Todavía no llega la foto del cierre del 31/10/2026.');

    expect(Run::query()->count())->toBe(0);
    $this->fakes->mail->assertNothingSent();
});

it('is disabled once the run of the month was started', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);
    $this->artisan('cobro:circularizacion --empresa=SGX')->assertSuccessful();
    $sent = count($this->fakes->mail->sent());

    $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSeeText('La circularización de noviembre de 2026 de Segurex Latam ya se envió o se está enviando.')
        ->assertDontSee('data-modal-open="circularizacion-enviar-ahora"', false);

    cobroSendNow()->assertSessionHas('error', 'La circularización de noviembre de 2026 de Segurex Latam ya se envió o se está enviando.');

    expect(Run::query()->count())->toBe(1)
        ->and($this->fakes->mail->sent())->toHaveCount($sent);
    $this->fakes->audit->assertNothingRecorded();
});

it('is disabled while the format is a draft', function () {
    config(['cobro.circularizacion.draft' => true]);
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);

    cobroSendNow()->assertSessionHas('error', 'La circularización está en borrador: no se envía a los clientes.');

    // Back to the preview even without a Referer.
    $this->actingAs($this->analyst)->post('/cobro/circularizacion/SGX/enviar-ahora')
        ->assertRedirect('/cobro/circularizacion?empresa=SGX');

    expect(Run::query()->count())->toBe(0);
});

it('lets only the cartera managers send it', function () {
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);
    $admin = CobroUsers::create(Role::Admin);

    $this->actingAs($admin)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertDontSeeText('Enviar circularización ahora');
    $this->actingAs($admin)->post('/cobro/circularizacion/SGX/enviar-ahora')->assertForbidden();

    expect(Run::query()->count())->toBe(0);
});

it('rejects a company without the circularization', function () {
    config(['cobro.circularizacion.companies' => ['SGX']]);
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);

    cobroSendNow('SDC')->assertNotFound();
    cobroSendNow('XYZ')->assertNotFound();

    expect(Run::query()->count())->toBe(0);
});
