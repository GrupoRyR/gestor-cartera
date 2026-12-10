<?php

use App\Modules\Cobro\Circularizacion\CircularizationRun;
use App\Modules\Cobro\Domain\Runs\NoticeData;
use App\Modules\Cobro\Domain\Runs\RenderedMail;
use App\Modules\Core\Contracts\Data\BrandPalette;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Tests\Fakes\Make;
use Tests\Modules\Cobro\Support\VisibleText;

/*
 * The monthly circularization mail in the format each company sends today
 * (the Segurex and Derivados mails of the May 2026 close).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 09:00:00', 'America/Bogota'));
});

function cobroCircInvoice(string $number, string $issued, string $due, int $days, float $balance, CompanyCode $company = CompanyCode::SGX): Invoice
{
    return Make::invoice(
        company: $company,
        documentNumber: $number,
        issuedAt: CarbonImmutable::parse($issued, 'America/Bogota'),
        dueAt: CarbonImmutable::parse($due, 'America/Bogota'),
        amount: $balance,
        daysOverdue: $days,
        advisorCode: 23,
    );
}

/**
 * A client of $company at the 2026-10-31 close: one invoice not due yet
 * (-29 days) and one overdue.
 */
function cobroCircNotice(CompanyCode $company, string $name = 'GOMEZ GOMEZ JOSE GREGORIO', ?string $cutoff = '2026-10-31'): NoticeData
{
    return new NoticeData(
        clientName: $name,
        taxId: '18004288',
        invoices: [
            cobroCircInvoice('8734', '2026-09-30', '2026-10-30', 1, 8_877_847, $company),
            cobroCircInvoice('8736', '2026-10-30', '2026-11-29', -29, 3_540_295, $company),
        ],
        cutoffDate: $cutoff === null ? null : CarbonImmutable::parse($cutoff, 'America/Bogota'),
        clientCode: 'CN0842',
        group: 'INDUSTRIAL',
        paymentTerms: '30 DIAS',
        advisorNames: [23 => 'MARIA DEL CARMEN PEÑA ARIZA'],
        advisorCode: 23,
    );
}

function cobroCircRender(CompanyCode $company, ?NoticeData $notice = null, bool $test = false): RenderedMail
{
    return app(CircularizationRun::class)->render(Make::company(code: $company), $notice ?? cobroCircNotice($company), $test);
}

/**
 * The header texts of the invoice table, in order.
 *
 * @return list<string>
 */
function cobroCircHeaders(string $html): array
{
    preg_match_all('/<th scope="col"[^>]*>(.*?)<\/th>/s', $html, $matches);

    return array_map(fn (string $header): string => trim(html_entity_decode($header)), $matches[1]);
}

it('titles the mail with the cutoff date in words, as each company writes it', function (CompanyCode $company, string $cutoff, string $subject) {
    expect(cobroCircRender($company, cobroCircNotice($company, cutoff: $cutoff))->subject)->toBe($subject);
})->with([
    'Segurex, day and month of the close' => [CompanyCode::SGX, '2026-10-31', 'SGX-Circularización Cartera cierre al 31 de octubre'],
    'Segurex, November close' => [CompanyCode::SGX, '2026-11-30', 'SGX-Circularización Cartera cierre al 30 de noviembre'],
    'Segurex, December close' => [CompanyCode::SGX, '2026-12-31', 'SGX-Circularización Cartera cierre al 31 de diciembre'],
    'Derivados, with «del» before the year' => [CompanyCode::SDC, '2026-10-31', 'Circularización de Cartera – Corte al 31 de octubre del 2026'],
]);

it('writes a dash for the cutoff date when the snapshot has none', function () {
    $mail = cobroCircRender(CompanyCode::SDC, cobroCircNotice(CompanyCode::SDC, cutoff: null));

    expect($mail->subject)->toBe('Circularización de Cartera – Corte al —')
        ->and(VisibleText::of($mail->html))->toContain('con corte al —.');
});

it('writes the Derivados texts, with the client and the cutoff in bold', function () {
    $mail = cobroCircRender(CompanyCode::SDC);
    $text = VisibleText::of($mail->html);

    expect($text)->toContain('Buen día Estimado cliente GOMEZ GOMEZ JOSE GREGORIO Cordial saludo, Con el fin de mantener actualizada nuestra información contable y dar cumplimiento a nuestros procesos de conciliación, nos permitimos circularizar el estado de su cartera con corte al 31 de octubre de 2026.')
        ->toContain('Agradecemos validar el saldo registrado y, en caso de presentarse alguna diferencia, remitirnos sus observaciones y/o soportes correspondientes dentro de los próximos cinco (5) días hábiles, a los correos cartera@derivadoscol.com y miguel.martinez@derivadoscol.com.')
        ->toContain('En caso de estar de acuerdo con la información suministrada, agradeceremos nos confirme su conformidad por este mismo medio. Su colaboración es fundamental para garantizar la correcta gestión y conciliación de nuestras cuentas.')
        // The company's signature (cobro::correos.firma) follows the closing text.
        ->toContain('Quedamos atentos a cualquier inquietud. Cordialmente, María Paula Alvarez Auxiliar de Cartera Móvil: +3153654788')
        ->and($mail->html)->toContain('Estimado cliente <strong>GOMEZ GOMEZ JOSE GREGORIO</strong>')
        ->toContain('<strong>corte al 31 de octubre de 2026</strong>')
        ->toContain('<strong>cinco (5) días hábiles</strong>')
        ->toContain('data-firma="SDC"');
});

