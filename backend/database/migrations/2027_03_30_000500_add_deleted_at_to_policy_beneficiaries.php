<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add soft-delete support to policy_beneficiaries.
 *
 * Same class of issue fixed for policy_riders (2027_03_30_000400): collapse
 * (policies:collapse-installments) soft-deletes duplicate member policies but
 * policy_beneficiaries had no deleted_at and was not in FOLLOW_SOFT_DELETE, so
 * each folded member's beneficiaries were left dangling on the soft-deleted
 * policy — 904 orphan PII rows on 551 policies in the migrated dataset.
 *
 * With deleted_at, member beneficiaries follow their policy (soft-deleted,
 * recoverable) and the PolicyBeneficiary SoftDeletes trait keeps every query
 * clean. Collapse additionally moves a member's beneficiaries to the keeper
 * when the keeper has none (3 streams), so no live policy is left blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_beneficiaries', function (Blueprint $table): void {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('policy_beneficiaries', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
    }
};
