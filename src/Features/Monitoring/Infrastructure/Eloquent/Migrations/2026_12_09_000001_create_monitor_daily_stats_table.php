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
        // The checks of a monitor summed per calendar day (in the
        // organization's timezone) and region: what the reports read, so a
        // 90-day report never scans millions of raw checks.
        Schema::create('monitor_daily_stats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('monitor_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // '' when the check named no region (single-region installs).
            $table->string('region', 30)->default('');
            $table->unsignedInteger('checks')->default(0);
            $table->unsignedInteger('up_checks')->default(0);
            $table->unsignedInteger('down_checks')->default(0);
            $table->unsignedInteger('failed_4xx')->default(0);
            $table->unsignedInteger('failed_5xx')->default(0);
            $table->unsignedInteger('failed_no_response')->default(0);
            $table->unsignedInteger('failed_other')->default(0);
            $table->unsignedBigInteger('response_time_sum_ms')->default(0);
            $table->unsignedInteger('response_time_count')->default(0);
            // Response times of the successful checks in ResponseHistogram's buckets.
            $table->json('histogram');

            $table->unique(['monitor_id', 'date', 'region']);
            $table->index(['organization_id', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitor_daily_stats');
    }
};
