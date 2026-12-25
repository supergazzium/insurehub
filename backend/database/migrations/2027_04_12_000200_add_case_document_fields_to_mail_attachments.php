<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a file belong to a support case WITHOUT an email, and mark a subset as
 * "สำคัญ".
 *
 * Until now every mail_attachment reached a case only through
 * mail_message_id → thread → support_case_id. That is fine for quotation PDFs
 * that arrive by email, but an agent uploading a document on the ขอราคา form,
 * or an internal user attaching a reference file, has no email to hang it on.
 *
 * - support_case_id: a direct link, so an uploaded document (direction
 *   'upload') can belong to a case with mail_message_id = null.
 * - is_selected: the internal user's multi-file "สำคัญ" flag (the files that
 *   actually matter for this case), separate from the single
 *   support_cases.won_attachment_id chosen-quotation marker.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->foreignId('support_case_id')
                ->nullable()
                ->after('mail_message_id')
                ->constrained('support_cases')
                ->nullOnDelete();
            $table->boolean('is_selected')->default(false)->after('direction');
            $table->index(['support_case_id', 'is_selected']);
        });
    }

    public function down(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->dropIndex(['support_case_id', 'is_selected']);
            $table->dropConstrainedForeignId('support_case_id');
            $table->dropColumn('is_selected');
        });
    }
};
