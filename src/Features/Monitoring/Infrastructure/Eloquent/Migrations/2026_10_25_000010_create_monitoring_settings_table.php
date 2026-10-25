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
        // Product settings of an organization, next to the boilerplate's own.
        Schema::create('monitoring_settings', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->boolean('weekly_report')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitoring_settings');
    }
};
