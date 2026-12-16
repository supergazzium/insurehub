<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * agents.level default was 'l5' (ผู้บริหารระดับสูง — the TOP tier), which is the
 * wrong default: an agent with no assigned rank should start at L1 (เริ่มต้น,
 * the entry tier), not the top. Change the column default to 'l1' and correct
 * existing rows that still hold the old 'l5' default (no rank_id).
 *
 * Raw ALTER (not Blueprint ->change(), which needs doctrine/dbal that this
 * install doesn't have).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE agents MODIFY level VARCHAR(4) NOT NULL DEFAULT 'l1'");
        }

        DB::table('agents')
            ->where('level', 'l5')
            ->whereNull('rank_id')
            ->update(['level' => 'l1']);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE agents MODIFY level VARCHAR(4) NOT NULL DEFAULT 'l5'");
        }
    }
};
