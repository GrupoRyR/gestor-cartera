<?php

use App\Modules\Cobro\Database\Seeders\CobroPermissionSeeder;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\Run;
use App\Modules\Cobro\Infrastructure\Persistence\SlotCancellation;
use App\Modules\Cobro\Infrastructure\Runs\CannotChangeSlot;
use App\Modules\Cobro\Infrastructure\Runs\SlotCancellations;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role as SpatieRole;
use Tests\Fakes\AuditEntry;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Cobro\Support\CobroPortfolio;
use Tests\Modules\Cobro\Support\CobroUsers;

/*
 * A day's weekly collection of one company can be cancelled before it
 * starts (SlotCancellations), with a reason, and resumed until then. The
 * command skips a cancelled slot, scheduled or by hand.
 */

beforeEach(function () {
    $this->fakes = ContractFakes::install($this->app);
    $this->portfolio = CobroPortfolio::seed($this->fakes);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00:00', 'America/Bogota'));
    $this->slot = CarbonImmutable::parse('2026-10-20 17:00:00', 'America/Bogota');
    $this->cancellations = app(SlotCancellations::class);
});

/**
 * Whether any mail of $company went out.
 */
function cobroMailedTo(CompanyCode $company): bool
{
    return collect(test()->fakes->mail->sent())->contains(fn ($mail): bool => $mail->company === $company);
}

it('sends nothing for a cancelled slot when the scheduler runs it', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);
    $this->travelTo($this->slot);

    $this->artisan('cobro:cobro-semanal --empresa=SGX')
        ->expectsOutputToContain('Segurex Latam: el envío de Cobro semanal del 20/10/2026 17:00 está cancelado (Festivo interno); no se envía.')
        ->assertSuccessful();

    expect(Run::query()->exists())->toBeFalse()
        ->and(cobroMailedTo(CompanyCode::SGX))->toBeFalse();
});

it('sends nothing for a cancelled slot run by hand, and still sends the other company', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);
    $this->travelTo($this->slot->addHours(2));

    $this->artisan('cobro:cobro-semanal')->assertSuccessful();

    expect(Run::query()->pluck('company')->all())->toBe([CompanyCode::SDC])
        ->and(cobroMailedTo(CompanyCode::SGX))->toBeFalse()
        ->and(cobroMailedTo(CompanyCode::SDC))->toBeTrue();
});

it('sends again once the slot is resumed before it starts', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);
    $this->cancellations->resume(CompanyCode::SGX, $this->slot);
    $this->travelTo($this->slot);

    $this->artisan('cobro:cobro-semanal --empresa=SGX')->assertSuccessful();

    expect(Run::query()->where('company', CompanyCode::SGX)->exists())->toBeTrue()
        ->and(SlotCancellation::query()->exists())->toBeFalse();
});

it('keeps the cancellation per company and slot, to the minute', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot->addSeconds(30), 'Festivo interno', userId: null);

    expect($this->cancellations->find(RunKind::Weekly, CompanyCode::SGX, $this->slot)?->reason)->toBe('Festivo interno')
        ->and($this->cancellations->find(RunKind::Weekly, CompanyCode::SDC, $this->slot))->toBeNull()
        ->and($this->cancellations->find(RunKind::Weekly, CompanyCode::SGX, $this->slot->addDays(3)))->toBeNull();
});

it('refuses to cancel a slot that already started', function () {
    $this->travelTo($this->slot);
    $this->artisan('cobro:cobro-semanal --empresa=SGX')->assertSuccessful();

    expect(fn () => $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Tarde', userId: null))
        ->toThrow(CannotChangeSlot::class, 'Ese envío ya empezó; no se puede cancelar.');
});

it('refuses to cancel a slot whose time passed', function () {
    expect(fn () => $this->cancellations->cancel(CompanyCode::SGX, $this->slot->subDay(), 'Tarde', userId: null))
        ->toThrow(CannotChangeSlot::class, 'La hora de ese envío ya pasó.');
});

it('closes cancel and resume 2 minutes before the send, so the scheduler never races them', function () {
    $this->travelTo($this->slot->subSeconds(121));
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);
    $this->cancellations->resume(CompanyCode::SGX, $this->slot);
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);

    $this->travelTo($this->slot->subSeconds(90));

    expect(fn () => $this->cancellations->resume(CompanyCode::SGX, $this->slot))
        ->toThrow(CannotChangeSlot::class, 'Ya no se puede cancelar ni reanudar: faltan menos de 2 minutos para el envío.')
        ->and(fn () => $this->cancellations->cancel(CompanyCode::SDC, $this->slot, 'Festivo interno', userId: null))
        ->toThrow(CannotChangeSlot::class, 'Ya no se puede cancelar ni reanudar: faltan menos de 2 minutos para el envío.')
        ->and(SlotCancellation::query()->pluck('company')->all())->toBe([CompanyCode::SGX]);
});

