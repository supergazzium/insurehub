<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign module, step 5 — the qualification engine's storage.
 *
 * `campaign_jobs` is the per-policy verdict: one row per (campaign, policy)
 * recording whether it counted, for how much, and — when it did not — why.
 * Keeping the rejects (with a reason) is what makes the ดูรายการงานที่ใช้คำนวณยอด
 * screen able to explain a total instead of just asserting it.
 *
 * `campaign_progress` is the per-agent rollup: the single row the card, the
 * ranking table and the redeem check all read, so they cannot disagree.
 *
 * Deviation from 02_Technical_Spec.md §2, already recorded in
 * docs/campaign-field-mapping.md: the spec's `unique(campaign_id, job_id)`
 * becomes `unique(campaign_id, policy_id)`. `policies.job_no` is populated on
 * 19 of 21,820 rows and carries no unique index, so it cannot key anything;
 * `policies.id` is the only reliable identity.
 *
 * Money is stored in satang (integer) per spec §1 — never float.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            // The job. See the class docblock for why this is policy_id.
            $table->foreignId('policy_id')->constrained('policies')->cascadeOnDelete();
            // Credited agent — denormalised from policies.writing_agent_id at
            // evaluation time so a later re-assignment cannot silently move a
            // historical campaign total.
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();

            // The verdict.
            $table->boolean('eligible')->default(false);
            // Why NOT, when eligible = false. Null when it counted.
            // Values: CampaignEligibility::REASON_*
            $table->string('reason', 48)->nullable();

            // เบี้ยรวมภาษีและอากร in satang. Populated regardless of metric so a
            // case-metric campaign can still show premium in the jobs list.
            $table->unsignedBigInteger('gross_satang')->default(0);

            // Which date actually placed this job in the window, and which
            // basis was used — so a verdict can be audited without re-deriving
            // the campaign's settings at the time.
            $table->date('basis_date')->nullable();
            $table->string('date_basis', 16)->nullable();

            // Snapshot of the inputs the verdict turned on, for the audit trail:
            // policy status, payment status, installment row count, product id.
            $table->json('snapshot')->nullable();

            $table->timestamp('evaluated_at')->useCurrent();
            $table->timestamps();

            $table->unique(['campaign_id', 'policy_id']);
            // "all counting jobs for this agent" — the rollup's driving index.
            $table->index(['campaign_id', 'agent_id', 'eligible']);
        });

        Schema::create('campaign_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();

            // `actual` in the campaign's own unit: a count for the case metric,
            // satang for the premium metric. Stored as the unit the target uses
            // so comparisons never need a conversion step.
            $table->unsignedBigInteger('actual')->default(0);
            // Convenience breakdown — both are always maintained.
            $table->unsignedInteger('case_count')->default(0);
            $table->unsignedBigInteger('premium_satang')->default(0);

            $table->boolean('achieved')->default(false);
            // First time the target was met. Kept even if `actual` later drops
            // below target (spec: "เก็บไว้แม้ยอดลดลง") — it drives the
            // "ถึงเป้าก่อน" ordering, which is deliberately distinct from the
            // current performance rank.
            $table->timestamp('first_achieved_at')->nullable();
            // Most recent moment the target was (re-)met.
            $table->timestamp('reached_at')->nullable();

            $table->timestamp('recalculated_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'agent_id']);
            // Ranking: ยอดมากไปน้อย.
            $table->index(['campaign_id', 'actual']);
            $table->index(['campaign_id', 'achieved']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_progress');
        Schema::dropIfExists('campaign_jobs');
    }
};
