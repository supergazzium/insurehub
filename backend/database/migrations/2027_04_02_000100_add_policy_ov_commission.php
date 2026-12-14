<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OV (Override) commission — the EXTRA commission the insurance company pays
 * InsureHub on top of the standard carrier→hub rate. It is company INCOME
 * (not paid out to the agent), entered per-policy on the policy edit form.
 * Mirrors comm_carrier_to_hub_* (rate fraction + baht amount).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table): void {
            $table->decimal('comm_carrier_to_hub_ov_rate', 8, 5)->nullable()->after('comm_carrier_to_hub_amount');
            $table->decimal('comm_carrier_to_hub_ov_amount', 15, 2)->nullable()->after('comm_carrier_to_hub_ov_rate');
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table): void {
            $table->dropColumn(['comm_carrier_to_hub_ov_rate', 'comm_carrier_to_hub_ov_amount']);
        });
    }
};
