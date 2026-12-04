<?php

use App\Modules\Core\Contracts\Data\BrandPalette;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Tests\Fakes\Make;

/*
 * <x-cobro::correo>, the frame of the Cobro mails (design C, «Membrete del
 * manual»): a thin band in the company head color with its logo and a
 * 3 px line in its accent, then the mail on the client's own background, so Outlook's
 * light or dark mode applies, and a light footer.
 */

function cobroFramedMail(CompanyCode $company, bool $test = false, bool $draft = false): string
{
    return (string) test()->blade(
        '<x-cobro::correo :company="$company" title="Aviso" :test="$test" :draft="$draft">Hola</x-cobro::correo>',
        ['company' => Make::company(code: $company), 'test' => $test, 'draft' => $draft],
    );
}

it('heads the mail with the company logo on a thin head-color band and a line in its accent', function (CompanyCode $company, string $cid, int $width, int $height) {
    $html = cobroFramedMail($company);
    $palette = BrandPalette::official($company);
    $name = Make::company(code: $company)->name;

    expect($html)->toContain('data-marco="empresa"')
        // The Segurex head is the brand gray #58595B.
        ->toMatch('/<td data-membrete="'.$company->value.'" style="[^"]*background:'.$palette->head.';border-bottom:3px solid '.$palette->accent.';/')
        ->toContain('<img src="cid:'.$cid.'" width="'.$width.'" height="'.$height.'" alt="'.e($name).'"')
        // Never white text on the accent, never the accent as text.
        ->not->toContain('background:'.$palette->accent)
        ->not->toContain('color:'.$palette->accent);
})->with([
    'Segurex' => [CompanyCode::SGX, 'sgx-membrete', 187, 30],
    'Derivados' => [CompanyCode::SDC, 'sdc-membrete', 163, 40],
]);

it('forces no page background, so Outlook light or dark mode applies', function (CompanyCode $company) {
    $html = cobroFramedMail($company);

    preg_match('/<body style="([^"]*)"/', $html, $body);
    preg_match('/<table data-marco="empresa"[^>]*>/', $html, $wrapper);

    expect($body[1])->not->toContain('background')
        ->toContain("font-family:Helvetica,Arial,'Helvetica Neue',sans-serif;")
        ->toContain('color:'.BrandPalette::official($company)->text.';')
        ->and($wrapper[0])->not->toContain('background')
        ->and($html)->not->toContain('bgcolor')
        ->not->toContain('#f5f4f3');
})->with([CompanyCode::SGX, CompanyCode::SDC]);

it('closes with a light footer', function () {
    expect(cobroFramedMail(CompanyCode::SGX))
        ->toMatch('/<td data-pie="empresa" style="[^"]*border-top:1px solid #e3e0dd;color:#6a6b6e;/')
        ->toContain('Este correo lo envía el área de cartera de Segurex Latam.');
});

it('keeps the test and draft banners under the band', function () {
    $html = cobroFramedMail(CompanyCode::SDC, test: true, draft: true);

    expect($html)->toContain('data-banner="prueba"')->toContain('data-banner="borrador"')
        ->and(strpos($html, 'data-membrete'))->toBeLessThan(strpos($html, 'data-banner="prueba"'));
});
