<?php

use App\Models\User;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Support\Navigation\NavRegistry;
use Carbon\CarbonImmutable;
use Tests\Modules\Asesores\Support\AdvisorWorld;
use Tests\Modules\Core\Support\CarteraRecords;
use Tests\Modules\Core\Support\CompanyFeatures;

/*
 * Soluciones y Derivados has no advisor portal (core.companies.SDC.features):
 * with SDC selected no Asesores entry shows and its pages answer 404. In the
 * group view the portal opens on the Segurex clients only.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(AdvisorWorld::TODAY, 'America/Bogota'));
    $this->world = AdvisorWorld::create();
    CompanyFeatures::turn(CompanyCode::SDC, CompanyFeature::AdvisorPortal, false);
});

/**
 * @return list<string>
 */
function asesoresEntriesOf(User $user): array
{
    $keys = array_map(fn ($item): string => $item->key, app(NavRegistry::class)->visibleTo($user));

    return array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'asesores.')));
}

it('hides every Asesores entry with SDC selected', function () {
    $this->actingAs($this->world->gloria);
    CarteraRecords::switchTo(CompanyCode::SDC);

    expect(asesoresEntriesOf($this->world->gloria))->toBe([]);
});

it('keeps the Asesores entries with SGX selected and in the group view', function (?CompanyCode $company) {
    $this->actingAs($this->world->gloria);
    CarteraRecords::switchTo($company);

    expect(asesoresEntriesOf($this->world->gloria))
        ->toBe(['asesores.resumen', 'asesores.clientes', 'asesores.agenda', 'asesores.historico', 'asesores.equipo']);
})->with(['SGX' => [CompanyCode::SGX], 'grupo' => [null]]);

it('answers 404 on the Asesores pages with SDC selected', function (string $uri) {
    $this->actingAs($this->world->gloria)->withSession(['core.company' => 'SDC'])->get($uri)->assertNotFound();
})->with([
    'resumen' => ['/asesores'],
    'clientes' => ['/asesores/clientes'],
    'agenda' => ['/asesores/agenda'],
    'historico' => ['/asesores/historico'],
    'equipo' => ['/asesores/equipo'],
]);

it('opens the portal on the Segurex clients only in the group view', function () {
    $this->actingAs($this->world->gloria)->withSession(['core.company' => 'group'])->get('/asesores/clientes')
        ->assertOk()
        ->assertSeeText('Comercial Castaño')
        ->assertDontSeeText('Granos Giraldo')
        ->assertDontSeeText('Jardines Jaramillo');
});
