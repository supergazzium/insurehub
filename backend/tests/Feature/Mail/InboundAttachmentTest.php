<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 1 of docs/support-case-spec.md — the poller must capture inbound
 * attachments. The insurer's quotation PDF is the deliverable of the
 * support-case flow, so dropping it is a data-loss bug, not a cosmetic one.
 */
class InboundAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private const PDF_BYTES = '%PDF-1.4 fake quotation bytes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'mail-'.uniqid()]);

        config()->set('services.zoho.region', 'com');
        config()->set('services.zoho.client_id', 'cid');
        config()->set('services.zoho.client_secret', 'secret');
        config()->set('services.zoho.refresh_token', 'refresh');
        config()->set('services.zoho.account_id', '12345678');
        config()->set('services.zoho.reply_alias_prefix', 'no-reply');

        // Skip the OAuth round-trip; the client reads this cache key directly.
        Cache::put('zoho.mail.access_token', 'test-token', 600);

        Storage::fake('local');
    }

    private function makeThread(string $threadId = 'T-abc123'): MailThread
    {
        return MailThread::query()->create([
            'tenant_id' => $this->tenant->id,
            'thread_id' => $threadId,
            'subject' => 'ขอใบเสนอราคา',
            'reply_to_address' => "no-reply+{$threadId}@insurehub.co.th",
            'from_address' => 'ops@insurehub.co.th',
        ]);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function summary(array $overrides = []): array
    {
        return array_merge([
            'messageId' => '1709876190693100009',
            'folderId' => '9000000002014',
            'hasAttachment' => '1',
            'subject' => 'RE: ขอใบเสนอราคา',
            'fromAddress' => 'underwriter@aia.co.th',
            'sender' => 'AIA Underwriting',
            'toAddress' => 'no-reply+T-abc123@insurehub.co.th',
            'ccAddress' => 'Not Provided',
            // Must be inside the poll window — searchMessages() filters on
            // receivedTime >= cutoff, so a fixed past timestamp is discarded.
            'receivedTime' => (string) (now()->getTimestamp() * 1000),
        ], $overrides);
    }

    /** Stub the four Zoho endpoints the poller touches. */
    private function fakeZoho(array $summaries, array $attachmentInfo, string $bytes = self::PDF_BYTES): void
    {
        Http::fake([
            '*/messages/view*' => Http::response(['data' => $summaries]),
            '*/content*' => Http::response(['data' => ['content' => '<p>แนบใบเสนอราคาค่ะ</p>', 'mailFormat' => 'html']]),
            '*/attachmentinfo*' => Http::response(['data' => $attachmentInfo]),
            '*/attachments/*' => Http::response($bytes, 200, ['Content-Type' => 'application/pdf']),
        ]);
    }

    public function test_inbound_pdf_attachment_is_downloaded_and_stored(): void
    {
        $this->makeThread();
        $this->fakeZoho(
            [$this->summary()],
            [['attachmentId' => '777', 'attachmentName' => 'quotation-AIA.pdf', 'attachmentSize' => 29]],
        );

        $this->artisan('mail:poll')->assertSuccessful();

        $message = MailMessage::query()->where('zoho_message_id', '1709876190693100009')->firstOrFail();
        $this->assertSame('9000000002014', $message->zoho_folder_id, 'folderId must be retained — the attachment endpoints need it');
        $this->assertTrue($message->has_attachment);

        $attachment = MailAttachment::query()->where('mail_message_id', $message->id)->firstOrFail();
        $this->assertSame('inbound', $attachment->direction);
        $this->assertSame('quotation-AIA.pdf', $attachment->attachment_name);
        $this->assertSame('777', $attachment->zoho_attachment_id);
        $this->assertNotNull($attachment->downloaded_at);
        $this->assertSame(strlen(self::PDF_BYTES), $attachment->size_bytes);

        // The bytes themselves — the whole point of Phase 1.
        Storage::disk('local')->assertExists($attachment->stored_path);
        $this->assertSame(self::PDF_BYTES, Storage::disk('local')->get($attachment->stored_path));

        // Tenant-segregated path, matching the agent-upload convention.
        $this->assertStringStartsWith("mail-attachments/{$this->tenant->id}/{$message->id}/", $attachment->stored_path);
    }

    public function test_messages_without_attachments_are_not_probed(): void
    {
        $this->makeThread();
        $this->fakeZoho([$this->summary(['hasAttachment' => '0'])], []);

        $this->artisan('mail:poll')->assertSuccessful();

        $message = MailMessage::query()->firstOrFail();
        $this->assertFalse($message->has_attachment);
        $this->assertSame(0, MailAttachment::query()->count());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'attachmentinfo'));
    }

    public function test_a_failed_download_still_records_the_attachment(): void
    {
        $this->makeThread();
        Http::fake([
            '*/messages/view*' => Http::response(['data' => [$this->summary()]]),
            '*/content*' => Http::response(['data' => ['content' => 'x', 'mailFormat' => 'html']]),
            '*/attachmentinfo*' => Http::response(['data' => [
                ['attachmentId' => '777', 'attachmentName' => 'quotation-AIA.pdf', 'attachmentSize' => 29],
            ]]),
            '*/attachments/*' => Http::response('nope', 500),
        ]);

        $this->artisan('mail:poll')->assertSuccessful();

        // The message must survive, and the attachment must be visible as
        // un-downloaded rather than silently absent.
        $this->assertSame(1, MailMessage::query()->count());
        $attachment = MailAttachment::query()->firstOrFail();
        $this->assertNull($attachment->downloaded_at);
        $this->assertNull($attachment->stored_path);
        $this->assertSame('quotation-AIA.pdf', $attachment->attachment_name);
    }

    public function test_hostile_filename_cannot_escape_the_directory(): void
    {
        $this->makeThread();
        $this->fakeZoho(
            [$this->summary()],
            [['attachmentId' => '777', 'attachmentName' => '../../../../etc/passwd', 'attachmentSize' => 10]],
        );

        $this->artisan('mail:poll')->assertSuccessful();

        $attachment = MailAttachment::query()->firstOrFail();
        // Original name kept for display…
        $this->assertSame('../../../../etc/passwd', $attachment->attachment_name);
        // …but the stored path must stay inside the tenant directory.
        $this->assertStringNotContainsString('..', $attachment->stored_path);
        $this->assertStringStartsWith('mail-attachments/', $attachment->stored_path);
    }

    public function test_attachment_failure_does_not_lose_the_reply_body(): void
    {
        $this->makeThread();
        Http::fake([
            '*/messages/view*' => Http::response(['data' => [$this->summary()]]),
            '*/content*' => Http::response(['data' => ['content' => '<p>เนื้อหาสำคัญ</p>', 'mailFormat' => 'html']]),
            // attachmentinfo itself blows up — the body must still persist.
            '*/attachmentinfo*' => Http::response('boom', 500),
        ]);

        $this->artisan('mail:poll')->assertSuccessful();

        $message = MailMessage::query()->firstOrFail();
        $this->assertStringContainsString('เนื้อหาสำคัญ', $message->content);
        $this->assertSame(0, MailAttachment::query()->count());
    }
}
