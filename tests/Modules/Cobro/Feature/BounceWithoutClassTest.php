<?php

use App\Modules\Cobro\Infrastructure\Mail\BounceLinked;
use App\Modules\Cobro\Infrastructure\Persistence\InboundMessage;
use App\Modules\Cobro\Infrastructure\Persistence\SentMessage;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;
use Tests\Modules\Cobro\Support\GraphFake;

/*
 * Graph's inbox delta query returns no message class in production (it
 * refuses the $expand with HTTP 400, and an old round never asked for it),
 * so every delivery report used to stay a reply. A message from a delivery
 * system sender (postmaster, mailer-daemon, MicrosoftExchange…) that comes
 * without its class is asked for once, with its headers, in one GET; the
 * audit S-24 rule then decides as before. Shapes as seen in production,
 * with invented addresses.
 */

const COBRO_NOCLASS_DELTA = 'users/segurex.info@segurex.com/mailFolders/inbox/messages/delta';

const COBRO_NOCLASS_MESSAGES = 'users/segurex.info@segurex.com/messages/*';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 17:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->andinas = Make::clientDetail(Make::client(name: 'Distribuciones Andinas SAS'));
    $this->fakes->cartera->addClient($this->andinas);

    $this->sent = SentMessage::query()->create([
        'company' => CompanyCode::SGX,
        'mailbox' => 'segurex.info@segurex.com',
        'client_id' => $this->andinas->summary->id,
        'category' => 'cobro_semanal',
        'subject' => 'Facturas vencidas de Distribuciones Andinas SAS',
        'recipients' => ['pagos@andinas-inexistente.example'],
        'internet_message_id' => '<SA1PR11MB8471ANDINAS0002@SA1PR11MB8471.namprd11.prod.outlook.com>',
        'conversation_id' => 'AAQkAGconversacion-original-andinas=',
        'sent_at' => CarbonImmutable::parse('2026-10-21 17:00:05', 'America/Bogota'),
    ]);
});

/**
 * The recorded Exchange report of inbox-delta-page-1.json as the delta
 * returns it in production: without its message class, with $changes.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function cobroNoClassReport(array $changes = []): array
{
    $report = (array) ((array) GraphFake::fixture('inbox-delta-page-1.json')['value'])[1];
    unset($report['singleValueExtendedProperties']);

    return array_replace($report, $changes);
}

/**
 * Graph answering a delta page with $message and, for the message itself,
 * $message's class and headers ($details, $status).
 *
 * @param  array<string, mixed>  $message
 * @param  array<string, mixed>|null  $details
 */
function cobroNoClassGraph(array $message, ?array $details, int $status = 200): GraphFake
{
    $graph = GraphFake::install()
        ->on('GET', COBRO_NOCLASS_DELTA, ['value' => [$message], '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/'.COBRO_NOCLASS_DELTA.'?$deltatoken=siguiente'])
        ->on('GET', COBRO_NOCLASS_MESSAGES, $details, $status);
    config(['cobro.mailboxes.SDC' => '']);

    return $graph;
}

it('asks Graph once for the class and headers of our Exchange\'s report and links it as a bounce', function () {
    Event::fake([BounceLinked::class]);
    $graph = cobroNoClassGraph(cobroNoClassReport(), GraphFake::fixture('message-class-headers-ndr.json'));

    $this->artisan('cobro:sincronizar-buzones')->assertSuccessful();

    $requests = $graph->requestsTo('GET', COBRO_NOCLASS_MESSAGES);
    parse_str((string) parse_url($requests[0]->url(), PHP_URL_QUERY), $query);
    $bounce = InboundMessage::query()->sole();

    expect($requests)->toHaveCount(1)
        ->and($query)->toBe(['$select' => 'internetMessageHeaders', '$expand' => "singleValueExtendedProperties(\$filter=id eq 'String 0x001A')"])
        ->and($bounce->is_bounce)->toBeTrue()
        ->and($bounce->sent_message_id)->toBe($this->sent->id)
        ->and($bounce->bounced_recipient)->toBe('pagos@andinas-inexistente.example')
        ->and($bounce->bounce_reason)->toContain('550 5.1.10');

    Event::assertDispatchedTimes(BounceLinked::class, 1);
});

it('links another server\'s report (postmaster@outlook.com) by the Message-ID of its original headers', function () {
    Event::fake([BounceLinked::class]);
    cobroNoClassGraph(
        cobroNoClassReport(['from' => ['emailAddress' => ['name' => 'Microsoft Outlook', 'address' => 'postmaster@outlook.com']]]),
        GraphFake::fixture('message-class-headers-outlook-ndr.json'),
    );

    $this->artisan('cobro:sincronizar-buzones')->assertSuccessful();

    $bounce = InboundMessage::query()->sole();

    expect($bounce->is_bounce)->toBeTrue()
        ->and($bounce->sent_message_id)->toBe($this->sent->id);

    Event::assertDispatchedTimes(BounceLinked::class, 1);
});

it('keeps a report with our Exchange sender a reply when Exchange did not authenticate it as internal', function () {
    Event::fake([BounceLinked::class]);
    $forged = GraphFake::fixture('message-class-headers-outlook-ndr.json');
    cobroNoClassGraph(cobroNoClassReport(['conversationId' => 'AAQkAGconversacion-original-andinas=']), $forged);

    $this->artisan('cobro:sincronizar-buzones')->assertSuccessful();

    expect(InboundMessage::query()->sole()->is_bounce)->toBeFalse();

    Event::assertNotDispatched(BounceLinked::class);
});

it('asks nothing more for a person\'s mail without a class, and keeps it a reply without warning', function () {
    Log::spy();
    $reply = cobroNoClassReport([
        'from' => ['emailAddress' => ['name' => 'Tesorería Andinas', 'address' => 'pagos@andinas-inexistente.example']],
        'subject' => 'RE: Facturas vencidas de Distribuciones Andinas SAS',
        'conversationId' => 'AAQkAGconversacion-original-andinas=',
    ]);
    $graph = cobroNoClassGraph($reply, null);

    $this->artisan('cobro:sincronizar-buzones')->assertSuccessful();

    expect(InboundMessage::query()->sole()->is_bounce)->toBeFalse()
        ->and($graph->requestsTo('GET', COBRO_NOCLASS_MESSAGES))->toBe([]);

    Log::shouldNotHaveReceived('warning');
});

it('keeps a report a reply and warns when its class and headers cannot be read', function () {
    Event::fake([BounceLinked::class]);
    Log::spy();
    $report = cobroNoClassReport(['conversationId' => 'AAQkAGconversacion-original-andinas=']);
    cobroNoClassGraph($report, GraphFake::fixture('error-item-not-found.json'), 404);

    $this->artisan('cobro:sincronizar-buzones')->assertSuccessful();

    expect(InboundMessage::query()->sole()->is_bounce)->toBeFalse();

    Event::assertNotDispatched(BounceLinked::class);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'class')
        && $context === ['mailbox' => 'segurex.info@segurex.com', 'graph_id' => $report['id'], 'status' => 404])->once();
});