it('writes the Segurex texts, with only the signer name in bold', function () {
    $mail = cobroCircRender(CompanyCode::SGX);
    $text = VisibleText::of($mail->html);

    expect($text)->toContain('Buen día Estimado cliente GOMEZ GOMEZ JOSE GREGORIO Cordial saludo, Con el fin de mantener actualizada nuestra información contable y dar cumplimiento a nuestros procesos de conciliación, nos permitimos circularizar el estado de su cartera con corte al 31 de octubre de 2026.')
        ->toContain('dentro de los próximos cinco (5) días hábiles, a los correos cartera@segurex.com, creditosgx@outlook.com y miguel.martinez@segurex.com.')
        ->toContain('Quedamos atentos a cualquier inquietud Cordialmente, María Paula Alvarez Auxiliar de Cartera')
        ->and($mail->html)->toContain('Estimado cliente GOMEZ GOMEZ JOSE GREGORIO')
        ->toMatch('/<strong style="color:[^"]+;">María Paula Alvarez<\/strong>/')
        ->not->toContain('<strong>GOMEZ GOMEZ JOSE GREGORIO</strong>')
        ->not->toContain('<strong>corte al')
        ->not->toContain('<strong>Cordialmente,</strong>');
});

it('lists the columns of each company in the order of its original, without Mora or Moneda', function (CompanyCode $company, array $headers) {
    $html = cobroCircRender($company)->html;

    expect(cobroCircHeaders($html))->toBe($headers)
        ->and(VisibleText::of($html))->not->toContain('Mora')->not->toContain('Moneda');
})->with([
    'Segurex' => [CompanyCode::SGX, ['Comercial', 'Cod.Cliente', 'Razón Social', 'NIT', 'Doc', 'Fecha Factura', 'Condiciones de Pago', 'Fecha Vencimiento', 'Dias', 'Total']],
    'Derivados' => [CompanyCode::SDC, ['NIT', 'Unidad de Negocio', 'Cod. Cliente', 'Razon Social', 'No. FV', 'Fecha Factura', 'Condiciones de pago', 'Fecha Vencimiento', 'dias', 'Total']],
]);

it('fills each row like the original, with signed days and the total', function () {
    $text = VisibleText::of(cobroCircRender(CompanyCode::SGX)->html);

    expect($text)->toContain('Segurex Latam Comercial')
        ->toContain('23 MARIA DEL CARMEN PEÑA ARIZA CN0842 GOMEZ GOMEZ JOSE GREGORIO 18004288 8734 30/09/2026 30 DIAS 30/10/2026 1 $ 8.877.847')
        ->toContain('8736 30/10/2026 30 DIAS 29/11/2026 -29 $ 3.540.295')
        ->toContain('$ 12.418.142');
});

it('puts the Derivados business unit after the NIT', function () {
    $text = VisibleText::of(cobroCircRender(CompanyCode::SDC)->html);

    expect($text)->toContain('Soluciones y Derivados NIT')
        ->toContain('18004288 INDUSTRIAL CN0842 GOMEZ GOMEZ JOSE GREGORIO 8736 30/10/2026 30 DIAS 29/11/2026 -29 $ 3.540.295');
});

it('gives the table a light header with a line in the company accent', function (CompanyCode $company) {
    $palette = BrandPalette::official($company);

    expect(cobroCircRender($company)->html)->toContain('background:#f5f4f3;color:'.$palette->text.';border-bottom:2px solid '.$palette->accent.';')
        ->not->toMatch('/<t[hd][^>]*color:#ffffff;/')
        ->not->toContain('background:#fde7e4;')
        // Rows take the client's background (light or dark mode).
        ->not->toContain('background:#ffffff');
})->with([CompanyCode::SGX, CompanyCode::SDC]);

it('sets the mail in Helvetica, with the company text color and its deep color for the title', function (CompanyCode $company) {
    $html = cobroCircRender($company)->html;
    $palette = BrandPalette::official($company);

    expect($html)->toContain("font-family:Helvetica,Arial,'Helvetica Neue',sans-serif;")
        ->toMatch('/<body style="[^"]*color:'.$palette->text.';/')
        ->toMatch('/<caption style="[^"]*color:'.$palette->ink.';/')
        ->not->toContain('Arial,Helvetica,sans-serif')
        // The only images are the signature's, inline (cid:).
        ->not->toMatch('/<img\b(?![^>]*\bsrc="cid:)/i');
})->with([CompanyCode::SGX, CompanyCode::SDC]);

