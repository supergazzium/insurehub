<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 P3 of docs/support-case-spec.md — the chase log (ทวง).
 *
 * Mirrors `payment_reminders`, which Collections already uses to show
 * "ทวง N ครั้ง · ล่าสุด …". Until now a case recorded that an email went out
 * (as a timeline event) but not that staff chased by phone or LINE, and there
 * was no count to show how hard a silent insurer had already been pushed.
 *
 * `target` distinguishes who was chased: the same case may be chasing an
 * insurer for a quotation and, later, the agent for a decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_case_chases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('support_case_id')->constrained('support_cases')->cascadeOnDelete();

            // Who we chased. `insurer` rows also carry carrier_id.
            $table->string('target', 16)->default('insurer'); // insurer | agent | customer
            $table->foreignId('carrier_id')->nullable()->constrained('carriers')->nullOnDelete();

            // How they were contacted. `email` rows are written automatically
            // when staff re-send a quotation request; the rest are logged by hand.
            $table->string('channel', 16)->default('phone'); // phone|line|email|sms|inperson|other
            $table->text('note')->nullable();

            // Snapshot of how long we had been waiting, so the history still
            // reads correctly after the case moves on.
            $table->unsignedSmallInteger('days_waiting')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'support_case_id'], 'scc_tenant_case_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_case_chases');
    }
};
