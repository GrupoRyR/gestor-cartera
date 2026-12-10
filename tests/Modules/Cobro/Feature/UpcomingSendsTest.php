<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Infrastructure\Persistence\SlotCancellation;
use App\Modules\Cobro\Infrastructure\Runs\SlotCancellations;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\FakeCurrentCompany;
use Tests\Modules\Cobro\Support\CobroUsers;
use Tests\Modules\Cobro\Support\VisibleText;

/*
 * «Próximos envíos» on /cobro/lotes: the weekly collection sends of the
 * next 14 days of the companies in view that have not started, and who
 * cancelled one, when and why. With cobro.runs.cancel each one can be
 * cancelled with a reason before it starts, and resumed.
 */

beforeEach(function () {
    $this->seed(CobroPermissionSeeder::class);
    $this->fakes = ContractFakes::install($this->app);
    // Wednesday 21 Oct 2026, 10:00: Segurex sends Fri 23, Tue 27, Fri 30
    // Oct and Tue 3 Nov; Derivados Thu 22, Tue 27, Thu 29 Oct and Tue 3 Nov.
    $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'America/Bogota'));
    $this->analyst = CobroUsers::create(Role::PortfolioAnalyst, 'Laura Analista');
});

function cobroLotesText(): string
{
    return VisibleText::of((string) test()->actingAs(test()->analyst)->get('/cobro/lotes')->assertOk()->getContent());
}

it('lists the next weekly sends of the company in view', function () {
    expect(cobroLotesText())->toContain('Próximos envíos')
        ->toContain('Cancelar envío de Segurex Latam del 23/10/2026 17:00')
        ->toContain('27/10/2026 17:00')
        ->toContain('30/10/2026 17:00')
        ->toContain('03/11/2026 17:00')
        // Derivados is out of view, and Fri 6 Nov is past the 14 days.
        ->not->toContain('22/10/2026 17:00')
        ->not->toContain('06/11/2026');
});

it('lists both companies in the group view', function () {
    $this->app->instance(CurrentCompany::class, FakeCurrentCompany::group());

    expect(cobroLotesText())->toContain('22/10/2026 17:00')
        ->toContain('23/10/2026 17:00');
});

it('shows who cancelled a send, when and why', function () {
    $manager = CobroUsers::create(Role::PortfolioManager, 'Pedro Cartera');
    app(SlotCancellations::class)->cancel(CompanyCode::SGX, CarbonImmutable::parse('2026-10-23 17:00', 'America/Bogota'), 'Cierre de inventario', $manager->id);

    expect(cobroLotesText())->toContain('Cancelado')
        ->toContain('Pedro Cartera lo canceló el 21/10/2026 10:00: Cierre de inventario');
});

it('drops a send once it started', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:30:00', 'America/Bogota'));
    // A run by hand before the hour belongs to today's 17:00 slot.
    $this->artisan('cobro:cobro-semanal --empresa=SGX')->assertSuccessful();

    expect(cobroLotesText())->not->toContain('23/10/2026 17:00')
        ->toContain('27/10/2026 17:00');
});

it('leaves the list out of the circularization filter', function () {
    $this->actingAs($this->analyst)->get('/cobro/lotes?tipo=circularizacion')
        ->assertOk()
        ->assertDontSeeText('Próximos envíos');
});

it('cancels a send with a reason, and shows who, when and why', function (Role $role) {
    $user = CobroUsers::create($role, 'Pedro Cartera');

    $this->actingAs($user)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Cierre de inventario'])
        ->assertRedirect()
        ->assertSessionHas('status', 'Cancelaste el cobro semanal de Segurex Latam del 23/10/2026 17:00.');

    expect(SlotCancellation::query()->sole()->cancelled_by)->toBe($user->id);
    $this->fakes->audit->assertRecorded('cobro.weekly.slot_cancelled');

    expect(VisibleText::of((string) $this->actingAs($user)->get('/cobro/lotes')->getContent()))
        ->toContain('Cancelado')
        ->toContain('Pedro Cartera lo canceló el 21/10/2026 10:00: Cierre de inventario')
        ->toContain('Reanudar');
})->with([
    'administrador' => [Role::Admin],
    'gerente de cartera' => [Role::PortfolioManager],
    'analista de cartera' => [Role::PortfolioAnalyst],
]);

it('resumes a cancelled send', function () {
    app(SlotCancellations::class)->cancel(CompanyCode::SGX, CarbonImmutable::parse('2026-10-23 17:00', 'America/Bogota'), 'Cierre de inventario', $this->analyst->id);

    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/reanudar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00'])
        ->assertRedirect()
        ->assertSessionHas('status', 'Reanudaste el cobro semanal de Segurex Latam del 23/10/2026 17:00.');

    expect(SlotCancellation::query()->exists())->toBeFalse();
    $this->fakes->audit->assertRecorded('cobro.weekly.slot_resumed');
});

it('forbids cancelling and resuming to roles without cobro.runs.cancel', function (?Role $role) {
    $user = CobroUsers::create($role);

    $this->actingAs($user)->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'X'])->assertForbidden();
    $this->actingAs($user)->post('/cobro/lotes/proximos/reanudar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00'])->assertForbidden();

    expect(SlotCancellation::query()->exists())->toBeFalse();
})->with(CobroUsers::notViewers());

