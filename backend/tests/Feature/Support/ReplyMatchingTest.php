<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Carrier;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Models\Tenant;
use App\Support\SupportCaseStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Reply matching — the case number in the subject is a tracking signal, not
 * decoration.
 *
 * Losing a carrier's quotation because the reply couldn't be matched is the
 * worst failure this module has, so the poller tries three signals: the
 * plus-alias, the [#T-xxx] subject tag, and the case number.
 */
class ReplyMatchingTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'rm-'.uniqid()]);

        config()->set('services.zoho.region', 'com');
        config()->set('services.zoho.client_id', 'cid');
        config()->set('services.zoho.client_secret', 'secret');
        config()->set('services.zoho.refresh_token', 'refresh');
        config()->set('services.zoho.account_id', '12345678');
        config()->set('services.zoho.from_address', 'ops@insurehub.co.th');
        config()->set('services.zoho.reply_alias_prefix', 'no-reply');
        Cache::put('zoho.mail.access_token', 'test-token', 600);
        Storage::fake('local');
    }

    private function makeCase(string $caseNo): SupportCase
    {
        return SupportCase::query()->create([
            'tenant_id' => $this->tenant->id,
            'case_no' => $caseNo,
            'customer_name' => 'ภัทรา จันทร์เพ็ญ',
            'product_note' => 'ประกันรถยนต์',
            'status' => SupportCaseStatus::REQUESTING,
            'status_changed_at' => now(),
        ]);
    }

    private function carrier(string $code): Carrier
    {
        return Carrier::query()->create([
            'tenant_id' => $this->tenant->id, 'code' => $code, 'name' => $code.' Life',
        ]);
    }

    private function makeThread(SupportCase $case, string $threadId, ?Carrier $carrier = null): MailThread
    {
        return MailThread::query()->create([
            'tenant_id' => $this->tenant->id,
            'thread_id' => $threadId,
            'support_case_id' => $case->id,
            'carrier_id' => $carrier?->id,
            'subject' => 'ขอใบเสนอราคา // '.$case->case_no.' [#'.$threadId.']',
            'reply_to_address' => "no-reply+{$threadId}@insurehub.co.th",
            'from_address' => 'ops@insurehub.co.th',
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function poll(array $overrides): void
    {
        Http::fake([
            '*/messages/view*' => Http::response(['data' => [array_merge([
                'messageId' => (string) random_int(10_000, 99_999_999),
                'folderId' => '9000000002014',
                'hasAttachment' => '0',
                'subject' => 'RE: ขอใบเสนอราคา',
                'fromAddress' => 'uw@carrier.co.th',
                'sender' => 'Underwriting',
                'toAddress' => 'ops@insurehub.co.th',
                'ccAddress' => 'Not Provided',
                'receivedTime' => (string) (now()->getTimestamp() * 1000),
            ], $overrides)]]),
            '*/content*' => Http::response(['data' => ['content' => '<p>reply</p>', 'mailFormat' => 'html']]),
        ]);

        $this->artisan('mail:poll')->assertSuccessful();
    }

    public function test_a_reply_matches_on_the_plus_alias(): void
    {
        $case = $this->makeCase('CASE-2026-0001');
        $thread = $this->makeThread($case, 'T-alias01');

        $this->poll(['toAddress' => 'no-reply+T-alias01@insurehub.co.th']);

        $this->assertSame(1, MailMessage::query()->where('mail_thread_id', $thread->id)->count());
    }

    public function test_a_reply_matches_on_the_subject_tag_when_the_alias_is_stripped(): void
    {
        // Some carrier mail systems and ticketing auto-responders rewrite the
        // To address, which used to lose the reply entirely.
        $case = $this->makeCase('CASE-2026-0002');
        $thread = $this->makeThread($case, 'T-tag0002');

        $this->poll([
            'toAddress' => 'someone-else@insurehub.co.th',
            'subject' => 'RE: ขอใบเสนอราคา // CASE-2026-0002 [#T-tag0002]',
        ]);

        $this->assertSame(1, MailMessage::query()->where('mail_thread_id', $thread->id)->count());
    }

    public function test_a_reply_matches_on_the_case_number_alone(): void
    {
        // A reply typed from scratch keeps only the operator-visible case
        // number — which is exactly why templates embed {{caseId}}.
        $case = $this->makeCase('CASE-2026-0003');
        $thread = $this->makeThread($case, 'T-caseno03');

        $this->poll([
            'toAddress' => 'ops@insurehub.co.th',
            'subject' => 'เรื่อง ใบเสนอราคา CASE-2026-0003 ครับ',
        ]);

        $this->assertSame(1, MailMessage::query()->where('mail_thread_id', $thread->id)->count());
    }

    public function test_the_case_number_is_NOT_used_when_several_carriers_are_in_play(): void
    {
        // Guessing here could attribute AIA's quotation to TLI. Refusing to
        // match is the safe failure; the message is simply skipped.
        $case = $this->makeCase('CASE-2026-0004');
        $this->makeThread($case, 'T-multi01', $this->carrier('AIA'));
        $this->makeThread($case, 'T-multi02', $this->carrier('TLI'));

        $this->poll([
            'toAddress' => 'ops@insurehub.co.th',
            'subject' => 'ใบเสนอราคา CASE-2026-0004',
        ]);

        $this->assertSame(0, MailMessage::query()->where('direction', 'inbound')->count());
    }

    public function test_an_unrelated_email_is_ignored(): void
    {
        $this->makeCase('CASE-2026-0005');

        $this->poll(['toAddress' => 'ops@insurehub.co.th', 'subject' => 'โปรโมชั่นพิเศษ']);

        $this->assertSame(0, MailMessage::query()->count());
    }

    public function test_the_sent_subject_always_carries_the_case_number(): void
    {
        // Even if someone edits a template and removes {{caseId}}, matching
        // must not break — so the service re-appends it.
        Http::fake([
            '*/messages*' => Http::response(['data' => ['messageId' => 'm1']]),
        ]);
        $case = $this->makeCase('CASE-2026-0006');
        $insurer = SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier('AIA')->id,
            'state' => 'pending',
        ]);

        app(\App\Services\Support\SupportCaseMailService::class)->requestQuote(
            $case, $insurer, 'uw@aia.co.th', '', 'ขอราคา ไม่มีเลขเคส', '<p>x</p>', [], null,
        );

        $thread = MailThread::query()->where('support_case_id', $case->id)->firstOrFail();
        $this->assertStringContainsString('CASE-2026-0006', (string) $thread->subject);
        $this->assertStringContainsString('[#'.$thread->thread_id.']', (string) $thread->subject);
    }

    public function test_the_case_number_is_not_duplicated_when_the_template_supplies_it(): void
    {
        Http::fake(['*/messages*' => Http::response(['data' => ['messageId' => 'm1']])]);
        $case = $this->makeCase('CASE-2026-0007');
        $insurer = SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier('AIA')->id,
            'state' => 'pending',
        ]);

        app(\App\Services\Support\SupportCaseMailService::class)->requestQuote(
            $case, $insurer, 'uw@aia.co.th', '', 'ขอราคา // CASE-2026-0007', '<p>x</p>', [], null,
        );

        $thread = MailThread::query()->where('support_case_id', $case->id)->firstOrFail();
        $this->assertSame(1, substr_count((string) $thread->subject, 'CASE-2026-0007'));
    }
}
