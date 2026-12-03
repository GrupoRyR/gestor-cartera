<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each exclusion now says which run it applies to (run_kind, a RunKind
 * value): the weekly collection or the circularization. A client may be
 * excluded from both, as one row per run, each with its own reason and
 * expiry; the unique key moves from client_id to (client_id, run_kind).
 *
 * Every exclusion saved before this applied to both runs, so each row
 * becomes the weekly one and gets a circularization copy with the same
 * data: nobody excluded today starts receiving either mail.
 */
return new class extends Migration
{
    private const string WEEKLY = 'cobro_semanal';

    private const string CIRCULARIZATION = 'circularizacion';

    public function up(): void
    {
        Schema::table('cobro_exclusiones', function (Blueprint $table) {
            $table->string('run_kind', 20)->nullable()->after('client_id');
        });

        DB::table('cobro_exclusiones')->update(['run_kind' => self::WEEKLY]);

        Schema::table('cobro_exclusiones', function (Blueprint $table) {
            $table->dropUnique(['client_id']);
            $table->unique(['client_id', 'run_kind']);
        });

        $columns = ['company', 'client_id', 'client_code', 'client_name', 'tax_id', 'reason', 'expires_on', 'created_by', 'created_at', 'updated_at'];

        DB::table('cobro_exclusiones')->insertUsing(
            [...$columns, 'run_kind'],
            DB::table('cobro_exclusiones')->select($columns)->selectRaw('?', [self::CIRCULARIZATION])->where('run_kind', self::WEEKLY),
        );

        Schema::table('cobro_exclusiones', function (Blueprint $table) {
            $table->string('run_kind', 20)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        // Back to one row per client: the weekly row wins when there are two.
        // The derived table lets MySQL read the table it deletes from.
        DB::table('cobro_exclusiones')
            ->where('run_kind', self::CIRCULARIZATION)
            ->whereIn('client_id', DB::query()->select('client_id')->fromSub(
                DB::table('cobro_exclusiones')->select('client_id')->where('run_kind', self::WEEKLY),
                'weekly',
            ))
            ->delete();

        Schema::table('cobro_exclusiones', function (Blueprint $table) {
            $table->dropUnique(['client_id', 'run_kind']);
            $table->unique('client_id');
            $table->dropColumn('run_kind');
        });
    }
};
