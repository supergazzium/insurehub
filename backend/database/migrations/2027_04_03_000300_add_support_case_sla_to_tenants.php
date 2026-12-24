<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 of docs/support-case-spec.md — ติดตามงาน (follow-up).
 *
 * Until now "overdue" meant only "someone typed a date in the past", so a case
 * sitting ten days with no insurer reply was invisible to the queue. These
 * thresholds let the server DERIVE staleness from the timestamps it already
 * keeps (asked_at / replied_at / status_changed_at) instead of relying on a
 * human to remember.
 *
 * Days, per tenant, because chase cadence is a business decision: how long an
 * insurer may stay silent before we chase, and how long an agent may sit on a
 * quotation before we chase them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedSmallInteger('case_insurer_sla_days')->default(5)->after('email_signature');
            $table->unsignedSmallInteger('case_agent_sla_days')->default(3)->after('case_insurer_sla_days');
            $table->unsignedSmallInteger('case_unassigned_sla_days')->default(1)->after('case_agent_sla_days');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn([
                'case_insurer_sla_days',
                'case_agent_sla_days',
                'case_unassigned_sla_days',
            ]);
        });
    }
};
