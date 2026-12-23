<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 of docs/support-case-spec.md — the case entity itself.
 *
 * A support case tracks one quotation-shopping job: staff email several
 * insurers, the insurers reply with a quotation PDF, staff forward the chosen
 * PDF to the agent, and on a "customer buys" the case hands off to the policy
 * wizard. Until now the whole module ran on hardcoded mock data in the Vue
 * component, so nothing survived a page refresh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('case_no', 32);

            // Who the case is about. customer_id is nullable because a cold
            // lead has no customer row yet — the name is captured either way.
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 32)->nullable();
            $table->string('customer_email')->nullable();

            // The selling agent this case belongs to.
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();

            // Ownership is an INTERNAL user, never an agent.
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();

            // What we're shopping for. No product_id: the product isn't chosen
            // until an insurer quotes, so this stays free text.
            $table->string('product_note');
            $table->decimal('target_premium', 14, 2)->nullable();
            $table->text('requirements')->nullable();

            $table->string('status', 24)->default('new');
            $table->string('lost_reason', 32)->nullable();
            $table->text('lost_note')->nullable();

            // Outcome. won_attachment_id points at the quotation PDF the
            // customer accepted and is what the policy-draft handoff reads.
            $table->foreignId('won_carrier_id')->nullable()->constrained('carriers')->nullOnDelete();
            $table->foreignId('won_attachment_id')->nullable()
                ->constrained('mail_attachments')->nullOnDelete();
            $table->foreignId('converted_policy_id')->nullable()
                ->constrained('policies')->nullOnDelete();

            // The CRM primitive the old page lacked entirely: who does what next.
            $table->string('next_action')->nullable();
            $table->date('next_action_due')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'case_no']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'owner_user_id']);
            $table->index(['tenant_id', 'next_action_due']);
        });

        // Which insurers we are shopping, and where each one stands.
        Schema::create('support_case_insurers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('support_case_id')->constrained('support_cases')->cascadeOnDelete();
            $table->foreignId('carrier_id')->constrained('carriers')->cascadeOnDelete();
            // pending | asked | quoted | declined | no_response
            $table->string('state', 16)->default('pending');
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['support_case_id', 'carrier_id']);
        });

        // One chronological feed: notes, status changes, mail, handoff.
        // Replaces the four separate arrays the Vue component kept.
        Schema::create('support_case_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('support_case_id')->constrained('support_cases')->cascadeOnDelete();
            // created|assigned|status_changed|note|email_sent|email_received|pdf_forwarded|converted
            $table->string('type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['support_case_id', 'created_at']);
        });

        // Replace the FK-less placeholder string on mail_threads with a real
        // relation. The old column was indexed but pointed at a table that did
        // not exist (see create_mail_tables.php:26).
        Schema::table('mail_threads', function (Blueprint $table): void {
            $table->foreignId('support_case_id')->nullable()->after('case_id')
                ->constrained('support_cases')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mail_threads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('support_case_id');
        });
        Schema::dropIfExists('support_case_events');
        Schema::dropIfExists('support_case_insurers');
        Schema::dropIfExists('support_cases');
    }
};
