<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Graph\GraphRequestFailed;
use App\Modules\Cobro\Infrastructure\Persistence\MailboxCursor;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroUsers;
use Tests\Modules\Cobro\Support\GraphFake;
use Tests\Modules\Cobro\Support\VisibleText;

/*
 * «Informes de envío» (/cobro/lotes) says when each company inbox was last
 * read and why the last read failed (cobro_mailbox_cursors), so a sync that
 * stopped or fails is seen without opening the log.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst);
    config([
        'cobro.mailboxes.SGX' => 'Cartera@Segurex-Prueba.example',
        'cobro.mailboxes.SDC' => 'cartera@derivados-prueba.example',
    ]);
});

/**
 * The visible text of the inbox health block of /cobro/lotes.
 */
function cobroMailboxHealth(string $html): string
{
    $start = strpos($html, 'data-mailbox-health');

    expect($start)->not->toBeFalse();

    return VisibleText::of(substr($html, (int) $start, (int) strpos($html, '</section>', (int) $start) - (int) $start));
}

it('says when the inbox was last read', function () {
    MailboxCursor::query()->create(['mailbox' => 'cartera@segurex-prueba.example', 'last_synced_at' => CarbonImmutable::parse('2026-12-09 09:55:00', 'America/Bogota')]);

    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('Buzón de Segurex Latam (cartera@segurex-prueba.example): leído el 09/12/2026 09:55.')
        ->not->toContain('derivados-prueba');
});

it('warns when the last read failed, with the error', function () {
    MailboxCursor::query()->create([
        'mailbox' => 'cartera@segurex-prueba.example',
        'last_synced_at' => CarbonImmutable::parse('2026-12-09 08:00:00', 'America/Bogota'),
        'last_error' => 'Graph GET inbox delta failed with HTTP 401 (InvalidAuthenticationToken).',
    ]);

    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('No se pudo leer el buzón de Segurex Latam (cartera@segurex-prueba.example).')
        ->toContain('Última lectura correcta: 09/12/2026 08:00.')
        ->toContain('Graph GET inbox delta failed with HTTP 401 (InvalidAuthenticationToken).')
        ->and($html)->toContain('data-tone="warning"');
});

it('warns when the inbox has not been read for over an hour', function () {
    MailboxCursor::query()->create(['mailbox' => 'cartera@segurex-prueba.example', 'last_synced_at' => CarbonImmutable::parse('2026-12-09 08:30:00', 'America/Bogota')]);

    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('El buzón de Segurex Latam (cartera@segurex-prueba.example) no se lee desde el 09/12/2026 08:30.')
        ->and($html)->toContain('data-tone="warning"');
});

it('says when an inbox was never read', function () {
    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('El buzón de Segurex Latam (cartera@segurex-prueba.example) todavía no se ha leído.');
});

it('shows every inbox in the group view, and none that is not configured', function () {
    $this->fakes->currentCompany->switchTo(null);
    config(['cobro.mailboxes.SDC' => '']);

    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('Segurex Latam')->not->toContain('Derivados');

    config(['cobro.mailboxes.SDC' => 'cartera@derivados-prueba.example']);
    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('cartera@segurex-prueba.example')->toContain('cartera@derivados-prueba.example');
});

it('shows nothing when no inbox is configured', function () {
    config(['cobro.mailboxes.SGX' => '', 'cobro.mailboxes.SDC' => '']);

    $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->assertDontSee('data-mailbox-health', false);
});

it('keeps the text of a Graph error out of the stored error and the page', function () {
    GraphFake::install()->on('GET', 'users/segurex.info@segurex.com/mailFolders/inbox/messages/delta', GraphFake::fixture('error-access-denied.json'), 403);
    config(['cobro.mailboxes.SDC' => '']);

    $this->artisan('cobro:sincronizar-buzones');

    $error = (string) MailboxCursor::query()->where('mailbox', 'segurex.info@segurex.com')->value('last_error');
    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect($error)->toContain('HTTP 403 (ErrorAccessDenied)')
        ->not->toContain('Access is denied')
        ->and(cobroMailboxHealth($html))->toContain('HTTP 403 (ErrorAccessDenied)')
        ->and($html)->not->toContain('Access is denied')
        ->not->toContain('5d3e8f8a-3c4b-4b8e-9f7e-2a1c0d9b7e61');
});

it('says in Spanish that Graph is not configured, without the variable names', function () {
    MailboxCursor::query()->create([
        'mailbox' => 'cartera@segurex-prueba.example',
        'last_error' => GraphRequestFailed::notConfigured(CompanyCode::SGX)->getMessage(),
    ]);

    $html = (string) $this->actingAs($this->analyst)->get('/cobro/lotes')->assertOk()->getContent();

    expect(cobroMailboxHealth($html))->toContain('No se pudo leer el buzón de Segurex Latam (cartera@segurex-prueba.example).')
        ->toContain('La conexión con Microsoft 365 no está configurada para esta empresa. Pide que revisen la configuración del servidor.')
        ->and($html)->not->toContain('GRAPH_')
        ->not->toContain('is not configured');
});
