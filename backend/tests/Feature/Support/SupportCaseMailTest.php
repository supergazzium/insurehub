<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Carrier;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Support\SupportCaseMailService;
use App\Support\SupportCaseStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 4 of docs/support-case-spec.md — case mail.
 *
 * The behaviour that matters most here is the forward being a byte-for-byte
 * pass-through: the insurer writes the quotation PDF, we only move it.
 */
class SupportCaseMailTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private const PDF_BYTES = '%PDF-1.4 insurer quotation';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'scm-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        $this->user = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'เจ้าหน้าที่',
            'email' => 'staff-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'sales_support',
            'role_id' => Role::query()->where('key', 'sales_support')->value('id'),
        ]);
        Sanctum::actingAs($this->user);

        config()->set('services.zoho.region', 'com');
        config()->set('services.zoho.client_id', 'cid');
        config()->set('services.zoho.client_secret', 'secret');
        config()->set('services.zoho.refresh_token', 'refresh');
        config()->set('services.zoho.account_id', '12345678');
        config()->set('services.zoho.from_address', 'ops@insurehub.co.th');
        config()->set('services.zoho.from_name', 'InsureHub');
        config()->set('services.zoho.reply_alias_prefix', 'no-reply');
        Cache::put('zoho.mail.access_token', 'test-token', 600);
        Storage::fake('local');
    }

    private function carrier(string $code): Carrier
    {
        return Carrier::query()->create([
            'tenant_id' => $this->tenant->id, 'code' => $code, 'name' => $code.' Life',
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function makeCase(array $overrides = []): SupportCase
    {
        return SupportCase::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'case_no' => 'CASE-2026-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            'customer_name' => 'ภัทรา จันทร์เพ็ญ',
            'product_note' => 'ประกันชีวิต',
            'status' => SupportCaseStatus::NEW,
            'status_changed_at' => now(),
        ], $overrides));
    }

    private function makeInsurer(SupportCase $case, Carrier $carrier): SupportCaseInsurer
    {
        return SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $carrier->id,
            'state' => 'pending',
        ]);
    }

    private function fakeSendOk(): void
    {
        Http::fake([
            '*/messages/attachment*' => Http::response(['data' => [
                'storeName' => 'store-1', 'attachmentName' => 'quotation.pdf', 'attachmentPath' => 'path-1',
            ]]),
            '*/messages*' => Http::response(['data' => ['messageId' => 'msg-123']]),
        ]);
    }

    // ── Requesting a quote ───────────────────────────────────────────────

    public function test_requesting_a_quote_sends_mail_and_advances_the_case(): void
    {
        $this->fakeSendOk();
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $this->postJson("/api/v1/support-cases/{$case->id}/insurers/{$insurer->id}/request-quote", [
            'to' => 'uw@aia.co.th',
            'subject' => 'ขอใบเสนอราคา',
            'body' => '<p>รบกวนเสนอราคาค่ะ</p>',
        ])->assertOk()->assertJsonPath('data.status', SupportCaseStatus::REQUESTING);

        // Thread is per (case, insurer) so replies route back correctly.
        $thread = MailThread::query()->firstOrFail();
        $this->assertSame($case->id, $thread->support_case_id);
        $this->assertSame($insurer->carrier_id, $thread->carrier_id);
        $this->assertStringContainsString('[#'.$thread->thread_id.']', (string) $thread->subject);
        $this->assertStringContainsString('no-reply+'.$thread->thread_id.'@', (string) $thread->reply_to_address);

        $this->assertSame('asked', $insurer->refresh()->state);
        $this->assertNotNull($insurer->asked_at);

        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id, 'type' => 'email_sent',
        ]);
    }

    public function test_a_send_failure_is_surfaced_and_recorded(): void
    {
        Http::fake(['*' => Http::response('upstream down', 500)]);
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $this->postJson("/api/v1/support-cases/{$case->id}/insurers/{$insurer->id}/request-quote", [
            'to' => 'uw@aia.co.th', 'subject' => 'ขอใบเสนอราคา', 'body' => 'x',
        ])->assertStatus(422);

        // The attempt must be visible, and the case must NOT claim progress.
        $this->assertDatabaseHas('mail_messages', ['status' => 'failed']);
        $this->assertSame(SupportCaseStatus::NEW, $case->refresh()->status);
        $this->assertSame('pending', $insurer->refresh()->state);
    }

    public function test_an_insurer_from_another_case_is_rejected(): void
    {
        $this->fakeSendOk();
        $caseA = $this->makeCase();
        $caseB = $this->makeCase();
        $insurerB = $this->makeInsurer($caseB, $this->carrier('TLI'));

        $this->postJson("/api/v1/support-cases/{$caseA->id}/insurers/{$insurerB->id}/request-quote", [
            'to' => 'uw@tli.co.th', 'subject' => 's', 'body' => 'b',
        ])->assertNotFound();
    }

    // ── Receiving a reply ────────────────────────────────────────────────

    /** @return array{0: SupportCase, 1: MailMessage} */
    private function seedInboundReply(SupportCase $case, Carrier $carrier, bool $withPdf): array
    {
        $thread = MailThread::query()->create([
            'tenant_id' => $this->tenant->id,
            'thread_id' => 'T-'.uniqid(),
            'support_case_id' => $case->id,
            'carrier_id' => $carrier->id,
            'subject' => 'RE: ขอใบเสนอราคา',
            'reply_to_address' => 'no-reply+T-x@insurehub.co.th',
            'from_address' => 'ops@insurehub.co.th',
        ]);
        $message = MailMessage::query()->create([
            'tenant_id' => $this->tenant->id,
            'mail_thread_id' => $thread->id,
            'direction' => 'inbound',
            'from_address' => 'uw@'.strtolower($carrier->code).'.co.th',
            'to_addresses' => $thread->reply_to_address,
            'subject' => 'RE: ขอใบเสนอราคา',
            'mail_format' => 'html',
            'content' => '<p>แนบใบเสนอราคาค่ะ</p>',
            'status' => 'received',
            'received_at' => now(),
            'has_attachment' => $withPdf,
        ]);
        if ($withPdf) {
            Storage::disk('local')->put('mail-attachments/x/quotation.pdf', self::PDF_BYTES);
            MailAttachment::query()->create([
                'tenant_id' => $this->tenant->id,
                'mail_message_id' => $message->id,
                'direction' => 'inbound',
                'attachment_name' => 'quotation-AIA.pdf',
                'disk' => 'local',
                'stored_path' => 'mail-attachments/x/quotation.pdf',
                'size_bytes' => strlen(self::PDF_BYTES),
                'mime_type' => 'application/pdf',
                'downloaded_at' => now(),
            ]);
        }

        return [$case, $message];
    }

    public function test_a_reply_with_a_pdf_marks_the_insurer_quoted_and_advances(): void
    {
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::REQUESTING]);
        $insurer = $this->makeInsurer($case, $carrier);
        [, $message] = $this->seedInboundReply($case, $carrier, withPdf: true);

        app(SupportCaseMailService::class)->ingestReply($message);

        $this->assertSame('quoted', $insurer->refresh()->state);
        $this->assertNotNull($insurer->replied_at);
        $this->assertSame(SupportCaseStatus::QUOTES_RECEIVED, $case->refresh()->status);
        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id, 'type' => 'email_received',
        ]);
    }

    public function test_a_bare_reply_does_not_advance_the_case(): void
    {
        // An auto-reply ("we received your request") must not look like a quote.
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::REQUESTING]);
        $insurer = $this->makeInsurer($case, $carrier);
        $insurer->update(['state' => 'asked']);
        [, $message] = $this->seedInboundReply($case, $carrier, withPdf: false);

        app(SupportCaseMailService::class)->ingestReply($message);

        $this->assertSame('asked', $insurer->refresh()->state, 'a reply with no document is not a quotation');
        $this->assertSame(SupportCaseStatus::REQUESTING, $case->refresh()->status);
    }

    // ── Scheduled send (#6) ──────────────────────────────────────────────

    public function test_a_scheduled_send_does_not_claim_the_insurer_was_asked(): void
    {
        // The mail hasn't gone out yet, so marking the insurer `asked` or
        // advancing the case would make the queue lie.
        Http::fake(['*/messages*' => Http::response(['data' => [
            'messageId' => 'm1', 'scheduledMailId' => 'sched-1',
        ]])]);
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $this->postJson("/api/v1/support-cases/{$case->id}/request-quotes", [
            'sends' => [[
                'insurerId' => $insurer->id,
                'to' => 'uw@aia.co.th',
                'subject' => 'ขอราคา',
                'body' => '<p>x</p>',
            ]],
            'sendAt' => now()->addDay()->toIso8601String(),
        ])->assertOk();

        $this->assertSame('pending', $insurer->refresh()->state, 'a scheduled mail has not asked anyone yet');
        $this->assertSame(SupportCaseStatus::NEW, $case->refresh()->status);
        $this->assertDatabaseHas('mail_messages', [
            'status' => 'scheduled',
            'zoho_scheduled_mail_id' => 'sched-1',
        ]);
        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id, 'type' => 'email_scheduled',
        ]);
    }

    public function test_an_immediate_send_still_advances_the_case(): void
    {
        $this->fakeSendOk();
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $this->postJson("/api/v1/support-cases/{$case->id}/request-quotes", [
            'sends' => [[
                'insurerId' => $insurer->id,
                'to' => 'uw@aia.co.th',
                'subject' => 'ขอราคา',
                'body' => '<p>x</p>',
            ]],
        ])->assertOk();

        $this->assertSame('asked', $insurer->refresh()->state);
        $this->assertSame(SupportCaseStatus::REQUESTING, $case->refresh()->status);
    }

    public function test_a_past_send_time_is_rejected(): void
    {
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $this->postJson("/api/v1/support-cases/{$case->id}/request-quotes", [
            'sends' => [[
                'insurerId' => $insurer->id, 'to' => 'a@b.co', 'subject' => 's', 'body' => 'b',
            ]],
            'sendAt' => now()->subDay()->toIso8601String(),
        ])->assertStatus(422)->assertJsonValidationErrors('sendAt');
    }

    // ── Re-attaching a stored case file (#5) ─────────────────────────────

    public function test_case_files_lists_stored_attachments(): void
    {
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);
        $this->seedInboundReply($case, $carrier, withPdf: true);

        $this->getJson("/api/v1/support-cases/{$case->id}/files")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'quotation-AIA.pdf')
            ->assertJsonPath('data.0.direction', 'inbound');
    }

    public function test_reattaching_reuploads_the_stored_bytes(): void
    {
        $this->fakeSendOk();
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);
        $this->seedInboundReply($case, $carrier, withPdf: true);
        $attachment = MailAttachment::query()->where('direction', 'inbound')->firstOrFail();

        $this->postJson("/api/v1/support-cases/{$case->id}/files/{$attachment->id}/reattach")
            ->assertOk()
            ->assertJsonPath('data.attachmentName', 'quotation.pdf');

        // The exact stored bytes must be what goes back up — same pass-through
        // rule as forwarding.
        Http::assertSent(fn ($r) => ! str_contains($r->url(), '/messages/attachment')
            || $r->body() === self::PDF_BYTES);
    }

    public function test_a_file_from_another_case_cannot_be_reattached(): void
    {
        $this->fakeSendOk();
        $carrier = $this->carrier('AIA');
        $caseA = $this->makeCase();
        $caseB = $this->makeCase();
        $this->seedInboundReply($caseB, $carrier, withPdf: true);
        $attachment = MailAttachment::query()->where('direction', 'inbound')->firstOrFail();

        $this->postJson("/api/v1/support-cases/{$caseA->id}/files/{$attachment->id}/reattach")
            ->assertNotFound();
    }

    // ── Forwarding ───────────────────────────────────────────────────────

    public function test_forwarding_passes_the_pdf_through_unchanged(): void
    {
        $this->fakeSendOk();
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);
        $this->makeInsurer($case, $carrier);
        $this->seedInboundReply($case, $carrier, withPdf: true);
        $attachment = MailAttachment::query()->where('direction', 'inbound')->firstOrFail();

        $this->postJson("/api/v1/support-cases/{$case->id}/forward-quote", [
            'to' => 'agent@example.com',
            'subject' => 'ส่งใบเสนอราคา',
            'body' => '<p>ตามไฟล์แนบครับ</p>',
            'attachmentIds' => [(int) $attachment->id],
        ])->assertOk()->assertJsonPath('data.status', SupportCaseStatus::SENT_TO_AGENT);

        // The exact bytes we stored must be what gets re-uploaded to Zoho.
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/messages/attachment')) {
                return false;
            }

            return $request->body() === self::PDF_BYTES;
        });

        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id, 'type' => 'pdf_forwarded',
        ]);
    }

    public function test_forwarding_an_undownloaded_attachment_is_refused(): void
    {
        $this->fakeSendOk();
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);
        [, $message] = $this->seedInboundReply($case, $carrier, withPdf: false);
        // Known but never downloaded — forwarding it would send nothing.
        $orphan = MailAttachment::query()->create([
            'tenant_id' => $this->tenant->id,
            'mail_message_id' => $message->id,
            'direction' => 'inbound',
            'attachment_name' => 'missing.pdf',
        ]);

        $this->postJson("/api/v1/support-cases/{$case->id}/forward-quote", [
            'to' => 'agent@example.com', 'subject' => 's', 'body' => 'b',
            'attachmentIds' => [(int) $orphan->id],
        ])->assertStatus(422)->assertJsonValidationErrors('attachmentIds');

        $this->assertSame(SupportCaseStatus::QUOTES_RECEIVED, $case->refresh()->status);
    }

    public function test_the_send_response_carries_the_updated_timeline(): void
    {
        // The case page swaps in this payload wholesale, so empty relations
        // would blank the timeline and insurer table in the UI.
        $this->fakeSendOk();
        $case = $this->makeCase();
        $insurer = $this->makeInsurer($case, $this->carrier('AIA'));

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/insurers/{$insurer->id}/request-quote", [
            'to' => 'uw@aia.co.th', 'subject' => 'ขอใบเสนอราคา', 'body' => 'x',
        ])->assertOk();

        $this->assertNotEmpty($res->json('data.events'), 'events must be present');
        $this->assertNotEmpty($res->json('data.insurers'), 'insurers must be present');
        $types = array_column($res->json('data.events'), 'type');
        $this->assertContains('email_sent', $types);
        $this->assertSame('asked', $res->json('data.insurers.0.state'));
    }

    // ── Reading the thread + files ───────────────────────────────────────

    public function test_mail_endpoint_returns_threads_with_attachments(): void
    {
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);
        $this->seedInboundReply($case, $carrier, withPdf: true);

        $res = $this->getJson("/api/v1/support-cases/{$case->id}/mail")->assertOk();
        $res->assertJsonPath('data.0.carrierCode', 'AIA');
        $res->assertJsonPath('data.0.messages.0.direction', 'inbound');
        $res->assertJsonPath('data.0.messages.0.attachments.0.name', 'quotation-AIA.pdf');
        $res->assertJsonPath('data.0.messages.0.attachments.0.available', true);
    }

    public function test_attachment_download_returns_the_stored_bytes(): void
    {
        $carrier = $this->carrier('AIA');
        $case = $this->makeCase();
        $this->seedInboundReply($case, $carrier, withPdf: true);
        $attachment = MailAttachment::query()->where('direction', 'inbound')->firstOrFail();

        $res = $this->get("/api/v1/support-cases/{$case->id}/attachments/{$attachment->id}")->assertOk();
        $this->assertSame(self::PDF_BYTES, $res->streamedContent());
    }

    public function test_an_attachment_from_another_case_cannot_be_read(): void
    {
        $carrier = $this->carrier('AIA');
        $caseA = $this->makeCase();
        $caseB = $this->makeCase();
        $this->seedInboundReply($caseB, $carrier, withPdf: true);
        $attachment = MailAttachment::query()->where('direction', 'inbound')->firstOrFail();

        // A valid case id must not grant access to another case's documents.
        $this->get("/api/v1/support-cases/{$caseA->id}/attachments/{$attachment->id}")->assertNotFound();
    }
}
