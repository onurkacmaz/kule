<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->uuid('authorization_transaction_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->dropUnique(['authorization_transaction_id']);
            $table->dropColumn('authorization_transaction_id');
        });
    }
};
