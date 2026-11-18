<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bulk approval releases certificates in the background (ReleaseCertificate),
     * one PDF and email each. While one waits for the worker it is marked here,
     * so it leaves the approval queue at once instead of being approved twice.
     * The index serves the queue's own lookup, which runs on every page load
     * for the sidebar badge.
     */
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->timestamp('release_queued_at')->nullable()->after('released_at');
            $table->index(['status', 'type', 'testing_center_id'], 'certificates_approval_queue_index');
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropIndex('certificates_approval_queue_index');
            $table->dropColumn('release_queued_at');
        });
    }
};
