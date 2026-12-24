<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign module, step 6 — reward requests (การแลกรางวัล).
 *
 * Spec §05 + §5 of 02_Technical_Spec.md. The reward-request lifecycle is a
 * SEPARATE state machine from the campaign's own status, as the spec requires
 * ("แยกสถานะคำขอรางวัลออกจากสถานะแคมเปญ").
 *
 * The concurrency contract lives in two places and both are load-bearing:
 *
 *  • `unique(campaign_id, agent_id)` — one request per agent per campaign,
 *    full stop. Two simultaneous presses cannot both insert (TC-22, TC-44).
 *  • `unique(campaign_id, queue_no)` — the queue position is unique even when
 *    two requests are accepted in the same millisecond (spec: "กำหนด queue_no
 *    ไม่ซ้ำต่อแคมเปญแม้เวลาเท่ากัน").
 *
 * The slot counter itself is `campaigns.reserved_count`, incremented under a
 * row lock in the same transaction — see CampaignRedemption service. Keeping
 * the counter on the campaign row (rather than COUNT(*)-ing this table) gives
 * the lock a single, cheap row to serialise on.
 *
 * `pieces` snapshots campaigns.pieces_per_slot at reservation time: the spec
 * is explicit that pieces do NOT consume extra quota (TC-45 — 3 pieces × 5
 * slots, one redeem leaves 4 slots and reserves 3 pieces), so the two are
 * recorded independently and a later change to the campaign cannot rewrite
 * what an existing request was promised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();

            // Human-facing request number, shown on the agent's card.
            $table->string('request_no', 32);
            // Order the SERVER accepted the request under lock — not the time
            // the target was reached, and not the performance rank
            // ("อันดับและเวลาถึงเป้าไม่มีผล", TC-42).
            $table->unsignedInteger('queue_no');

            // reserved → verified → delivered, with held / rejected branches.
            $table->string('status', 24)->default('reserved');

            // Pieces promised to this request. See the class docblock.
            $table->unsignedInteger('pieces')->default(1);

            // What the agent's total was when the slot was taken, so a later
            // recalculation can be compared against the promise.
            $table->unsignedBigInteger('actual_at_request')->default(0);
            $table->unsignedBigInteger('target_at_request')->default(0);

            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('hold_reason')->nullable();
            $table->text('reject_reason')->nullable();
            $table->string('tracking_no', 64)->nullable();

            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('delivered_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // One request per agent per campaign — the primary race guard.
            $table->unique(['campaign_id', 'agent_id']);
            // Queue positions are unique per campaign even on identical clocks.
            $table->unique(['campaign_id', 'queue_no']);
            $table->unique(['tenant_id', 'request_no']);
            $table->index(['campaign_id', 'status']);
        });

        // Status history for a reward request — "บันทึกเวลา ลำดับคำขอ
        // ผู้ดำเนินการ และประวัติสถานะ". Separate from campaign_events because
        // this is per-request, and the rewards screens read it on its own.
        Schema::create('campaign_redemption_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_redemption_id')->constrained('campaign_redemptions')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['campaign_redemption_id', 'created_at'], 'cre_redemption_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_redemption_events');
        Schema::dropIfExists('campaign_redemptions');
    }
};
