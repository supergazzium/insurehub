<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add a pending/settled concept to policy_payments.
 *
 * Until now a non-voided row was implicitly "paid" — the only lifecycle state
 * was voiding. A สลักหลัง (เพิ่ม/ลดเบี้ย) now creates a payment that is a
 * "ยอดรอเก็บ / รอคืน" (pending) until the operator records the actual
 * collection/refund with evidence.
 *
 *   settled_at IS NULL  → pending (รอเก็บ / รอคืน)
 *   settled_at set      → จ่าย/คืนแล้ว (money actually moved)
 *
 * Every EXISTING payment is money that already moved, so backfill
 * settled_at = created_at for all current rows. Only newly-created endorsement
 * payments will start pending; normal payment recording keeps setting
 * settled_at immediately (see PolicyPaymentService). settled_by_user_id records
 * who confirmed the collection/refund.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_payments', function (Blueprint $table): void {
            $table->timestamp('settled_at')->nullable()->after('voided_at');
            $table->foreignId('settled_by_user_id')->nullable()->after('settled_at')
                ->constrained('users')->nullOnDelete();
        });

        // Every pre-existing payment already represents money that moved.
        DB::table('policy_payments')->whereNull('settled_at')->update([
            'settled_at' => DB::raw('created_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('policy_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('settled_by_user_id');
            $table->dropColumn('settled_at');
        });
    }
};
