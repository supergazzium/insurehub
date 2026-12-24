<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign module, step 3 — the campaign entity, its product set, its audience,
 * its participants, and the event feed.
 *
 * Spec: IHOS_Campaign_Spec_V2.docx + 02_Technical_Spec.md §2.
 * Field mapping and the open data decisions: docs/campaign-field-mapping.md.
 *
 * Deliberately NOT in this migration (they belong to the engine, steps 5-6):
 *   campaign_jobs, campaign_progress, campaign_redemptions, campaign_followups
 * Creating them now would mean shipping empty tables whose shape depends on
 * decisions that are still open (rider-only match, ผ่อน "paid", etc.).
 *
 * Two deviations from the spec's proposed schema, both evidence-driven:
 *
 *  • `campaign_jobs unique(campaign_id, job_id)` becomes a `policy_id` FK when
 *    it lands — `policies.job_no` is populated on 19 of 21,820 rows (0.09%)
 *    and carries no unique index, so it cannot key anything.
 *  • The spec's `metric`/`target` pair is split into `target_cases` (int) and
 *    `target_premium_satang` (bigint). One nullable column per metric keeps the
 *    unit unambiguous at the storage layer — a single `target` column would
 *    silently mean "เคส" or "สตางค์" depending on a sibling column, which is
 *    exactly the ambiguity that produced the annual_premium defects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('campaign_code', 32);

            // ── Identity (spec §01) ──────────────────────────────────────
            // Nullable because "บันทึกร่างได้แม้กรอกไม่ครบ" — a draft may be
            // saved with almost nothing filled in. Presence is enforced at
            // submit time by CampaignService::completenessErrors(), not by the
            // schema; a NOT NULL here would make the autosave-a-partial-draft
            // affordance impossible (the same reason policies.writing_agent_id
            // was relaxed in 2027_02_15_000400).
            $table->string('name', 120)->nullable();
            $table->string('reward_name', 120)->nullable();
            // จำนวนชิ้นต่อสิทธิ์ — pieces handed over per redeemed slot. Does
            // NOT consume extra quota (TC-45: 3 pieces x 5 slots, one redeem
            // leaves 4 slots and reserves 3 pieces).
            $table->unsignedInteger('pieces_per_slot')->default(1);
            $table->text('description')->nullable();

            // ── Quota (spec §01 + §5) ────────────────────────────────────
            // unlimited=true  → quota IS NULL (TC-40: ticking ไม่จำกัด after
            //                   typing 5 must store null, not keep 5)
            // unlimited=false → quota 0..99,999,999; 0 closes redemption (TC-37)
            $table->boolean('unlimited')->default(false);
            $table->unsignedInteger('quota')->nullable();
            // Reservation counter, incremented under a row lock at redeem time
            // (step 6). Lives here so the lock has a single row to take.
            $table->unsignedInteger('reserved_count')->default(0);

            // ── Window (spec §01) ────────────────────────────────────────
            // Dates are Thai business dates; all boundary arithmetic is done in
            // Asia/Bangkok because config/app.php is UTC. end_exclusive is
            // derived (end_date + 1 day), never stored.
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            // submitted → policies.create_date | coverage → effective_date
            $table->string('date_basis', 16)->default('submitted');

            // ── Target (spec §01) ────────────────────────────────────────
            // Exactly one is set, per `metric`. See the class docblock.
            $table->string('metric', 16)->nullable();
            $table->unsignedInteger('target_cases')->nullable();
            $table->unsignedBigInteger('target_premium_satang')->nullable();

            // ── Lifecycle ────────────────────────────────────────────────
            $table->string('status', 24)->default('draft');
            $table->timestamp('status_changed_at')->nullable();
            // Settlement clock. cutoff_at = end_exclusive + 30 calendar days,
            // and is BOTH the approve/pay deadline and the redeem deadline —
            // the spec says twice that the two 30-day periods are not added.
            $table->timestamp('cutoff_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            // ยุติก่อนกำหนด always records a reason.
            $table->timestamp('terminated_at')->nullable();
            $table->text('terminate_reason')->nullable();

            // ── Actors ───────────────────────────────────────────────────
            // approved_by is compared against created_by to enforce
            // "ผู้สร้างห้ามอนุมัติแคมเปญของตนเอง" (TC-26).
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'campaign_code']);
            $table->index(['tenant_id', 'status']);
            // Drives the "which campaigns are due to roll over" sweeps.
            $table->index(['tenant_id', 'end_date']);
            $table->index(['tenant_id', 'cutoff_at']);
        });

        // Participating products. A policy qualifies when its main product OR
        // any of its riders' products is in this set (rider premium is already
        // inside the policy gross — do NOT sum it separately).
        Schema::create('campaign_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['campaign_id', 'product_id']);
        });

        // ผู้เห็นการ์ด — who can SEE the campaign. Being listed here does NOT
        // enroll anyone: "การเลือกนี้ไม่ลงทะเบียนแทนตัวแทน". Append-only after
        // publish (removal is draft-only).
        Schema::create('campaign_audiences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->timestamp('added_at')->useCurrent();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['campaign_id', 'agent_id']);
        });

        // ผู้เข้าร่วม — agents who pressed เข้าร่วม themselves. No join row
        // means no performance, no rank, no redeem rights, however many
        // qualifying policies they wrote (TC-02, TC-30).
        Schema::create('campaign_participants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            // WRITE-ONCE. "เก็บเวลาเข้าร่วมครั้งแรกเพียงครั้งเดียว" — pressing
            // เข้าร่วม twice must not move this (TC-03). Enforced in the
            // service; the unique index below makes a second row impossible.
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamps();

            $table->unique(['campaign_id', 'agent_id']);
            // "who joined, most recent first" + the joined-count aggregates.
            $table->index(['campaign_id', 'joined_at']);
        });

        // One chronological feed per campaign: created, submitted, returned,
        // approved, published, audience added, terminated, settled. Same
        // pattern as support_case_events — every mutation lands here, so
        // nothing changes without showing up in the history that
        // `campaigns.audit.view` renders.
        Schema::create('campaign_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['campaign_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Child-first; every FK above is cascadeOnDelete so order only matters
        // for the explicit drops.
        Schema::dropIfExists('campaign_events');
        Schema::dropIfExists('campaign_participants');
        Schema::dropIfExists('campaign_audiences');
        Schema::dropIfExists('campaign_products');
        Schema::dropIfExists('campaigns');
    }
};
