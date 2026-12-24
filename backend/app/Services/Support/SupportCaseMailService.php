<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Services\Mail\ZohoMailClient;
use App\Support\SupportCaseStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Case-scoped mail: ask insurers for a quotation, and forward the PDF they
 * send back. Phase 4 of docs/support-case-spec.md.
 *
 * MailController stays the generic Zoho bridge; this service owns the
 * case-specific parts — one thread per (case, insurer), state bookkeeping on
 * support_case_insurers, timeline events, and the status nudges that follow
 * from sending or receiving.
 *
 * Forwarding is a pass-through: the insurer's PDF is re-uploaded to Zoho
 * byte-for-byte and never regenerated or rebranded.
 */
class SupportCaseMailService
{
    public function __construct(
        private readonly SupportCaseService $cases,
    ) {}

    private function zoho(): ZohoMailClient
    {
        if (! ZohoMailClient::isConfigured()) {
            throw new RuntimeException('Zoho Mail is not configured — set ZOHO_* env vars.');
        }

        return app(ZohoMailClient::class);
    }

    /**
     * Email one insurer asking for a quotation.
     *
     * @param  list<array{storeName: string, attachmentName: string, attachmentPath: string}>  $attachments
     */
    public function requestQuote(
        SupportCase $case,
        SupportCaseInsurer $insurer,
        string $to,
        string $cc,
        string $subject,
        string $body,
        array $attachments,
        ?int $userId,
        ?\DateTimeInterface $sendAt = null,
    ): MailMessage {
        // One thread per (case, insurer) so replies land against the right
        // insurer rather than a single shared case thread.
        $threadId = 'T-'.strtolower(Str::random(10));
        // The subject carries BOTH identifiers so a reply stays matchable:
        //  - the case number, which operators recognise and templates embed
        //    via {{caseId}} — re-appended here in case a template was edited
        //    to drop it, since matching must not depend on template content
        //  - the thread tag, which pins the reply to this exact carrier
        $trackedSubject = $this->withCaseNo($subject, (string) $case->case_no).' [#'.$threadId.']';
        $replyTo = $this->makeReplyTo($threadId);
        $from = $this->defaultFrom();

        $payload = [
            'fromAddress' => $from,
            'toAddress' => $to,
            'ccAddress' => $cc !== '' ? $cc : null,
            'subject' => $trackedSubject,
            'content' => $body,
            'mailFormat' => 'html',
            'replyTo' => $replyTo,
            'attachments' => $attachments,
        ];
        if ($sendAt !== null) {
            // Zoho wants MM/dd/yyyy HH:mm:ss in UTC; scheduleType 6 is set by
            // the client's scheduleMessage().
            $payload['scheduleTime'] = \Illuminate\Support\Carbon::instance(
                \Illuminate\Support\Carbon::parse($sendAt->format('c'))
            )->utc()->format('m/d/Y H:i:s');
        }

        $thread = DB::transaction(fn (): MailThread => MailThread::create([
            'tenant_id' => $case->tenant_id,
            'thread_id' => $threadId,
            'support_case_id' => $case->id,
            'case_id' => $case->case_no,
            'carrier_id' => $insurer->carrier_id,
            'customer_id' => $case->customer_id,
            'subject' => $trackedSubject,
            'reply_to_address' => $replyTo,
            'from_address' => $from,
            'opened_by_user_id' => $userId,
            'first_message_at' => now(),
            'last_message_at' => now(),
        ]));

        try {
            $zoho = $this->zoho();
            $data = $sendAt !== null
                ? $zoho->scheduleMessage($payload)
                : $zoho->sendMessage($payload);
        } catch (RuntimeException $e) {
            // Record the failure against the thread so it is visible instead of
            // disappearing, then let the caller surface the error.
            $this->persistOutbound($case, $thread, $payload, null, 'failed', $e->getMessage(), $userId);
            $this->cases->recordEvent($case, 'email_sent', $userId, 'ส่งอีเมลไม่สำเร็จ: '.$e->getMessage(), [
                'carrier_id' => $insurer->carrier_id,
                'thread_id' => $threadId,
                'failed' => true,
            ]);
            throw $e;
        }

        $message = $this->persistOutbound(
            $case,
            $thread,
            $payload,
            (string) ($data['messageId'] ?? '') ?: null,
            $sendAt !== null ? 'scheduled' : 'sent',
            null,
            $userId,
            isset($data['scheduledMailId']) ? (string) $data['scheduledMailId'] : null,
        );

        $this->linkAttachments($case, $message, $attachments);

        // Snapshot BEFORE the update: a first ask is not a chase.
        $wasAlreadyAsked = (string) $insurer->state === 'asked' && $insurer->asked_at !== null;
        // A scheduled mail has NOT gone out yet, so the insurer must not be
        // marked asked and the case must not advance — that happens when Zoho
        // actually delivers it.
        $isScheduled = $sendAt !== null;
        $daysWaited = $insurer->asked_at !== null
            ? (int) $insurer->asked_at->copy()->startOfDay()->diffInDays(now()->startOfDay())
            : null;

        if (! $isScheduled) {
            $insurer->update([
                'state' => 'asked',
                'asked_at' => now(),
            ]);
        }

        $this->cases->recordEvent($case, $isScheduled ? 'email_scheduled' : 'email_sent', $userId, $subject, [
            'carrier_id' => $insurer->carrier_id,
            'carrier_code' => $insurer->carrier?->code,
            'thread_id' => $threadId,
            'to' => $to,
            'mail_message_id' => $message->id,
            'scheduled_for' => $sendAt?->format('c'),
        ]);

        if ($isScheduled) {
            // Nothing has been asked yet — leave the pipeline where it is.
            return $message;
        }

        // First ask moves the case into "requesting" — the natural reading of
        // "we have started shopping". Guarded by the state machine, so an
        // already-advanced case is left alone.
        if (SupportCaseStatus::canTransition((string) $case->status, SupportCaseStatus::REQUESTING)) {
            $this->cases->transition(
                $case,
                SupportCaseStatus::REQUESTING,
                $userId,
                'ส่งอีเมลขอใบเสนอราคาถึงบริษัทประกันแล้ว',
            );
        } elseif ((string) $case->status === SupportCaseStatus::REQUESTING && $wasAlreadyAsked) {
            // Re-sending to an insurer we already asked IS a chase — log it so
            // "ทวง N ครั้ง" counts email alongside phone/LINE. recordChase also
            // restarts the follow-up clock.
            $this->cases->recordChase(
                $case,
                'insurer',
                'email',
                'ส่งอีเมลติดตามซ้ำ: '.$subject,
                (int) $insurer->carrier_id,
                $userId,
                $daysWaited,
            );
        }

        return $message;
    }

