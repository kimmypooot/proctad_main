<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set on signatories that IMIS owns the name and position of.
        Schema::table('signatories', fn (Blueprint $table) => $table->unsignedBigInteger('imis_user_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('signatories', function (Blueprint $table) {
            $table->dropIndex(['imis_user_id']);
            $table->dropColumn('imis_user_id');
        });
    }
};
