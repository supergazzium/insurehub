<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen policy_events.type from varchar(32) to varchar(48). The merged
 * endorsement type `endorsement.premium_coverage_change` (35 chars) overflows
 * the old 32-char column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_events', function (Blueprint $table): void {
            $table->string('type', 48)->change();
        });
    }

    public function down(): void
    {
        Schema::table('policy_events', function (Blueprint $table): void {
            $table->string('type', 32)->change();
        });
    }
};
