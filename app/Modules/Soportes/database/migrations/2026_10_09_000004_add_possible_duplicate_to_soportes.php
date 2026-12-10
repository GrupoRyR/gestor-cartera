<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Possible duplicates: the sha256 of each file (null for files uploaded
 * before this migration, which never match by file) and, per receipt, the
 * earlier receipt it may duplicate. The index serves the match by company,
 * client and payment date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soporte_archivos', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable()->after('size')->index();
        });

        Schema::table('soportes', function (Blueprint $table) {
            $table->foreignId('possible_duplicate_of')->nullable()->after('status')->constrained('soportes')->nullOnDelete();
            $table->index(['company', 'client_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('soportes', function (Blueprint $table) {
            $table->dropIndex(['company', 'client_id', 'paid_at']);
            $table->dropConstrainedForeignId('possible_duplicate_of');
        });

        Schema::table('soporte_archivos', function (Blueprint $table) {
            $table->dropIndex(['sha256']);
            $table->dropColumn('sha256');
        });
    }
};
