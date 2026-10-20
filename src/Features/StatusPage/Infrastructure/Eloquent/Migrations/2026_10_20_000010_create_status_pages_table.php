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
        Schema::create('status_pages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('slug', 60)->unique()->comment('Public address of the page');
            $table->text('description')->nullable();
            $table->boolean('is_public')->default(true);
            $table->string('logo_url', 2048)->nullable();
            $table->string('accent_color', 7)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('organization_id');
        });

        Schema::create('status_page_monitor', function (Blueprint $table) {
            $table->foreignUuid('status_page_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('monitor_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['status_page_id', 'monitor_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('status_page_monitor');
        Schema::dropIfExists('status_pages');
    }
};
