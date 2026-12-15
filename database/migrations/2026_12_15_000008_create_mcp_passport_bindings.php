<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_passport_auth_codes', function (Blueprint $table): void {
            $table->char('code_id', 80)->primary();
            $table->foreign('code_id')->references('id')->on('oauth_auth_codes')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->unique()->constrained('mcp_connections')->cascadeOnDelete();
            $table->string('client_id');
        });

        Schema::create('mcp_passport_access_tokens', function (Blueprint $table): void {
            $table->char('token_id', 80)->primary();
            $table->foreign('token_id')->references('id')->on('oauth_access_tokens')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->constrained('mcp_connections')->cascadeOnDelete();
            $table->string('client_id');
            $table->index('connection_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_passport_access_tokens');
        Schema::dropIfExists('mcp_passport_auth_codes');
    }
};
