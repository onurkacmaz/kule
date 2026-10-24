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
            // The regions the monitor is checked from; null: all of them.
            $table->json('regions')->nullable();
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->string('region', 30)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn('regions');
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->dropColumn('region');
        });
    }
};
