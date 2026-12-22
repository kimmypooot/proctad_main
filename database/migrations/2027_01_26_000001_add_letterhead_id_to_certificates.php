<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PDFs are built on request, so the certificate remembers its own letterhead.
        Schema::table('certificates', function (Blueprint $table) {
            $table->foreignId('letterhead_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('letterhead_id');
        });
    }
};