    /**
     * Forward an insurer's quotation PDF onward, unchanged.
     *
     * The stored bytes are re-uploaded to Zoho as-is: we never regenerate or
     * rebrand the insurer's document.
     *
     * @param  list<int>  $attachmentIds  mail_attachments ids to forward
     */
    public function forwardQuote(
        SupportCase $case,
        string $to,
        string $cc,
        string $subject,
        string $body,
        array $attachmentIds,
        ?int $userId,
    ): MailMessage {
        $stored = MailAttachment::query()
            ->where('tenant_id', $case->tenant_id)
            ->whereIn('id', $attachmentIds)
            ->whereNotNull('stored_path')
            ->get();

        if ($stored->count() !== count($attachmentIds)) {
            throw new RuntimeException('ไม่พบไฟล์แนบที่เลือก หรือไฟล์ยังดาวน์โหลดไม่สำเร็จ');
        }

        // Re-upload each stored file to Zoho to obtain fresh send handles.
        $zoho = $this->zoho();
        $refs = [];
        foreach ($stored as $att) {
            $disk = Storage::disk($att->disk ?? 'local');
            if (! $disk->exists((string) $att->stored_path)) {
                throw new RuntimeException('ไฟล์ '.$att->attachment_name.' หายไปจากที่จัดเก็บ');
            }
            $stream = $disk->readStream((string) $att->stored_path);
            if ($stream === false || $stream === null) {
                throw new RuntimeException('เปิดไฟล์ '.$att->attachment_name.' ไม่ได้');
            }
            try {
                $refs[] = $zoho->uploadAttachment(
                    filename: (string) $att->attachment_name,
                    stream: $stream,
                    contentType: $att->mime_type,
                );
            } finally {
                fclose($stream);
            }
        }

        $threadId = 'T-'.strtolower(Str::random(10));
        $replyTo = $this->makeReplyTo($threadId);
        $from = $this->defaultFrom();
        $payload = [
            'fromAddress' => $from,
            'toAddress' => $to,
            'ccAddress' => $cc !== '' ? $cc : null,
            'subject' => $this->withCaseNo($subject, (string) $case->case_no).' [#'.$threadId.']',
            'content' => $body,
            'mailFormat' => 'html',
            'replyTo' => $replyTo,
            'attachments' => $refs,
        ];

        $thread = MailThread::create([
            'tenant_id' => $case->tenant_id,
            'thread_id' => $threadId,
            'support_case_id' => $case->id,
            'case_id' => $case->case_no,
            'customer_id' => $case->customer_id,
            'subject' => $payload['subject'],
            'reply_to_address' => $replyTo,
            'from_address' => $from,
            'opened_by_user_id' => $userId,
            'first_message_at' => now(),
            'last_message_at' => now(),
        ]);

        try {
            $data = $zoho->sendMessage($payload);
        } catch (RuntimeException $e) {
            $this->persistOutbound($case, $thread, $payload, null, 'failed', $e->getMessage(), $userId);
            throw $e;
        }

        $message = $this->persistOutbound(
            $case,
            $thread,
            $payload,
            (string) ($data['messageId'] ?? '') ?: null,
            'sent',
            null,
            $userId,
        );

        $this->cases->recordEvent($case, 'pdf_forwarded', $userId, $subject, [
            'to' => $to,
            'attachment_ids' => $stored->pluck('id')->all(),
            'attachment_names' => $stored->pluck('attachment_name')->all(),
            'mail_message_id' => $message->id,
        ]);

        if (SupportCaseStatus::canTransition((string) $case->status, SupportCaseStatus::SENT_TO_AGENT)) {
            $this->cases->transition(
                $case,
                SupportCaseStatus::SENT_TO_AGENT,
                $userId,
                'ส่งใบเสนอราคาให้ตัวแทน/ลูกค้าแล้ว',
            );
        }

        return $message;
    }