it('asks for the reason', function () {
    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => ' '])
        ->assertSessionHasErrors('motivo');

    expect(SlotCancellation::query()->exists())->toBeFalse();
});

it('only cancels a send of the next 14 days of a company in view', function (string $company, string $date) {
    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => $company, 'fecha' => $date, 'motivo' => 'Cierre de inventario'])
        ->assertSessionHasErrors('fecha');

    expect(SlotCancellation::query()->exists())->toBeFalse();
})->with([
    'not a send day' => ['SGX', '2026-10-22 17:00'],
    'another time' => ['SGX', '2026-10-23 09:00'],
    'beyond 14 days' => ['SGX', '2026-11-06 17:00'],
    'already passed' => ['SGX', '2026-10-20 17:00'],
    'a company out of view' => ['SDC', '2026-10-22 17:00'],
    'not a date' => ['SGX', 'mañana'],
]);

it('drops a send that already started, and refuses to cancel it from an old page', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 17:00:00', 'America/Bogota'));
    $this->artisan('cobro:cobro-semanal --empresa=SGX')->assertSuccessful();
    // A run by hand before the hour (the slot is still today at 17:00).
    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:59:00', 'America/Bogota'));

    expect(VisibleText::of((string) $this->actingAs($this->analyst)->get('/cobro/lotes')->getContent()))
        ->not->toContain('Cancelar envío de Segurex Latam del 23/10/2026 17:00');

    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Tarde'])
        ->assertSessionHasErrors(['fecha' => 'Ese envío no está entre los próximos 14 días de tus empresas.']);

    expect(SlotCancellation::query()->exists())->toBeFalse();

    // The page says so, since "fecha" is a hidden field.
    $this->actingAs($this->analyst)->from('/cobro/lotes')->followingRedirects()
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Tarde'])
        ->assertOk()
        ->assertSeeText('Ese envío no está entre los próximos 14 días de tus empresas.');
});

it('stops offering cancel and resume 2 minutes before the send', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:57:59', 'America/Bogota'));
    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Cierre de inventario'])
        ->assertSessionHas('status');

    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:58:30', 'America/Bogota'));

    expect(cobroLotesText())->toContain('Ya no se puede reanudar: faltan menos de 2 minutos.')
        ->not->toContain('Reanudar de Segurex Latam del 23/10/2026 17:00');

    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/reanudar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00'])
        ->assertSessionHas('error', 'Ya no se puede cancelar ni reanudar: faltan menos de 2 minutos para el envío.');

    expect(SlotCancellation::query()->exists())->toBeTrue();
});

it('says a send can no longer be cancelled in its last 2 minutes', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 16:58:30', 'America/Bogota'));

    expect(cobroLotesText())->toContain('Ya no se puede cancelar: faltan menos de 2 minutos.')
        ->not->toContain('Cancelar envío de Segurex Latam del 23/10/2026 17:00');

    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Tarde'])
        ->assertSessionHas('error', 'Ya no se puede cancelar ni reanudar: faltan menos de 2 minutos para el envío.');

    expect(SlotCancellation::query()->exists())->toBeFalse();
});

it('says the change was not saved when the audit log fails, and changes nothing', function () {
    app(SlotCancellations::class)->cancel(CompanyCode::SGX, CarbonImmutable::parse('2026-10-23 17:00', 'America/Bogota'), 'Cierre de inventario', null);
    $this->app->instance(AuditLogger::class, new class implements AuditLogger
    {
        public function record(string $action, ?string $subjectType = null, int|string|null $subjectId = null, array $changes = [], array $context = []): void
        {
            throw new RuntimeException('The audit log is down.');
        }
    });
    $error = 'No se pudo guardar el cambio. Inténtalo de nuevo; el envío sigue como estaba.';

    $this->actingAs($this->analyst)->from('/cobro/lotes')->followingRedirects()
        ->post('/cobro/lotes/proximos/reanudar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00'])
        ->assertOk()
        ->assertSeeText($error);
    $this->actingAs($this->analyst)->from('/cobro/lotes')->followingRedirects()
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-27 17:00', 'motivo' => 'Cierre de inventario'])
        ->assertOk()
        ->assertSeeText($error);

    expect(SlotCancellation::query()->get()->map(fn (SlotCancellation $row): string => $row->scheduled_for->setTimezone('America/Bogota')->format('Y-m-d H:i'))->all())
        ->toBe(['2026-10-23 17:00']);
});

it('says why a send can no longer be cancelled when someone else cancelled it first', function () {
    app(SlotCancellations::class)->cancel(CompanyCode::SGX, CarbonImmutable::parse('2026-10-23 17:00', 'America/Bogota'), 'Cierre de inventario', null);

    $this->actingAs($this->analyst)
        ->post('/cobro/lotes/proximos/cancelar', ['empresa' => 'SGX', 'fecha' => '2026-10-23 17:00', 'motivo' => 'Otra vez'])
        ->assertRedirect()
        ->assertSessionHas('error', 'Ese envío ya está cancelado.');
});
