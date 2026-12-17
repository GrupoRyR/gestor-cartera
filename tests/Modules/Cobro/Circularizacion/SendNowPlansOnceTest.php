<?php

use App\Modules\Cobro\Circularizacion\CircularizationRun;
use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Runs\RunPlanner;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroPortfolio;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * The circularization preview plans its clients once per request
 * (RunPlanner::plan), also when «Enviar circularización» can send:
 * ManualCircularization::check() reuses the preview's plan. The POST plans
 * once too, when the run starts. Each planning pass reads the active
 * exclusions once, so counting those queries counts the passes; the
 * first test checks that premise.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    // Wednesday, before the 5th business day (Monday the 9th).
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    CobroPortfolio::seed($this->fakes);
    $this->fakes->cartera->cutoffDate = CarbonImmutable::parse('2026-10-31', 'America/Bogota');
    CobroPortfolio::closeMonth($this->fakes, 2026, 10);
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst, email: 'maria.rojas@segurex.com');
});

/**
 * How many planning passes $request runs: the queries on cobro_exclusiones.
 */
function cobroPlanningPasses(Closure $request): int
{
    $passes = 0;
    DB::listen(function (QueryExecuted $query) use (&$passes): void {
        if (preg_match('/\bfrom\s+[`"]?cobro_exclusiones[`"]?/i', $query->sql) === 1) {
            $passes++;
        }
    });

    $request();

    return $passes;
}

it('reads the exclusions once per planning pass', function () {
    $passes = cobroPlanningPasses(fn () => app(RunPlanner::class)->plan(
        app(CircularizationRun::class),
        CompanyCode::SGX,
        cutoff: CarbonImmutable::parse('2026-10-31', 'America/Bogota'),
    ));

    expect($passes)->toBe(1);
});

it('plans once to show the preview with the send button enabled', function () {
    $passes = cobroPlanningPasses(fn () => $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSee('data-modal-open="circularizacion-enviar-ahora"', false)
        ->assertSeeText('Se envía ya a 2 clientes de Segurex Latam, con la cartera al cierre del 31/10/2026.'));

    expect($passes)->toBe(1);
});

// Once the month's send day has passed, the preview shows the next
// month's run (without its close yet) while the card can still send this
// month's: two cutoffs, so two passes.
// The preview keeps the month's slot until the button sends it, so after
// the business day it still reads the close the button sends.
it('plans once also after the business day of the month has passed', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00:00', 'America/Bogota'));

    $passes = cobroPlanningPasses(fn () => $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()
        ->assertSee('data-modal-open="circularizacion-enviar-ahora"', false)
        ->assertSeeText('con la cartera al cierre del 31/10/2026.'));

    expect($passes)->toBe(1);
});

it('plans once to send now', function () {
    $passes = cobroPlanningPasses(fn () => $this->actingAs($this->analyst)->post('/cobro/circularizacion/SGX/enviar-ahora')
        ->assertSessionHas('status', 'Segurex Latam: circularización en cola para 2 clientes.'));

    expect($passes)->toBe(1)
        ->and(Run::query()->count())->toBe(1);
});

it('shows the send card above the client table, with its confirmation', function () {
    $html = (string) $this->actingAs($this->analyst)->get('/cobro/circularizacion?empresa=SGX')->assertOk()->getContent();

    expect(strpos($html, 'data-modal-open="circularizacion-enviar-ahora"'))->toBeLessThan(strpos($html, 'data-client='))
        ->and($html)->toContain('id="circularizacion-enviar-ahora"')
        ->toContain('Sí, enviar');
});
