<?php

use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Core\Http\Middleware\EnsureCompanyFeature;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Every route the modules guard with company.feature:<name>. The middleware
 * lets an empty scope through (a user without companies), and a guest has an
 * empty scope too, so auth must run first; an unknown <name> would be a 500.
 */

/**
 * @return list<array{route: RoutingRoute, middleware: list<string>, feature: string}>
 */
function companyFeatureRoutes(): array
{
    $guarded = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = array_values(array_filter($route->gatherMiddleware(), is_string(...)));

        foreach ($middleware as $name) {
            if (str_starts_with($name, EnsureCompanyFeature::ALIAS.':')) {
                $guarded[] = ['route' => $route, 'middleware' => $middleware, 'feature' => Str::after($name, ':')];
            }
        }
    }

    return $guarded;
}

it('guards the routes of Soportes and Comisiones', function () {
    $features = array_unique(array_column(companyFeatureRoutes(), 'feature'));

    expect($features)->toContain(CompanyFeature::Soportes->value, CompanyFeature::Comisiones->value);
});

it('guards every route of the module with its feature, the API included', function (string $module, CompanyFeature $feature) {
    $routes = array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), $module.'.')
            || preg_match('#^(api/)?'.$module.'(/|$)#', $route->uri()) === 1,
    ));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect(in_array(EnsureCompanyFeature::ALIAS.':'.$feature->value, $route->gatherMiddleware(), true))
            ->toBeTrue($route->uri().' is not guarded');
    }
})->with([
    'Soportes' => ['soportes', CompanyFeature::Soportes],
    'Comisiones' => ['comisiones', CompanyFeature::Comisiones],
    'Asesores' => ['asesores', CompanyFeature::AdvisorPortal],
]);

it('names only known features', function () {
    foreach (companyFeatureRoutes() as $guarded) {
        expect(CompanyFeature::tryFrom($guarded['feature']))
            ->not->toBeNull($guarded['route']->uri().' names '.$guarded['feature']);
    }
});

it('authenticates before checking the feature', function () {
    foreach (companyFeatureRoutes() as $guarded) {
        $auth = array_search('auth', $guarded['middleware'], true);
        $feature = array_search(EnsureCompanyFeature::ALIAS.':'.$guarded['feature'], $guarded['middleware'], true);

        expect($auth)->not->toBeFalse($guarded['route']->uri().' has no auth')
            ->and($auth)->toBeLessThan($feature, $guarded['route']->uri().' checks the feature first');
    }
});

it('sends a guest to sign in on the guarded pages', function () {
    $checked = [];

    foreach (companyFeatureRoutes() as $guarded) {
        $uri = (string) preg_replace('/\{[^}]+\?\}/', '', $guarded['route']->uri());

        // Required parameters have their own formats (periods, kinds); the
        // pages without them share the same middleware stack.
        if (! in_array('GET', $guarded['route']->methods(), true) || str_contains($uri, '{')) {
            continue;
        }

        $this->get('/'.trim($uri, '/'))->assertRedirect('/login');
        $checked[$guarded['feature']] = true;
    }

    expect(array_keys($checked))->toContain(CompanyFeature::Soportes->value, CompanyFeature::Comisiones->value);
});
