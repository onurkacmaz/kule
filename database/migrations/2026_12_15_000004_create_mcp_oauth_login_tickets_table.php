<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_login_tickets', function (Blueprint $table): void {
            $table->char('ticket_hash', 64)->primary();
            $table->string('purpose', 32);
            $table->char('transaction_hash', 64);
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();

            $table->unique(['purpose', 'transaction_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_login_tickets');
    }
};
