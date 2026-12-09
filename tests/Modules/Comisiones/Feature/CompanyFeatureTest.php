<?php

use App\Models\User;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use App\Support\Navigation\NavRegistry;
use Database\Seeders\DatabaseSeeder;
use Spatie\Permission\Models\Role as SpatieRole;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\FakeCurrentCompany;

/*
 * Soluciones y Derivados has no commissions (core.companies.SDC.features):
 * with SDC selected no Comisiones entry shows and its pages answer 404.
 * Segurex, and the group view, keep them.
 */
beforeEach(function () {
    $this->fakes = ContractFakes::install($this->app);
    $this->seed(DatabaseSeeder::class);
    $this->manager = User::factory()->create();
    $this->manager->assignRole(SpatieRole::findOrCreate(Role::PortfolioManager->value, 'web'));
});

/**
 * @return list<string>
 */
function comisionesMenuKeys(User $user): array
{
    return collect(app(NavRegistry::class)->visibleTo($user))
        ->pluck('key')
        ->filter(fn (string $key): bool => str_starts_with($key, 'comisiones.'))
        ->values()
        ->all();
}

it('hides every Comisiones entry with SDC selected', function () {
    $this->fakes->currentCompany->switchTo(CompanyCode::SDC);
    $this->actingAs($this->manager);

    expect(comisionesMenuKeys($this->manager))->toBe([]);
});

it('keeps the Comisiones entries with SGX selected and in the group view', function (?CompanyCode $company) {
    $this->fakes->currentCompany->switchTo($company);
    $this->actingAs($this->manager);

    expect(comisionesMenuKeys($this->manager))->toContain('comisiones.tablero', 'comisiones.parametros');
})->with(['SGX' => [CompanyCode::SGX], 'grupo' => [null]]);

it('answers 404 on the Comisiones pages with SDC selected', function (string $route) {
    $this->fakes->currentCompany->switchTo(CompanyCode::SDC);

    $this->actingAs($this->manager)->get(route($route))->assertNotFound();
})->with(['comisiones.tablero', 'comisiones.liquidacion', 'comisiones.parametros.index', 'comisiones.auditoria.index']);

it('opens the Comisiones dashboard with SGX selected', function () {
    $this->actingAs($this->manager)->get(route('comisiones.tablero'))->assertOk();
});

it('keeps the entries and pages of a module role given without companies', function () {
    // comisiones:rol gives comisiones_aprobador without companies, so the
    // approver works in no company: the switch does not apply to them.
    $approver = User::factory()->create();
    $approver->assignRole(SpatieRole::findOrCreate('comisiones_aprobador', 'web'));
    app()->instance(CurrentCompany::class, new FakeCurrentCompany(null, []));
    $this->actingAs($approver);

    expect(comisionesMenuKeys($approver))->toContain('comisiones.tablero');

    $this->get(route('comisiones.tablero'))->assertOk();
});

it('still sends a guest to the login', function () {
    $this->get(route('comisiones.tablero'))->assertRedirect('/login');
});
