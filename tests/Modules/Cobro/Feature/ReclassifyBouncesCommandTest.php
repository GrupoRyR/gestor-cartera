<?php

use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Domain\Runs\RunStatus;
use App\Modules\Cobro\Infrastructure\Mail\BounceLinked;
use App\Modules\Cobro\Infrastructure\Persistence\InboundMessage;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Cobro\Infrastructure\Persistence\SentMessage;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Tests\Fakes\AuditEntry;
use Tests\Fakes\ContractFakes;

/*
 * cobro:reclasificar-rebotes: the delivery reports stored as replies
 * before the sync read their message class. Graph no longer finds those
 * messages (HTTP 404), so it decides only with what was stored, strictly:
 * a report sender (ours at our domain, or another server's), a
 * non-delivery subject, a permanent failure code and one of the send's
 * recipients named in the text. Shapes as seen in production, with
 * invented addresses.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    config(['cobro.mailboxes.SGX' => 'segurex.info@segurex.com']);

    $this->sent = SentMessage::query()->create([
        'company' => CompanyCode::SGX,
        'mailbox' => 'segurex.info@segurex.com',
        'client_id' => 41,
        'category' => 'circularizacion',
        'subject' => 'Circularización de Cartera – Corte al 31 de octubre de 2026',
        'recipients' => ['pagos@andinas-inexistente.example'],
        'internet_message_id' => '<SA1PR11MB8471CIRC0041@SA1PR11MB8471.namprd11.prod.outlook.com>',
        'conversation_id' => 'AAQkAGconversacion-circ-41=',
        'sent_at' => CarbonImmutable::parse('2026-11-09 09:00:05', 'America/Bogota'),
    ]);
});

/**
 * An inbound message stored as a reply to the send, with $changes.
 *
 * @param  array<string, mixed>  $changes
 */
function cobroStoredReport(array $changes = []): InboundMessage
{
    static $graphId = 0;

    return InboundMessage::query()->create(array_replace([
        'company' => CompanyCode::SGX,
        'mailbox' => 'segurex.info@segurex.com',
        'graph_id' => 'AAMkAGalmacenado-'.(++$graphId),
        'internet_message_id' => "<reporte-{$graphId}@SA1PR11MB8471.namprd11.prod.outlook.com>",
        'conversation_id' => 'AAQkAGconversacion-circ-41=',
        'from_address' => 'microsoftexchange329e71ec88ae4615bbc36ab6ce41109e@segurex.com',
        'from_name' => 'Microsoft Outlook',
        'subject' => 'No se puede entregar: Circularización de Cartera – Corte al 31 de octubre de 2026',
        'preview' => 'Tu mensaje para pagos@andinas-inexistente.example no se pudo entregar.',
        'body' => "Tu mensaje para pagos@andinas-inexistente.example no se pudo entregar.\r\npagos no se encontró en andinas-inexistente.example.\r\n\r\nRemote server returned '550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient pagos@andinas-inexistente.example not found by SMTP address lookup'",
        'received_at' => CarbonImmutable::parse('2026-11-09 09:00:12', 'America/Bogota'),
        'is_bounce' => false,
        'sent_message_id' => test()->sent->id,
        'client_id' => 41,
        'client_name' => 'Distribuciones Andinas SAS',
    ], $changes));
}

it('marks our Exchange\'s stored report as a bounce, and its run item as rebotado', function () {
    $run = Run::query()->create([
        'company' => CompanyCode::SGX, 'kind' => RunKind::Circularization, 'status' => RunStatus::Completed,
        'scheduled_for' => CarbonImmutable::parse('2026-11-09 09:00', 'America/Bogota'), 'started_at' => CarbonImmutable::parse('2026-11-09 09:00', 'America/Bogota'),
    ]);
    $item = RunItem::query()->create([
        'run_id' => $run->id, 'client_id' => 41, 'client_code' => 'CN0841', 'client_name' => 'Distribuciones Andinas SAS',
        'recipients' => ['pagos@andinas-inexistente.example'], 'amount' => '1000.00', 'invoice_count' => 1,
        'status' => ItemStatus::Sent, 'sent_message_id' => $this->sent->id, 'internet_message_id' => $this->sent->internet_message_id,
    ]);
    $report = cobroStoredReport();

    $this->artisan('cobro:reclasificar-rebotes', ['--desde' => '2026-11-01'])
        ->expectsOutputToContain('Rebotes nuevos: 1 de 1 mensajes revisados.')
        ->assertSuccessful();

    $report->refresh();

    expect($report->is_bounce)->toBeTrue()
        ->and($report->bounced_recipient)->toBe('pagos@andinas-inexistente.example')
        ->and($report->bounce_reason)->toContain('550 5.1.10')
        ->and($item->refresh()->status)->toBe(ItemStatus::Bounced);

    $this->fakes->audit->assertRecorded('cobro.bounces.reclassified', fn (AuditEntry $entry): bool => $entry->context === ['desde' => '2026-11-01', 'ids' => [$report->id]]);
});

