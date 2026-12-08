<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link a สลักหลัง payment back to the policy_event that generated it, so the
 * edit/void flow can find and reverse the exact payment + its commission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_payments', function (Blueprint $table): void {
            $table->foreignId('endorsement_event_id')->nullable()->after('policy_installment_id')
                ->constrained('policy_events')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('policy_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('endorsement_event_id');
        });
    }
};
