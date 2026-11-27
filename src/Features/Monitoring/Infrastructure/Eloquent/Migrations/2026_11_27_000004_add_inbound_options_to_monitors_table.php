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
            // The token is the credential of the public inbound URL.
            $table->string('inbound_token', 64)->nullable()->unique();
            $table->string('inbound_provider', 20)->nullable();
            // A provider's shared secret, encrypted by the model cast.
            $table->text('inbound_secret')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropUnique(['inbound_token']);
            $table->dropColumn(['inbound_token', 'inbound_provider', 'inbound_secret']);
        });
    }
};
