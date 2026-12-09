<?php

use App\Modules\Core\Contracts\Data\BrandPalette;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Core\Contracts\Enums\Role;
use App\Modules\Core\Infrastructure\Companies\CompanyCatalog;
use App\Modules\Core\Infrastructure\Companies\SessionCurrentCompany;
use Illuminate\Support\Facades\Route;
use Tests\Modules\Core\Support\CoreUsers;

/*
 * Per-company features (core.companies.<CODE>.features): what each company
 * uses of the app. Segurex uses everything; Soluciones y Derivados has no
 * payment supports, advisor portal or commissions, and its commitments are
 * written by the portfolio team.
 */
beforeEach(function () {
    Route::middleware(['web', 'auth', 'company.feature:soportes'])
        ->get('/_pruebas/funcion-soportes', fn (): string => 'ok');
});

it('gives Segurex every feature and Derivados none', function () {
    $catalog = app(CompanyCatalog::class);

    foreach (CompanyFeature::cases() as $feature) {
        expect($catalog->get(CompanyCode::SGX)->has($feature))->toBeTrue()
            ->and($catalog->get(CompanyCode::SDC)->has($feature))->toBeFalse();
    }
});

it('names the features as the config does', function () {
    expect(array_map(fn (CompanyFeature $feature): string => $feature->value, CompanyFeature::cases()))
        ->toBe(['soportes', 'advisor_portal', 'comisiones', 'advisor_writes_commitments']);
});

it('reads the features from the config', function () {
    config(['core.companies.SDC.features.soportes' => true]);
    $catalog = app(CompanyCatalog::class);
    $catalog->refresh();

    expect($catalog->get(CompanyCode::SDC)->has(CompanyFeature::Soportes))->toBeTrue()
        ->and($catalog->get(CompanyCode::SDC)->has(CompanyFeature::Comisiones))->toBeFalse();
});

it('has no feature unless it is given one', function () {
    $company = new Company(CompanyCode::SGX, 'Segurex Latam', 15, BrandPalette::official(CompanyCode::SGX));

    expect($company->has(CompanyFeature::Soportes))->toBeFalse();
});

it('tells whether any of the companies has a feature', function () {
    $catalog = app(CompanyCatalog::class);

    expect(CompanyFeature::Soportes->inAny($catalog->all()))->toBeTrue()
        ->and(CompanyFeature::Soportes->inAny([$catalog->get(CompanyCode::SDC)]))->toBeFalse()
        ->and(CompanyFeature::Soportes->inAny([]))->toBeFalse();
});

it('lets a route through when the active company has the feature', function () {
    $this->actingAs(CoreUsers::create(Role::PortfolioAnalyst, CompanyCode::SGX, CompanyCode::SDC))
        ->withSession([SessionCurrentCompany::SESSION_KEY => 'SGX'])
        ->get('/_pruebas/funcion-soportes')
        ->assertOk();
});

it('answers 404 when the active company lacks the feature', function () {
    $this->actingAs(CoreUsers::create(Role::PortfolioAnalyst, CompanyCode::SGX, CompanyCode::SDC))
        ->withSession([SessionCurrentCompany::SESSION_KEY => 'SDC'])
        ->get('/_pruebas/funcion-soportes')
        ->assertNotFound();
});

it('lets a route through in the group view when one of the companies has the feature', function () {
    $this->actingAs(CoreUsers::create(Role::PortfolioManager, CompanyCode::SGX, CompanyCode::SDC))
        ->withSession([SessionCurrentCompany::SESSION_KEY => 'group'])
        ->get('/_pruebas/funcion-soportes')
        ->assertOk();
});

it('tells whether the companies in view all lack a feature', function () {
    $catalog = app(CompanyCatalog::class);

    expect(CompanyFeature::Soportes->isOffIn([$catalog->get(CompanyCode::SDC)]))->toBeTrue()
        ->and(CompanyFeature::Soportes->isOffIn($catalog->all()))->toBeFalse()
        ->and(CompanyFeature::Soportes->isOffIn([]))->toBeFalse();
});

it('lets through a user who works in no company, such as a module-only role', function () {
    // Comisiones gives its approver and read-only roles from the console,
    // without companies: their scope is empty and stays as it was.
    $this->actingAs(CoreUsers::create(Role::PortfolioAnalyst))
        ->get('/_pruebas/funcion-soportes')
        ->assertOk();
});

it('answers 404 to a user of Derivados only', function () {
    $this->actingAs(CoreUsers::create(Role::PortfolioAnalyst, CompanyCode::SDC))
        ->get('/_pruebas/funcion-soportes')
        ->assertNotFound();
});
