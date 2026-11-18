<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commission employees are registered automatically from IMIS the first time
     * they sign in, and IMIS does not hold a mobile number. The record exists
     * without one; it is asked for when the record is next edited.
     */
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('mobile_number', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('mobile_number', 20)->nullable(false)->change();
        });
    }
};