it('adds the Segurex notice about payments after the cutoff, in bold red and sentence case', function () {
    $html = cobroCircRender(CompanyCode::SGX)->html;

    expect($html)->toMatch('/<p data-aviso="cierre" style="[^"]*color:#b42318;font-weight:bold;">/')
        ->and(VisibleText::of($html))->toContain('"Aclaramos que este estado de cartera corresponde al cierre del 31 de octubre. Si realizó el pago durante el mes de noviembre, tenga en cuenta que dicho pago no se ve reflejado en esta circularización, ya que la información corresponde exclusivamente al cierre de octubre. Agradecemos su atención."');
});

it('places the Segurex notice between the table and the closing text', function () {
    $html = cobroCircRender(CompanyCode::SGX)->html;

    expect(strpos($html, '</table>'))->toBeLessThan(strpos($html, 'data-aviso="cierre"'))
        ->and(strpos($html, 'data-aviso="cierre"'))->toBeLessThan(strpos($html, 'Agradecemos validar el saldo'))
        ->and(strpos($html, 'Agradecemos validar el saldo'))->toBeLessThan(strpos($html, 'data-firma="SGX"'));
});

it('names December and January around a year-end cutoff', function () {
    $text = VisibleText::of(cobroCircRender(CompanyCode::SGX, cobroCircNotice(CompanyCode::SGX, cutoff: '2026-12-31'))->html);

    expect($text)->toContain('al cierre del 31 de diciembre. Si realizó el pago durante el mes de enero,')
        ->toContain('al cierre de diciembre.');
});

it('leaves the Segurex notice out without a cutoff date', function () {
    expect(cobroCircRender(CompanyCode::SGX, cobroCircNotice(CompanyCode::SGX, cutoff: null))->html)->not->toContain('data-aviso="cierre"');
});

it('signs the Segurex mail with the company data and its legal notice', function () {
    $html = cobroCircRender(CompanyCode::SGX)->html;
    $text = VisibleText::of($html);
    // The non-AA accent is never used as text: the company name and the web link take the deep color.
    $palette = BrandPalette::official(CompanyCode::SGX);

    expect($text)->toContain('SEGUREX LATAM S.A.S. Calle 25D No. 95-45 Bogotá, D.C. - Colombia Móvil: +3153654788 PBX: +57 (60-1) 3713766 Ext. 141')
        ->toContain('cartera@segurex.com www.segurex.com Antes de imprimir, piense en su responsabilidad con el Medio Ambiente.')
        ->toContain('Aviso legal: Este mensaje es solamente para la persona a la que va dirigido.')
        ->toContain('por favor hágalo saber inmediatamente al correo electrónico: ventas@segurex.com.')
        ->and($html)->toContain('<a href="mailto:cartera@segurex.com"')
        ->toContain('<strong style="color:'.$palette->ink.';">SEGUREX LATAM S.A.S.</strong>')
        ->toContain('<a href="https://www.segurex.com" style="color:'.$palette->ink.';font-weight:bold;">www.segurex.com</a>')
        ->toContain('<a href="mailto:ventas@segurex.com"')
        ->toContain('<strong>Aviso legal:</strong>')
        ->not->toContain('color:'.$palette->accent);
});

it('sends the Derivados mail without the notice or the legal notice', function () {
    $html = cobroCircRender(CompanyCode::SDC)->html;

    expect($html)->not->toContain('data-aviso="cierre"')
        ->not->toContain('data-firma="SGX"')
        ->not->toContain('Aclaramos')
        ->not->toContain('Aviso legal');
});

it('uses the brand frame, without a draft mark', function (CompanyCode $company) {
    $mail = cobroCircRender($company);

    expect($mail->subject)->not->toContain('[Borrador]')
        ->and($mail->html)->not->toContain('data-banner="borrador"')
        ->not->toContain('data-banner="prueba"')
        ->toContain('data-marco="empresa"')
        ->toContain('data-membrete="'.$company->value.'"');
})->with([CompanyCode::SGX, CompanyCode::SDC]);

it('marks a test send in the subject and the body', function () {
    $mail = cobroCircRender(CompanyCode::SGX, test: true);

    expect($mail->subject)->toBe('[Prueba] SGX-Circularización Cartera cierre al 31 de octubre')
        ->and($mail->html)->toContain('data-banner="prueba"')
        ->and($mail->cc)->toBe([]);
});

it('escapes every client value', function (CompanyCode $company) {
    $mail = cobroCircRender($company, cobroCircNotice($company, '<script>alert(1)</script> & Cía'));

    expect($mail->html)->not->toContain('<script>')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt; &amp; Cía');
})->with([CompanyCode::SGX, CompanyCode::SDC]);
