<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\SupportCase;
use App\Services\Mail\ZohoMailClient;
use App\Services\Support\SupportCaseMailService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Poll Zoho Mail for inbound replies and persist them.
 *
 * Looks for messages addressed to `no-reply+T-xxx@<tenant_domain>` (the
 * plus-address Reply-To we set on outbound mail). The thread id is
 * extracted from the alias and used to associate the inbound message with
 * the right `mail_threads` row.
 *
 * Attachments on a reply are downloaded and stored on the `local` disk
 * (Phase 1 of docs/support-case-spec.md). The insurer's quotation PDF is the
 * deliverable of the support-case flow, so losing it is not acceptable.
 *
 * Scheduled to run every minute via routes/console.php.
 */
class PollZohoMail extends Command
{
    protected $signature = 'mail:poll {--window=10 : Minutes of history to scan}';

    protected $description = 'Poll Zoho Mail for inbound replies and persist them as mail_messages.';

    private const LAST_RUN_CACHE_KEY = 'zoho.mail.poll.last_run';

    public function handle(): int
    {
        if (! ZohoMailClient::isConfigured()) {
            $this->warn('Zoho is not configured (ZOHO_* env vars missing). Skipping poll.');
            return self::SUCCESS;
        }
        $zoho = app(ZohoMailClient::class);

        $windowMinutes = (int) ($this->option('window') ?? config('services.zoho.poll_window_minutes', 10));
        $cutoff = Cache::get(self::LAST_RUN_CACHE_KEY)
            ?? now()->subMinutes($windowMinutes)->toIso8601String();
        $cutoffCarbon = Carbon::parse($cutoff);

        try {
            $messages = $zoho->searchMessages($cutoffCarbon);
        } catch (RuntimeException $e) {
            $this->error('Zoho fetch failed: '.$e->getMessage());
            Log::error('PollZohoMail fetch failed', ['err' => $e->getMessage()]);
            return self::FAILURE;
        }

        if ($messages === []) {
            $this->info('No new messages since '.$cutoffCarbon->toIso8601String());
            Cache::put(self::LAST_RUN_CACHE_KEY, now()->toIso8601String(), 86400);
            return self::SUCCESS;
        }

        $persisted = 0;
        $skipped = 0;
        foreach ($messages as $message) {
            $persistedNow = $this->ingestMessage($zoho, $message);
            if ($persistedNow) {
                $persisted++;
            } else {
                $skipped++;
            }
        }

        $this->info("Polled {$cutoffCarbon->toIso8601String()} — persisted={$persisted} skipped={$skipped}");
        Cache::put(self::LAST_RUN_CACHE_KEY, now()->toIso8601String(), 86400);
        return self::SUCCESS;
    }

    /**
     * @param  array<string,mixed>  $summary  one entry from Zoho's search response
     */
    private function ingestMessage(ZohoMailClient $zoho, array $summary): bool
    {
        $messageId = (string) ($summary['messageId'] ?? '');
        if ($messageId === '') {
            return false;
        }

        // Dedupe: we may see the same message in successive polls.
        if (MailMessage::query()->where('zoho_message_id', $messageId)->exists()) {
            return false;
        }

        $thread = $this->matchThread($summary);
        if ($thread === null) {
            // Not a tracked reply — ignore.
            return false;
        }

        $content = '';
        $mailFormat = 'html';
        try {
            $full = $zoho->fetchMessage($messageId);
            $content = (string) ($full['content'] ?? '');
            $mailFormat = (string) ($full['mailFormat'] ?? 'html');
        } catch (RuntimeException $e) {
            Log::warning('Could not fetch full body — persisting summary only', [
                'messageId' => $messageId,
                'err' => $e->getMessage(),
            ]);
        }

        // Zoho hands us the folder id and an attachment flag in the list
        // response; both are needed to pull attachments down afterwards.
        $folderId = (string) ($summary['folderId'] ?? '');
        $hasAttachment = (string) ($summary['hasAttachment'] ?? '0') === '1';

        $mailMessage = MailMessage::create([
            'tenant_id' => $thread->tenant_id,
            'mail_thread_id' => $thread->id,
            'direction' => 'inbound',
            'zoho_message_id' => $messageId,
            'zoho_folder_id' => $folderId !== '' ? $folderId : null,
            'has_attachment' => $hasAttachment,
            'from_address' => (string) ($summary['fromAddress'] ?? ''),
            'from_name' => (string) ($summary['sender'] ?? '') ?: null,
            'to_addresses' => (string) ($summary['toAddress'] ?? ''),
            'cc_addresses' => (string) ($summary['ccAddress'] ?? '') ?: null,
            'subject' => (string) ($summary['subject'] ?? ''),
            'mail_format' => $mailFormat,
            'content' => $content,
            'status' => 'received',
            'received_at' => isset($summary['receivedTime'])
                ? Carbon::createFromTimestampMs((int) $summary['receivedTime'])
                : now(),
            'zoho_payload' => $summary,
        ]);

        if ($hasAttachment && $folderId !== '') {
            // Never let an attachment problem lose the message itself — the
            // body is already committed above.
            try {
                $this->ingestAttachments($zoho, $mailMessage, $folderId, $messageId);
            } catch (\Throwable $e) {
                Log::warning('Inbound attachment ingest failed', [
                    'messageId' => $messageId,
                    'err' => $e->getMessage(),
                ]);
            }
        }

        $thread->update(['last_message_at' => now()]);

        // Fold the reply into its support case (insurer state + timeline +
        // status nudge). Attachments are already stored above, so the service
        // can tell a quotation from a bare reply. Never let this lose the
        // message — it is already committed.
        if ($thread->support_case_id !== null) {
            try {
                app(SupportCaseMailService::class)->ingestReply($mailMessage->fresh() ?? $mailMessage);
            } catch (\Throwable $e) {
                Log::warning('Support-case reply ingest failed', [
                    'messageId' => $messageId,
                    'supportCaseId' => $thread->support_case_id,
                    'err' => $e->getMessage(),
                ]);
            }
        }

        return true;
    }

