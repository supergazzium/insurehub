<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery evidence on a reward request.
 *
 * Spec §03 gives staff "บันทึกการส่งมอบและเลขติดตาม" and §02 promises the agent
 * "พร้อมข้อมูลจัดส่งเมื่อส่งแล้ว". Until now a delivery recorded only a
 * tracking number, which is fine for a courier but not for the common cases:
 * handing a prize over in person, transferring cash, or posting something with
 * no trackable number. Those deliveries had nowhere to put the evidence.
 *
 * Adds the three things a handover actually needs:
 *   • how it was delivered (courier / in person / transfer / other)
 *   • a free-text note — who received it, which branch, any condition
 *   • a photo or receipt, stored on the local disk like policy_documents
 *
 * The file itself is referenced by path, not stored in the row. Reward
 * evidence is proof of a payout, so the column is nullable but the file is
 * never deleted when a request changes status — see the controller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_redemptions', function (Blueprint $table): void {
            // courier | in_person | transfer | other
            $table->string('delivery_method', 16)->nullable()->after('tracking_no');
            $table->string('delivery_note', 500)->nullable()->after('delivery_method');
            // Relative path on the `local` disk, same convention as
            // policy_documents.file_path.
            $table->string('proof_file_path', 255)->nullable()->after('delivery_note');
            $table->string('proof_file_name', 255)->nullable()->after('proof_file_path');
            $table->timestamp('proof_uploaded_at')->nullable()->after('proof_file_name');
            $table->foreignId('proof_uploaded_by_user_id')->nullable()
                ->after('proof_uploaded_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_redemptions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('proof_uploaded_by_user_id');
            $table->dropColumn([
                'delivery_method',
                'delivery_note',
                'proof_file_path',
                'proof_file_name',
                'proof_uploaded_at',
            ]);
        });
    }
};
