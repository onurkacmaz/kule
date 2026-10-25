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
        Schema::table('status_pages', function (Blueprint $table) {
            // The page's language; null follows the organization's.
            $table->string('language', 5)->nullable();
        });

        Schema::table('status_page_subscribers', function (Blueprint $table) {
            // email, slack or webhook; the last two post to webhook_url (encrypted).
            $table->string('channel', 10)->default('email');
            $table->text('webhook_url')->nullable();
            // Finds a subscribed URL again without decrypting every row.
            $table->string('webhook_hash', 64)->nullable();
            $table->string('email')->nullable()->change();

            $table->unique(['status_page_id', 'webhook_hash']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('status_page_subscribers', function (Blueprint $table) {
            $table->dropUnique(['status_page_id', 'webhook_hash']);
            $table->dropColumn(['channel', 'webhook_url', 'webhook_hash']);
        });

        Schema::table('status_pages', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
