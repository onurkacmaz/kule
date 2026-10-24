<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            // Responses slower than this make the monitor degraded; null turns it off.
            $table->unsignedInteger('degraded_threshold_ms')->nullable();
            $table->unsignedSmallInteger('consecutive_slow_checks')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn(['degraded_threshold_ms', 'consecutive_slow_checks']);
        });
    }
};
