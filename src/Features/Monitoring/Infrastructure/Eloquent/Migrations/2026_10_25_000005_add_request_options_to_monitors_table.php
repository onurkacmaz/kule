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
            $table->json('request_headers')->nullable();
            $table->text('request_body')->nullable();
            // Encrypted: basic auth credentials or a bearer token.
            $table->text('request_auth')->nullable();
            $table->boolean('follow_redirects')->default(false);
            $table->json('assertions')->nullable();
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            // What the server answered when a check failed, to find the cause.
            $table->json('response_headers')->nullable();
            $table->text('response_body')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn(['request_headers', 'request_body', 'request_auth', 'follow_redirects', 'assertions']);
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->dropColumn(['response_headers', 'response_body']);
        });
    }
};
