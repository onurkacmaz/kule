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
            // A browser monitor's declarative steps. Encrypted at rest (the
            // model casts it), because a fill step may carry a secret value.
            // Text, not json: the ciphertext is not valid JSON, which Postgres
            // refuses in a json column.
            $table->text('browser_steps')->nullable();
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            // Screenshot of a failed browser check, on the private local disk.
            $table->string('screenshot_path')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn('browser_steps');
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->dropColumn('screenshot_path');
        });
    }
};
