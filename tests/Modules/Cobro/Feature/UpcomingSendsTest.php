<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Runs\SlotCancellations;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\FakeCurrentCompany;
use Tests\Modules\Cobro\Support\CobroUsers;
use Tests\Modules\Cobro\Support\VisibleText;

/*
 * «Próximos envíos» on /cobro/lotes: the weekly collection sends of the
 * next 14 days of the companies in view that have not started, and who
 * cancelled one, when and why.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->fakes = ContractFakes::install($this->app);
    // Wednesday 21 Oct 2026, 10:00: Segurex sends Fri 23, Tue 27, Fri 30
    // Oct and Tue 3 Nov; Derivados Thu 22, Tue 27, Thu 29 Oct and Tue 3 Nov.
    $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'America/Bogota'));
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst, 'Laura Analista');
});

function cobroLotesText(): string
{
    return VisibleText::of((string) test()->actingAs(test()->analyst)->get('/cobro/lotes')->assertOk()->getContent());
}

it('lists the next weekly sends of the company in view', function () {
    expect(cobroLotesText())->toContain('Próximos envíos')
        ->toContain('23/10/2026 17:00')
        ->toContain('27/10/2026 17:00')
        ->toContain('30/10/2026 17:00')
        ->toContain('03/11/2026 17:00')
        // Derivados is out of view, and Fri 6 Nov is past the 14 days.
        ->not->toContain('22/10/2026 17:00')
        ->not->toContain('06/11/2026');
});

it('lists both companies in the group view', function () {
    $this->app->instance(CurrentCompany::class, FakeCurrentCompany::group());

    expect(cobroLotesText())->toContain('22/10/2026 17:00')
        ->toContain('23/10/2026 17:00');
});

it('shows who cancelled a send, when and why', function () {
    $manager = CobroUsers::create(Role::PortfolioManager, 'Pedro Cartera');
    app(SlotCancellations::class)->cancel(CompanyCode::SGX, CarbonImmutable::parse('2026-10-23 17:00', 'America/Bogota'), 'Cierre de inventario', $manager->id);

    expect(cobroLotesText())->toContain('Cancelado')
        ->toContain('Pedro Cartera lo canceló el 21/10/2026 10:00: Cierre de inventario');
});

it('drops a send once it started', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:30:00', 'America/Bogota'));
    // A run by hand before the hour belongs to today's 17:00 slot.
    $this->artisan('cobro:cobro-semanal --empresa=SGX')->assertSuccessful();

    expect(cobroLotesText())->not->toContain('23/10/2026 17:00')
        ->toContain('27/10/2026 17:00');
});

it('leaves the list out of the circularization filter', function () {
    $this->actingAs($this->analyst)->get('/cobro/lotes?tipo=circularizacion')
        ->assertOk()
        ->assertDontSeeText('Próximos envíos');
});
