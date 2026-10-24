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
            $table->string('custom_domain', 253)->nullable()->unique()->comment('Hostname the page is also served on');
            $table->string('custom_domain_status', 20)->nullable();
            $table->string('custom_domain_token', 64)->nullable()->comment('Value of the ownership TXT record');
            $table->string('custom_domain_provider_id')->nullable()->comment('Identifier of the domain at the hosting provider');
            $table->json('custom_domain_records')->nullable()->comment('DNS records the hosting provider asks for');
            $table->string('custom_domain_error', 500)->nullable();
            $table->timestamp('custom_domain_requested_at')->nullable();
            $table->timestamp('custom_domain_checked_at')->nullable();
            $table->timestamp('custom_domain_verified_at')->nullable();

            $table->index('custom_domain_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('status_pages', function (Blueprint $table) {
            $table->dropIndex(['custom_domain_status']);
            $table->dropUnique(['custom_domain']);
            $table->dropColumn([
                'custom_domain',
                'custom_domain_status',
                'custom_domain_token',
                'custom_domain_provider_id',
                'custom_domain_records',
                'custom_domain_error',
                'custom_domain_requested_at',
                'custom_domain_checked_at',
                'custom_domain_verified_at',
            ]);
        });
    }
};
