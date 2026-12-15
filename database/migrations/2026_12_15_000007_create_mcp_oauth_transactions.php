<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('client_name');
            $table->char('browser_hash', 64);
            $table->text('request_parameters');
            $table->text('decision')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_transactions');
    }
};