    /**
     * Re-upload a stored file to Zoho and return fresh send handles.
     *
     * Zoho handles are per-upload, so re-attaching an existing case file means
     * pushing its bytes again. Pass-through: the file is never modified.
     *
     * @return array{storeName: string, attachmentName: string, attachmentPath: string}
     */
    public function reuploadStoredFile(MailAttachment $attachment): array
    {
        $disk = Storage::disk($attachment->disk ?? 'local');
        $path = (string) $attachment->stored_path;
        if ($path === '' || ! $disk->exists($path)) {
            throw new RuntimeException('ไฟล์ '.$attachment->attachment_name.' หายไปจากที่จัดเก็บ');
        }
        $stream = $disk->readStream($path);
        if ($stream === false || $stream === null) {
            throw new RuntimeException('เปิดไฟล์ '.$attachment->attachment_name.' ไม่ได้');
        }
        try {
            return $this->zoho()->uploadAttachment(
                filename: (string) $attachment->attachment_name,
                stream: $stream,
                contentType: $attachment->mime_type,
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * Fold inbound replies polled from Zoho into their case: mark the insurer
     * as having quoted and write a timeline entry.
     *
     * Called after PollZohoMail persists messages. Idempotent per message —
     * an event is only written once.
     */
    public function ingestReply(MailMessage $message): void
    {
        $thread = $message->thread;
        if ($thread === null || $thread->support_case_id === null) {
            return;
        }
        $case = SupportCase::query()->find($thread->support_case_id);
        if ($case === null) {
            return;
        }

        $hasPdf = $message->attachments()
            ->where('direction', 'inbound')
            ->whereNotNull('downloaded_at')
            ->exists();

        if ($thread->carrier_id !== null) {
            $insurer = SupportCaseInsurer::query()
                ->where('support_case_id', $case->id)
                ->where('carrier_id', $thread->carrier_id)
                ->first();
            if ($insurer !== null) {
                $insurer->update([
                    // A reply carrying a document is a quotation; a bare reply
                    // is just contact, so don't overclaim.
                    'state' => $hasPdf ? 'quoted' : $insurer->state,
                    'replied_at' => $message->received_at ?? now(),
                ]);
            }
        }

        $this->cases->recordEvent($case, 'email_received', null, $message->subject, [
            'carrier_id' => $thread->carrier_id,
            'thread_id' => $thread->thread_id,
            'from' => $message->from_address,
            'mail_message_id' => $message->id,
            'has_pdf' => $hasPdf,
        ]);

        // Only a reply that actually brings a document counts as "quotes
        // received" — otherwise the queue would advance on an auto-reply.
        if ($hasPdf && SupportCaseStatus::canTransition((string) $case->status, SupportCaseStatus::QUOTES_RECEIVED)) {
            $this->cases->transition(
                $case,
                SupportCaseStatus::QUOTES_RECEIVED,
                null,
                'ได้รับใบเสนอราคาจากบริษัทประกัน',
            );
        }
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** @param array<string,mixed> $payload */
    private function persistOutbound(
        SupportCase $case,
        MailThread $thread,
        array $payload,
        ?string $messageId,
        string $status,
        ?string $error,
        ?int $userId,
        ?string $scheduledMailId = null,
    ): MailMessage {
        return MailMessage::create([
            'tenant_id' => $case->tenant_id,
            'mail_thread_id' => $thread->id,
            'direction' => 'outbound',
            'zoho_message_id' => $messageId,
            'from_address' => $payload['fromAddress'],
            'to_addresses' => $payload['toAddress'],
            'cc_addresses' => $payload['ccAddress'] ?? null,
            'reply_to' => $payload['replyTo'] ?? null,
            'subject' => $payload['subject'],
            'mail_format' => $payload['mailFormat'],
            'content' => $payload['content'],
            'status' => $status,
            'error' => $error,
            'zoho_scheduled_mail_id' => $scheduledMailId,
            'sent_at' => $status === 'sent' ? now() : null,
            'scheduled_for' => isset($payload['scheduleTime'])
                ? \Illuminate\Support\Carbon::createFromFormat('m/d/Y H:i:s', $payload['scheduleTime'], 'UTC')
                : null,
            'zoho_payload' => $payload,
            'sent_by_user_id' => $userId,
        ]);
    }

    /**
     * Attach the Zoho handles used on this send to the message row.
     *
     * @param  list<array{storeName: string, attachmentName: string, attachmentPath: string}>  $attachments
     */
    private function linkAttachments(SupportCase $case, MailMessage $message, array $attachments): void
    {
        foreach ($attachments as $a) {
            MailAttachment::query()
                ->where('tenant_id', $case->tenant_id)
                ->where('attachment_path', $a['attachmentPath'])
                ->whereNull('mail_message_id')
                ->update(['mail_message_id' => $message->id, 'direction' => 'outbound']);
        }
    }

    /**
     * Ensure the case number appears in the subject exactly once.
     *
     * Templates normally supply it via {{caseId}}, but a user-edited template
     * could drop it, and reply-matching must not silently depend on template
     * content the operator controls.
     */
    private function withCaseNo(string $subject, string $caseNo): string
    {
        if ($caseNo === '' || str_contains($subject, $caseNo)) {
            return $subject;
        }

        return $subject.' // '.$caseNo;
    }

    private function defaultFrom(): string
    {
        $cfg = config('services.zoho');

        return $cfg['from_name']
            ? "{$cfg['from_name']} <{$cfg['from_address']}>"
            : (string) $cfg['from_address'];
    }

    private function makeReplyTo(string $threadId): string
    {
        $cfg = config('services.zoho');
        $prefix = $cfg['reply_alias_prefix'] ?? 'no-reply';
        $domain = explode('@', (string) $cfg['from_address'])[1] ?? 'insurehub.co.th';

        return "{$prefix}+{$threadId}@{$domain}";
    }
}
