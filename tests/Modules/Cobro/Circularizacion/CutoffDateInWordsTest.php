<?php

use App\Modules\Cobro\Domain\Runs\NoticeData;
use App\Modules\Cobro\Domain\Templates\Placeholders;
use App\Modules\Cobro\Infrastructure\Mail\NoticeRenderer;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Tests\Fakes\Make;

/*
 * {fecha_cierre}: the cutoff date of the cartera in Spanish words, as the
 * circularization subject and text write it.
 */

function cobroCutoffWordsValues(?string $cutoff): array
{
    return NoticeRenderer::values(
        Make::company(code: CompanyCode::SGX),
        new NoticeData('Cliente', '900', [], $cutoff === null ? null : CarbonImmutable::parse($cutoff, 'America/Bogota')),
    );
}

it('writes the cutoff date in words, with the month in lowercase', function (string $cutoff, string $words) {
    expect(cobroCutoffWordsValues($cutoff)['fecha_cierre'])->toBe($words);
})->with([
    'end of May' => ['2026-05-31', '31 de mayo de 2026'],
    'first day of the year' => ['2027-01-01', '1 de enero de 2027'],
    'end of the year' => ['2026-12-31', '31 de diciembre de 2026'],
]);

it('writes the cutoff date in words with «del» before the year, as Derivados titles it', function () {
    expect(cobroCutoffWordsValues('2026-05-31')['fecha_cierre_del'])->toBe('31 de mayo del 2026')
        ->and(cobroCutoffWordsValues(null)['fecha_cierre_del'])->toBe('—')
        ->and(Placeholders::unknown('Corte al {fecha_cierre_del}'))->toBe([]);
});

it('writes the day and month of the cutoff, without the year, as Segurex titles it', function (?string $cutoff, string $words) {
    expect(cobroCutoffWordsValues($cutoff)['dia_mes_cierre'])->toBe($words);
})->with([
    'November close' => ['2026-11-30', '30 de noviembre'],
    'December close' => ['2026-12-31', '31 de diciembre'],
    'February close, its real last day' => ['2027-02-28', '28 de febrero'],
    'no cutoff' => [null, '—'],
]);

it('accepts {dia_mes_cierre} in a template and describes it', function () {
    expect(Placeholders::unknown('cierre al {dia_mes_cierre}'))->toBe([])
        ->and(Placeholders::ALLOWED['dia_mes_cierre'])->toBe('Día y mes del corte de la cartera, sin el año, p. ej. 30 de noviembre');
});

it('keeps {fecha_corte} as a DD/MM/AAAA date', function () {
    expect(cobroCutoffWordsValues('2026-05-31')['fecha_corte'])->toBe('31/05/2026');
});

it('writes a dash without a cutoff date', function () {
    expect(cobroCutoffWordsValues(null)['fecha_cierre'])->toBe('—');
});

it('accepts {fecha_cierre} in a template and describes it', function () {
    expect(Placeholders::unknown('Corte al {fecha_cierre}'))->toBe([])
        ->and(Placeholders::ALLOWED['fecha_cierre'])->toBe('Fecha de corte de la cartera en letras, p. ej. 31 de mayo de 2026');
});
