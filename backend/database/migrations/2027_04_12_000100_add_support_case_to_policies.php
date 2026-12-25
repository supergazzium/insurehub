<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Back-reference from a policy to the support case it was drafted from.
 *
 * support_cases.converted_policy_id already links case → policy. This adds
 * the reverse link so the policy draft can show "จากเคส CASE-xxxx" and open
 * the case in a new tab — the case-manager and the intern finishing the
 * draft are different people, so the draft must point back to the case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table): void {
            $table->foreignId('support_case_id')
                ->nullable()
                ->after('writing_agent_id')
                ->constrained('support_cases')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('support_case_id');
        });
    }
};
