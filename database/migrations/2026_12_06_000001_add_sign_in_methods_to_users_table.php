<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts created through a social provider or a passkey have no password.
     *
     * `email_first_verified_at` records that the address was proven once. Unlike
     * `email_verified_at` it is not cleared when the address changes, so a
     * social sign-in can tell an account that was never proven (safe to hand to
     * the provider's verified owner) from one whose new address is just pending.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
            $table->timestamp('email_first_verified_at')->nullable()->after('email_verified_at');
        });

        // Existing accounts count as verified once, even those with an address
        // change pending: a false "verified once" only asks for a proof when a
        // provider account is linked, a false "never verified" would hand the
        // account to whoever owns the new address.
        DB::table('users')->update(['email_first_verified_at' => DB::raw('COALESCE(email_verified_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_first_verified_at');
        });
    }
};
