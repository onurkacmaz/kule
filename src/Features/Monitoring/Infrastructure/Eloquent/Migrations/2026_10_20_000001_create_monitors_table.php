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
        Schema::create('monitors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('type', 20)->default('http');
            $table->string('url', 2048)->nullable();
            $table->string('method', 10)->default('GET');
            $table->unsignedSmallInteger('expected_status')->nullable()->comment('NULL accepts any status below 400');
            $table->string('keyword')->nullable()->comment('Text the response body must contain');
            $table->unsignedSmallInteger('timeout_seconds')->default(10);
            $table->unsignedInteger('interval_seconds')->default(300);
            $table->unsignedTinyInteger('failure_threshold')->default(2)->comment('Consecutive failures before the monitor is down');
            $table->string('heartbeat_token', 64)->nullable()->unique();
            $table->unsignedInteger('heartbeat_grace_seconds')->default(60);
            $table->json('allowed_ips')->nullable()->comment('Heartbeat source IPs or CIDR ranges');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->boolean('is_paused')->default(false);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('last_status_change_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'status']);
            $table->index(['is_paused', 'next_check_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitors');
    }
};