it('marks another server\'s stored report as a bounce', function () {
    Event::fake([BounceLinked::class]);
    $report = cobroStoredReport([
        'from_address' => 'postmaster@outlook.com',
        'subject' => 'Undeliverable: Circularización de Cartera – Corte al 31 de octubre de 2026',
        'body' => "Your message to pagos@andinas-inexistente.example couldn't be delivered.\r\nRemote server returned '550 5.5.0 Requested action not taken: mailbox unavailable'",
    ]);

    $this->artisan('cobro:reclasificar-rebotes')->assertSuccessful();

    expect($report->refresh()->is_bounce)->toBeTrue();

    Event::assertDispatched(BounceLinked::class, fn (BounceLinked $event): bool => $event->bounce->id === $report->id);
});

it('leaves real replies and doubtful reports as replies', function (array $changes) {
    Event::fake([BounceLinked::class]);
    $reply = cobroStoredReport($changes);

    $this->artisan('cobro:reclasificar-rebotes')
        ->expectsOutputToContain('Rebotes nuevos: 0 de 1 mensajes revisados.')
        ->assertSuccessful();

    expect($reply->refresh()->is_bounce)->toBeFalse();

    Event::assertNotDispatched(BounceLinked::class);
    $this->fakes->audit->assertNothingRecorded();
})->with([
    'a client reply' => [['from_address' => 'pagos@andinas-inexistente.example', 'subject' => 'RE: Circularización de Cartera – Corte al 31 de octubre de 2026']],
    'our Exchange sender at another domain' => [['from_address' => 'microsoftexchange329e71ec88ae4615bbc36ab6ce41109e@otro-dominio.example']],
    'a report subject from a person' => [['from_address' => 'contabilidad@andinas-inexistente.example']],
    'a delay, not a failure' => [['body' => "Delivery to pagos@andinas-inexistente.example has been delayed.\r\n451 4.4.7 Message delayed"]],
    'a report that names no recipient of the send' => [['body' => "Your message to otra@persona.example couldn't be delivered.\r\n550 5.1.1 User unknown"]],
    'a reply subject' => [['subject' => 'RE: No se puede entregar: Circularización de Cartera']],
]);

it('changes nothing on a dry run, and is idempotent', function () {
    Event::fake([BounceLinked::class]);
    $report = cobroStoredReport();

    $this->artisan('cobro:reclasificar-rebotes', ['--dry-run' => true])
        ->expectsOutputToContain('Prueba: se marcarían 1 de 1 mensajes revisados; no se cambió nada.')
        ->assertSuccessful();

    expect($report->refresh()->is_bounce)->toBeFalse();
    Event::assertNotDispatched(BounceLinked::class);
    $this->fakes->audit->assertNothingRecorded();

    $this->artisan('cobro:reclasificar-rebotes')->assertSuccessful();
    $this->artisan('cobro:reclasificar-rebotes')
        ->expectsOutputToContain('Rebotes nuevos: 0 de 0 mensajes revisados.')
        ->assertSuccessful();

    Event::assertDispatchedTimes(BounceLinked::class, 1);
});

it('reviews only the messages received from --desde, and refuses a bad date', function () {
    cobroStoredReport(['received_at' => CarbonImmutable::parse('2026-10-31 23:00', 'America/Bogota')]);

    $this->artisan('cobro:reclasificar-rebotes', ['--desde' => '2026-11-01'])
        ->expectsOutputToContain('Rebotes nuevos: 0 de 0 mensajes revisados.')
        ->assertSuccessful();

    $this->artisan('cobro:reclasificar-rebotes', ['--desde' => '01/11/2026'])->assertFailed();
    $this->artisan('cobro:reclasificar-rebotes', ['--desde' => '2026-02-31'])->assertFailed();
});

it('audits the bounces it already saved when a listener fails', function () {
    $report = cobroStoredReport();
    cobroStoredReport();
    Event::listen(BounceLinked::class, function (): void {
        throw new RuntimeException('A listener failed.');
    });

    expect(fn () => $this->artisan('cobro:reclasificar-rebotes')->run())->toThrow(RuntimeException::class, 'A listener failed.');

    expect($report->refresh()->is_bounce)->toBeTrue();

    $this->fakes->audit->assertRecorded('cobro.bounces.reclassified', fn (AuditEntry $entry): bool => $entry->context === ['desde' => null, 'ids' => [$report->id]]);
});
