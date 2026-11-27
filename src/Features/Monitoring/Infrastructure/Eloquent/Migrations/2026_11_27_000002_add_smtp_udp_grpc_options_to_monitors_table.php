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
            $table->string('smtp_security', 20)->nullable()->default('starttls');
            $table->string('udp_payload', 512)->nullable();
            $table->string('udp_expect', 512)->nullable();
            $table->string('grpc_service')->nullable();
            $table->boolean('grpc_tls')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn(['smtp_security', 'udp_payload', 'udp_expect', 'grpc_service', 'grpc_tls']);
        });
    }
};
