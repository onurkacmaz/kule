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
        Schema::create('on_call_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('timezone', 64)->default('UTC');
            $table->string('rotation', 10);
            // The start of the first shift; shifts follow each other from there.
            $table->timestamp('starts_at');
            $table->json('participants');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('escalation_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('steps');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('monitors', function (Blueprint $table) {
            $table->foreignUuid('escalation_policy_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('incidents', function (Blueprint $table) {
            // How many steps of the escalation policy were notified.
            $table->unsignedSmallInteger('escalation_step')->default(0);
            $table->timestamp('last_escalated_at')->nullable();
            $table->text('postmortem')->nullable();
            $table->timestamp('postmortem_published_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            $table->dropColumn(['escalation_step', 'last_escalated_at', 'postmortem', 'postmortem_published_at']);
        });

        Schema::table('monitors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('escalation_policy_id');
        });

        Schema::dropIfExists('escalation_policies');
        Schema::dropIfExists('on_call_schedules');
    }
};