it('keeps the cancellation and its audit entry together when the audit log fails', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);
    $this->app->instance(AuditLogger::class, new class implements AuditLogger
    {
        public function record(string $action, ?string $subjectType = null, int|string|null $subjectId = null, array $changes = [], array $context = []): void
        {
            throw new RuntimeException('The audit log is down.');
        }
    });
    $failing = app(SlotCancellations::class);

    // Resuming leaves the cancellation in place, so the send stays cancelled.
    expect(fn () => $failing->resume(CompanyCode::SGX, $this->slot))
        ->toThrow(CannotChangeSlot::class, 'No se pudo guardar el cambio. Inténtalo de nuevo; el envío sigue como estaba.')
        ->and($this->cancellations->find(RunKind::Weekly, CompanyCode::SGX, $this->slot))->not->toBeNull();

    // Cancelling saves nothing, so the send still goes out.
    expect(fn () => $failing->cancel(CompanyCode::SDC, $this->slot, 'Festivo interno', userId: null))
        ->toThrow(CannotChangeSlot::class, 'No se pudo guardar el cambio. Inténtalo de nuevo; el envío sigue como estaba.')
        ->and($this->cancellations->find(RunKind::Weekly, CompanyCode::SDC, $this->slot))->toBeNull();
});

it('refuses to cancel without a reason', function () {
    expect(fn () => $this->cancellations->cancel(CompanyCode::SGX, $this->slot, '   ', userId: null))
        ->toThrow(CannotChangeSlot::class, 'Escribe por qué cancelas el envío.');

    expect(SlotCancellation::query()->exists())->toBeFalse();
});

it('refuses to cancel the same slot twice', function () {
    $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: null);

    expect(fn () => $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Otra vez', userId: null))
        ->toThrow(CannotChangeSlot::class, 'Ese envío ya está cancelado.');
});

it('audits the cancellation and the resume, with who and why', function () {
    $user = CobroUsers::create(Role::PortfolioAnalyst);
    $cancellation = $this->cancellations->cancel(CompanyCode::SGX, $this->slot, 'Festivo interno', userId: $user->id);
    $this->cancellations->resume(CompanyCode::SGX, $this->slot);

    expect($cancellation->cancelled_by)->toBe($user->id);

    foreach (['cobro.weekly.slot_cancelled', 'cobro.weekly.slot_resumed'] as $action) {
        $this->fakes->audit->assertRecorded($action, fn (AuditEntry $entry): bool => $entry->subjectType === 'cobro_cancelacion'
            && $entry->subjectId === $cancellation->id
            && $entry->context === ['company' => 'SGX', 'kind' => 'cobro_semanal', 'slot' => '2026-10-20 17:00', 'reason' => 'Festivo interno']);
    }
});

it('gives cobro.runs.cancel to admin, gerente and analista de cartera only', function () {
    $this->seed(CobroPermissionSeeder::class);

    $roles = SpatieRole::query()
        ->whereHas('permissions', fn ($query) => $query->where('name', 'cobro.runs.cancel'))
        ->orderBy('name')
        ->pluck('name')
        ->all();
    $expected = array_map(fn (Role $role): string => $role->value, [Role::Admin, Role::PortfolioManager, Role::PortfolioAnalyst, Role::SuperAdmin]);
    sort($expected);

    expect($roles)->toBe($expected)
        ->not->toContain(Role::Treasury->value)
        ->not->toContain(Role::SalesAdvisor->value);
});
