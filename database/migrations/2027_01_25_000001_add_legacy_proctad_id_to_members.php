<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PROCTAD IDs are standardised as PROCTAD-CSCRO8-…, the form the app
     * issues. Members imported from the legacy system carried a year in theirs
     * (PROCTAD-2026-2A90C) and are renamed on import, keeping their random
     * part. Their old ID is kept here because it is printed on ID cards and
     * encoded in QR codes already in people's hands, which must keep
     * resolving (Member::scopeWhereProctadCode).
     */
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('legacy_proctad_id', 30)->nullable()->unique()->after('proctad_id');
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['legacy_proctad_id']);
            $table->dropColumn('legacy_proctad_id');
        });
    }
};
