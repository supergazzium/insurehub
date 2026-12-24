<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 of docs/support-case-spec.md — capture INBOUND attachments.
 *
 * Until now `mail_attachments` only tracked files we uploaded TO Zoho on the
 * way out (store_name / attachment_path are Zoho handles, not bytes we hold).
 * Inbound replies dropped their attachments entirely, which is fatal for the
 * support-case flow: the insurer's quotation PDF *is* the deliverable.
 *
 * Downloading an attachment needs the folder id as well as the message id:
 *   GET /api/accounts/{accountId}/folders/{folderId}/messages/{messageId}/attachmentinfo
 *   GET /api/accounts/{accountId}/folders/{folderId}/messages/{messageId}/attachments/{attachmentId}
 * Zoho already returns `folderId` and `hasAttachment` in the message-list
 * response the poller consumes — they were simply discarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $table): void {
            // Required by both attachment endpoints above.
            $table->string('zoho_folder_id', 64)->nullable()->after('zoho_message_id');
            // Lets the poller fetch attachment info only where one exists.
            $table->boolean('has_attachment')->default(false)->after('zoho_folder_id');
        });

        Schema::table('mail_attachments', function (Blueprint $table): void {
            // 'outbound' = uploaded by us to Zoho (store_name/attachment_path set).
            // 'inbound'  = downloaded from a reply and stored on our own disk.
            $table->string('direction', 8)->default('outbound')->after('mail_message_id');

            // Zoho's id for an attachment on a received message.
            $table->string('zoho_attachment_id', 128)->nullable()->after('attachment_path');

            // Where we persisted the bytes. Null for outbound rows, which only
            // ever held Zoho handles.
            $table->string('disk', 32)->nullable()->after('zoho_attachment_id');
            $table->string('stored_path')->nullable()->after('disk');

            // Set once the bytes are safely on disk, so a partial download is
            // distinguishable from a complete one.
            $table->timestamp('downloaded_at')->nullable()->after('stored_path');

            $table->index(['tenant_id', 'direction']);
        });

        // store_name / attachment_path are Zoho-outbound concepts. Inbound rows
        // have no such handles, so they must be nullable.
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->string('store_name')->nullable()->change();
            $table->string('attachment_path')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'direction']);
            $table->dropColumn([
                'direction',
                'zoho_attachment_id',
                'disk',
                'stored_path',
                'downloaded_at',
            ]);
        });

        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->dropColumn(['zoho_folder_id', 'has_attachment']);
        });
    }
};
