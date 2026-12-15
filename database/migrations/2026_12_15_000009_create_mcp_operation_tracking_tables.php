<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_tool_calls', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUuid('connection_id')->constrained('mcp_connections')->cascadeOnDelete();
            $table->string('tool', 80);
            $table->string('outcome', 30);
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->index();
            $table->index(['connection_id', 'created_at']);
        });

        Schema::create('mcp_idempotency_keys', function (Blueprint $table) {
            $table->foreignUuid('connection_id')->constrained('mcp_connections')->cascadeOnDelete();
            $table->uuid('request_key');
            $table->char('fingerprint', 64);
            $table->longText('response');
            $table->timestamp('expires_at')->index();
            $table->primary(['connection_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_idempotency_keys');
        Schema::dropIfExists('mcp_tool_calls');
    }
};