    /**
     * Find the thread an inbound reply belongs to, in order of reliability.
     *
     * Carriers reply in inconsistent ways, and losing a quotation because the
     * reply couldn't be matched is the worst failure this module has. So we
     * try three signals rather than one:
     *
     *  1. the plus-alias in To/CC (`no-reply+T-xxx@`) — exact, set by us
     *  2. the `[#T-xxx]` tag in the subject — survives alias stripping, which
     *     some carrier mail systems and ticketing auto-responders do
     *  3. the CASE NUMBER in the subject (`CASE-2026-0001`) — the operator-
     *     visible identifier every template embeds via {{caseId}}. Matches a
     *     reply typed from scratch, or one whose tag was mangled. Only used
     *     when the case has exactly one open thread, so a multi-carrier case
     *     can never be attributed to the wrong carrier.
     *
     * @param  array<string,mixed>  $summary
     */
    private function matchThread(array $summary): ?MailThread
    {
        $toCc = (string) ($summary['toAddress'] ?? '').' '.(string) ($summary['ccAddress'] ?? '');
        $subject = (string) ($summary['subject'] ?? '');

        // 1 — plus-alias.
        $aliasPrefix = config('services.zoho.reply_alias_prefix', 'no-reply').'+';
        if (preg_match('/'.preg_quote($aliasPrefix, '/').'(T-[A-Za-z0-9-]+)@/', $toCc, $m) === 1) {
            $thread = MailThread::query()->where('thread_id', $m[1])->first();
            if ($thread !== null) {
                return $thread;
            }
            Log::info('Inbound mail references unknown thread', ['threadId' => $m[1]]);
        }

        // 2 — subject tag.
        if (preg_match('/\[#(T-[A-Za-z0-9-]+)\]/', $subject, $m) === 1) {
            $thread = MailThread::query()->where('thread_id', $m[1])->first();
            if ($thread !== null) {
                Log::info('Inbound mail matched by subject tag', ['threadId' => $m[1]]);

                return $thread;
            }
        }

        // 3 — case number. Deliberately last and deliberately strict.
        if (preg_match('/\b(CASE-\d{4}-\d{4})\b/i', $subject, $m) === 1) {
            $case = SupportCase::query()->where('case_no', strtoupper($m[1]))->first();
            if ($case !== null) {
                $threads = MailThread::query()
                    ->where('support_case_id', $case->id)
                    ->where('closed', false)
                    ->get();
                if ($threads->count() === 1) {
                    Log::info('Inbound mail matched by case number', [
                        'caseNo' => $m[1],
                        'threadId' => $threads->first()->thread_id,
                    ]);

                    return $threads->first();
                }
                // Ambiguous: several carriers on this case. Guessing could
                // attribute a quotation to the wrong insurer, so don't.
                Log::warning('Inbound mail matched a case but not a single thread', [
                    'caseNo' => $m[1],
                    'threadCount' => $threads->count(),
                ]);
            }
        }

        return null;
    }

    /**
     * Download every attachment on an inbound message and persist the bytes.
     *
     * Files land on the `local` disk under a tenant-segregated path, matching
     * the convention used for agent document uploads.
     */
    private function ingestAttachments(
        ZohoMailClient $zoho,
        MailMessage $message,
        string $folderId,
        string $messageId,
    ): void {
        $infos = $zoho->attachmentInfo($folderId, $messageId);
        if ($infos === []) {
            return;
        }

        foreach ($infos as $info) {
            try {
                $bytes = $zoho->downloadAttachment($folderId, $messageId, $info['attachmentId']);
            } catch (\Throwable $e) {
                // Record the attachment's existence even when the download
                // fails, so it is visible and can be retried, rather than
                // silently vanishing. downloaded_at stays null.
                MailAttachment::create([
                    'tenant_id' => $message->tenant_id,
                    'mail_message_id' => $message->id,
                    'direction' => 'inbound',
                    'attachment_name' => $info['attachmentName'],
                    'zoho_attachment_id' => $info['attachmentId'],
                    'size_bytes' => $info['attachmentSize'] ?: null,
                ]);
                Log::warning('Attachment download failed', [
                    'messageId' => $messageId,
                    'attachment' => $info['attachmentName'],
                    'err' => $e->getMessage(),
                ]);
                continue;
            }

            // Keep the original filename for display, but store under a
            // generated name so a hostile filename can't escape the directory.
            $safeName = $this->safeFilename($info['attachmentName']);
            $dir = "mail-attachments/{$message->tenant_id}/{$message->id}";
            $path = $dir.'/'.Str::random(24).'-'.$safeName;
            Storage::disk('local')->put($path, $bytes);

            MailAttachment::create([
                'tenant_id' => $message->tenant_id,
                'mail_message_id' => $message->id,
                'direction' => 'inbound',
                'attachment_name' => $info['attachmentName'],
                'zoho_attachment_id' => $info['attachmentId'],
                'disk' => 'local',
                'stored_path' => $path,
                'size_bytes' => strlen($bytes),
                'mime_type' => Storage::disk('local')->mimeType($path) ?: null,
                'downloaded_at' => now(),
            ]);

            $this->line("  ↳ saved attachment: {$info['attachmentName']}");
        }
    }

    /** Strip directory separators and control characters from a filename. */
    private function safeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $base) ?? 'file';
        return mb_substr(trim($base, '._') ?: 'file', 0, 120);
    }
}
