<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign call log — BUG-4 from the E2E pass
 * (docs/campaign-e2e-test-plan.md case F11).
 *
 * `campaigns.calls.view` / `.calls.write` already existed as permission ticks
 * and were granted to the desk roles, but there was no table and no endpoint,
 * so the capability the UI implied returned 404.
 *
 * Spec §03 ("รายชื่อที่ทีมแคมเปญควรโทรติดตาม"): record who called and when,
 * the outcome (รับสาย / ไม่รับ / โทรกลับ), a note up to 500 characters, and —
 * when the outcome is โทรกลับ — a callback datetime that must be in the future.
 *
 * Shape follows `renewal_followups` (the app's existing follow-up log) rather
 * than inventing a new one: an append-only row per call, with an indexed
 * due-date so the overdue-callback queue sorts the same way every other
 * follow-up screen does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_followups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            // Who was called. Always an agent in this campaign's audience.
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();

            // answered | no_answer | call_back
            $table->string('outcome', 16);
            $table->string('note', 500)->nullable();
            // Required when outcome = call_back, and must be in the future.
            $table->timestamp('next_call_at')->nullable();

            // Snapshot of what the agent's total was at the time of the call,
            // so a later read of the log does not silently re-interpret the
            // conversation against a number that has since moved.
            $table->unsignedBigInteger('actual_at_call')->nullable();
            $table->unsignedBigInteger('target_at_call')->nullable();

            // The caller — stamped from the session, never from the request.
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['campaign_id', 'agent_id']);
            // Drives "callbacks due" sorting.
            $table->index(['tenant_id', 'next_call_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_followups');
    }
};
