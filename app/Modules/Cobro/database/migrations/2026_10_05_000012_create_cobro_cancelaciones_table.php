<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A scheduled send that someone cancelled before it started: one row per
 * company, kind (a RunKind value) and slot, saved like
 * cobro_runs.scheduled_for (RunPlanner::slot()). Resuming the send deletes
 * the row; the audit log keeps the history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cobro_cancelaciones', function (Blueprint $table) {
            $table->id();
            $table->string('company', 3);
            $table->string('kind', 30);
            $table->dateTime('scheduled_for');
            $table->string('reason', 500);
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company', 'kind', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobro_cancelaciones');
    }
};
