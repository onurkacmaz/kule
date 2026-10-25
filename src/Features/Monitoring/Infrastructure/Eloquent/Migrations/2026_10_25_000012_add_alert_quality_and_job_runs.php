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
            // An outage of the parent explains the monitor's: its alerts are held back.
            $table->foreignUuid('parent_monitor_id')->nullable()->constrained('monitors')->nullOnDelete();
            // Set while the monitor goes down and up too often to alert on each change.
            $table->timestamp('flapping_since')->nullable();
            // Heartbeat runs: /start and /fail pings, and how long a run may take.
            $table->unsignedInteger('heartbeat_max_duration_seconds')->nullable();
            $table->timestamp('last_run_started_at')->nullable();
            $table->unsignedInteger('last_run_duration_ms')->nullable();
            $table->smallInteger('last_run_exit_code')->nullable();
            // Alert when the last hour is much slower than the week before.
            $table->boolean('slowdown_alerts')->default(false);
        });

        Schema::table('incidents', function (Blueprint $table) {
            // Why nobody was alerted: "dependency" or "flapping".
            $table->string('suppressed_reason', 20)->nullable();
            $table->uuid('suppressed_by_monitor_id')->nullable();
        });

        Schema::table('notification_channels', function (Blueprint $table) {
            // {"start": "22:00", "end": "08:00", "timezone": "Europe/Istanbul"}
            $table->json('quiet_hours')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('notification_channels', function (Blueprint $table) {
            $table->dropColumn('quiet_hours');
        });

        Schema::table('incidents', function (Blueprint $table) {
            $table->dropColumn(['suppressed_reason', 'suppressed_by_monitor_id']);
        });

        Schema::table('monitors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_monitor_id');
            $table->dropColumn(['flapping_since', 'heartbeat_max_duration_seconds', 'last_run_started_at', 'last_run_duration_ms', 'last_run_exit_code', 'slowdown_alerts']);
        });
    }
};
