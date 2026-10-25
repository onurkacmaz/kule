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
        Schema::create('notification_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 20);
            // Encrypted: holds webhook URLs, tokens and API keys.
            $table->text('config');
            $table->json('events')->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('is_enabled')->default(true);
            $table->string('disabled_reason', 20)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_delivery_at')->nullable();
            $table->string('last_delivery_status', 20)->nullable();
            $table->string('last_delivery_error', 500)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'is_default']);
        });

        Schema::create('monitor_notification_channel', function (Blueprint $table) {
            $table->foreignUuid('monitor_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('notification_channel_id')->constrained()->cascadeOnDelete();

            $table->primary(['monitor_id', 'notification_channel_id']);
            $table->index('notification_channel_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitor_notification_channel');
        Schema::dropIfExists('notification_channels');
    }
};
