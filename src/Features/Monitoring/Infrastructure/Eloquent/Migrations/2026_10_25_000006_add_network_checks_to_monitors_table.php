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
            // TCP and DNS monitors.
            $table->string('host', 253)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('dns_record_type', 10)->nullable();
            $table->string('dns_expected_value')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn(['host', 'port', 'dns_record_type', 'dns_expected_value']);
        });
    }
};
