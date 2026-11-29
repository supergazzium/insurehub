<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add soft-delete support to policy_riders.
 *
 * Collapse (policies:collapse-installments) soft-deletes duplicate member
 * policies but previously had no way to remove the riders those members carried
 * — policy_riders had no deleted_at, so the FOLLOW_SOFT_DELETE path skipped it
 * and the member riders were left dangling on soft-deleted policies (884 orphan
 * rows / ~฿1.57M of phantom premium on the migrated dataset). With a deleted_at
 * column, member riders follow their policy like policy_rebates/policy_installments
 * do, and the PolicyRider model's SoftDeletes trait keeps every query clean.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_riders', function (Blueprint $table): void {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('policy_riders', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
    }
};
