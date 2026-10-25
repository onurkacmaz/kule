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
            // Days before the TLS certificate expires to alert; null turns the check off.
            $table->unsignedSmallInteger('certificate_alert_days')->nullable()->default(14);
            $table->timestamp('certificate_expires_at')->nullable();
            $table->string('certificate_issuer')->nullable();
            $table->timestamp('certificate_checked_at')->nullable();
            $table->string('certificate_error', 500)->nullable();
            // The smallest threshold already alerted for the current certificate.
            $table->unsignedSmallInteger('certificate_alerted_days')->nullable();

            $table->unsignedSmallInteger('domain_alert_days')->nullable();
            $table->timestamp('domain_expires_at')->nullable();
            $table->string('domain_registrar')->nullable();
            $table->timestamp('domain_checked_at')->nullable();
            $table->string('domain_error', 500)->nullable();
            $table->unsignedSmallInteger('domain_alerted_days')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn([
                'certificate_alert_days', 'certificate_expires_at', 'certificate_issuer', 'certificate_checked_at', 'certificate_error', 'certificate_alerted_days',
                'domain_alert_days', 'domain_expires_at', 'domain_registrar', 'domain_checked_at', 'domain_error', 'domain_alerted_days',
            ]);
        });
    }
};
