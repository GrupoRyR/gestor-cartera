<?php

use App\Models\User;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Ryr\Ui\AssetManager;
use Tests\Fakes\FakeCurrentCompany;
use Tests\Feature\Design\Support\Html;

/**
 * The ryr/ui package (marca-ryr 2.0) in the layouts: its stylesheet in
 * <head>, its script at the end of <body>, and on <html> the brand of the
 * selected company and the package version. No data-theme: the app follows
 * the system theme, and so does the package.
 */
function ryrAssetPath(string $file): string
{
    return route('ryr-ui.asset', ['file' => $file, 'id' => app(AssetManager::class)->hash($file)], false);
}

function expectRyrAssets(Html $html): void
{
    expect($html->one('//head/link[@rel="stylesheet"][contains(@href, "/ryr-ui/ryr.css")]')->getAttribute('href'))->toBe(ryrAssetPath('ryr.css'))
        ->and($html->one('//body/script[contains(@src, "/ryr-ui/ryr.js")]')->getAttribute('src'))->toBe(ryrAssetPath('ryr.js'))
        ->and($html->one('//html')->getAttribute('data-ryr-ui'))->toBe(AssetManager::VERSION)
        ->and($html->one('//html')->hasAttribute('data-theme'))->toBeFalse();
}

describe('<x-layouts.app>', function () {
    it('takes the brand of the selected company', function (?CompanyCode $company, string $brand) {
        $this->app->instance(CurrentCompany::class, new FakeCurrentCompany($company));
        $this->actingAs(User::factory()->make());

        $html = Html::parse((string) $this->blade('<x-layouts.app>Contenido</x-layouts.app>'));

        expect($html->one('//html')->getAttribute('data-brand'))->toBe($brand);
        expectRyrAssets($html);
    })->with([
        'Segurex' => [CompanyCode::SGX, 'segurex'],
        'Derivados' => [CompanyCode::SDC, 'derivados'],
        'group view' => [null, 'neutral'],
    ]);
});

describe('<x-layouts.guest>', function () {
    it('is neutral', function () {
        $html = Html::parse((string) $this->blade('<x-layouts.guest>Hola</x-layouts.guest>'));

        expect($html->one('//html')->getAttribute('data-brand'))->toBe('neutral');
        expectRyrAssets($html);
    });
});

it('gives the package tags the nonce that the CSP header of the response allows', function () {
    $response = $this->get(route('core.login'))->assertOk();

    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy'), $allowed);
    $html = Html::parse((string) $response->getContent());
    $tags = [
        $html->one('//head/link[contains(@href, "/ryr-ui/ryr.css")]'),
        $html->one('//head/script[not(@src)][contains(., "ryr:transparencia")]'),
        $html->one('//body/script[contains(@src, "/ryr-ui/ryr.js")]'),
    ];

    expect($allowed[1] ?? null)->not->toBeEmpty();

    foreach ($tags as $tag) {
        expect($tag->getAttribute('nonce'))->toBe($allowed[1]);
    }
});

it('serves the package assets', function (string $file, string $type) {
    $this->get(ryrAssetPath($file))
        ->assertOk()
        ->assertHeader('Content-Type', $type);
})->with([
    'stylesheet' => ['ryr.css', 'text/css; charset=utf-8'],
    'script' => ['ryr.js', 'text/javascript; charset=utf-8'],
]);
