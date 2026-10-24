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
            // Hashed; visitors must enter it to see the page.
            $table->string('password')->nullable();
        });

        Schema::table('status_page_monitor', function (Blueprint $table) {
            $table->string('group_name', 100)->nullable();
        });

        Schema::create('status_page_subscribers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('status_page_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('token', 64)->unique();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['status_page_id', 'email']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('status_page_subscribers');

        Schema::table('status_page_monitor', function (Blueprint $table) {
            $table->dropColumn('group_name');
        });

        Schema::table('status_pages', function (Blueprint $table) {
            $table->dropColumn('password');
        });
    }
};
