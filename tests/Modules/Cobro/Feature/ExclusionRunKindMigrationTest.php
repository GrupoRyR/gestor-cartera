<?php

use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\Exclusion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
 * The migration 2026_10_05_000011 gives each exclusion a run. Every
 * exclusion saved before it applied to both runs, so it becomes one row
 * per run with the same reason, expiry and author.
 */

function cobroExclusionRunKindMigration(): object
{
    return require app_path('Modules/Cobro/database/migrations/2026_10_05_000011_add_run_kind_to_cobro_exclusiones.php');
}

it('turns each existing exclusion into one row per run with the same data', function () {
    $migration = cobroExclusionRunKindMigration();
    $migration->down();

    DB::table('cobro_exclusiones')->insert([
        ['company' => 'SGX', 'client_id' => 11, 'client_code' => 'C11', 'client_name' => 'Cliente Once', 'tax_id' => '900', 'reason' => 'Acuerdo', 'expires_on' => '2026-12-31', 'created_by' => null, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00'],
        ['company' => 'SDC', 'client_id' => 12, 'client_code' => 'C12', 'client_name' => 'Cliente Doce', 'tax_id' => null, 'reason' => 'Jurídico', 'expires_on' => null, 'created_by' => null, 'created_at' => '2026-11-02 10:00:00', 'updated_at' => '2026-11-02 10:00:00'],
    ]);

    $migration->up();

    $rows = Exclusion::query()->orderBy('client_id')->orderBy('id')->get();

    expect($rows)->toHaveCount(4)
        ->and($rows->where('client_id', 11)->pluck('run_kind')->all())->toEqualCanonicalizing([RunKind::Weekly, RunKind::Circularization])
        ->and($rows->where('client_id', 12)->pluck('run_kind')->all())->toEqualCanonicalizing([RunKind::Weekly, RunKind::Circularization])
        ->and($rows->where('client_id', 11)->pluck('reason')->unique()->all())->toBe(['Acuerdo'])
        ->and($rows->where('client_id', 11)->map(fn (Exclusion $row): ?string => $row->expires_on?->format('Y-m-d'))->unique()->values()->all())->toBe(['2026-12-31'])
        ->and($rows->where('client_id', 12)->pluck('created_at')->map->format('Y-m-d H:i')->unique()->values()->all())->toBe(['2026-11-02 10:00']);
});

it('allows one exclusion per client and run', function () {
    $row = ['company' => 'SGX', 'client_id' => 11, 'client_code' => 'C11', 'client_name' => 'Cliente Once', 'reason' => 'Acuerdo'];

    DB::table('cobro_exclusiones')->insert([...$row, 'run_kind' => 'cobro_semanal']);
    DB::table('cobro_exclusiones')->insert([...$row, 'run_kind' => 'circularizacion']);

    expect(fn () => DB::table('cobro_exclusiones')->insert([...$row, 'run_kind' => 'cobro_semanal']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('rolls back to one row per client', function () {
    $row = ['company' => 'SGX', 'client_code' => 'C11', 'client_name' => 'Cliente Once', 'reason' => 'Acuerdo'];

    DB::table('cobro_exclusiones')->insert([...$row, 'client_id' => 11, 'run_kind' => 'cobro_semanal']);
    DB::table('cobro_exclusiones')->insert([...$row, 'client_id' => 11, 'run_kind' => 'circularizacion']);
    DB::table('cobro_exclusiones')->insert([...$row, 'client_id' => 12, 'run_kind' => 'circularizacion']);

    cobroExclusionRunKindMigration()->down();

    expect(DB::table('cobro_exclusiones')->orderBy('client_id')->pluck('client_id')->all())->toBe([11, 12]);

    cobroExclusionRunKindMigration()->up();
});
