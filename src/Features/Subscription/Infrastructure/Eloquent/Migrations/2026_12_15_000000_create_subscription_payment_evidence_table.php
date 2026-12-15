<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payment_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('provider_subscription_id');
            $table->string('provider_payment_id');
            $table->unsignedBigInteger('amount');
            $table->timestamp('recorded_at');

            $table->unique(['provider', 'provider_payment_id']);
            $table->index(['organization_id', 'provider', 'provider_subscription_id'], 'subscription_payment_evidence_lookup');
        });

        $this->updatePlanFeature(enable: true);
    }

    public function down(): void
    {
        $this->updatePlanFeature(enable: false);

        Schema::dropIfExists('subscription_payment_evidence');
    }

    private function updatePlanFeature(bool $enable): void
    {
        $plans = DB::table('plans')->whereIn('slug', ['pro-monthly', 'pro-yearly'])->get();

        foreach ($plans as $plan) {
            $features = json_decode($plan->features ?? '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];
            $features = array_values(array_filter($features, fn ($feature) => $feature !== 'mcp-access'));

            if ($enable) {
                $features[] = 'mcp-access';
            }

            DB::table('plans')->where('id', $plan->id)->update([
                'features' => json_encode($features, JSON_THROW_ON_ERROR),
            ]);
        }
    }
};
