<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            // The Web Push endpoint of the device, its keys and the user agent
            // of the browser that registered it. The endpoint is the identity of
            // the subscription, so a device that re-subscribes keeps one row.
            // It is stored encrypted, and its plain SHA-256 hash carries that
            // identity: encrypted values differ on every save, so the hash is
            // what can be found and kept unique.
            $table->text('endpoint');
            $table->string('endpoint_hash', 64);
            $table->text('p256dh');
            $table->text('auth');
            $table->string('user_agent')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'endpoint_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
