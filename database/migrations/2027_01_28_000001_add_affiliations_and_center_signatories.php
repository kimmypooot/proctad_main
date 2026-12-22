<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('affiliations', 500)->nullable();
        });
        // Null = not specific to a testing center.
        Schema::table('signatories', function (Blueprint $table) {
            $table->foreignId('testing_center_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('members', fn (Blueprint $table) => $table->dropColumn('affiliations'));
        Schema::table('signatories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('testing_center_id');
        });
    }
};
