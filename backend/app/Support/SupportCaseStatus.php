<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Support-case status state machine — the server-side authority.
 *
 * docs/support-case-spec.md §3. The frontend has an equivalent map in
 * `useCaseStatus.ts`, but that copy is advisory: it exists so the UI can grey
 * out impossible options. Every mutation is validated here, because the old
 * implementation let the UI pass `allowIrregular=true` and bypass the rules
 * entirely.
 *
 * Six states, with the terminal outcome deliberately split into won/lost so
 * win-rate is measurable and the policy handoff has an unambiguous trigger.
 */
final class SupportCaseStatus
{
    public const NEW = 'new';
    public const REQUESTING = 'requesting';
    public const QUOTES_RECEIVED = 'quotes_received';
    public const SENT_TO_AGENT = 'sent_to_agent';
    public const WON = 'won';
    // The customer decided to buy and the case-manager has handed it off for a
    // draft policy — a DIFFERENT internal user fills in and spot-checks the
    // policy. The case stays here until that policy is created and linked.
    public const DRAFTING = 'drafting';
    public const LOST = 'lost';

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::NEW => [self::REQUESTING, self::LOST],
        self::REQUESTING => [self::QUOTES_RECEIVED, self::LOST],
        // Re-entering `requesting` covers "ask more insurers".
        self::QUOTES_RECEIVED => [self::SENT_TO_AGENT, self::REQUESTING, self::LOST],
        // Back to quotes_received covers "send the agent a different quote".
        self::SENT_TO_AGENT => [self::WON, self::LOST, self::QUOTES_RECEIVED],
        // Customer said yes. "สร้างกรมธรรม์" hands the case to another intern →
        // drafting. (Lost is still reachable if the deal collapses afterwards.)
        self::WON => [self::DRAFTING, self::LOST],
        // The draft is being finished by whoever took it over; the policy is
        // linked while here (converted_policy_id). Back to won covers a
        // hand-off made by mistake; otherwise this is where a sold case rests.
        self::DRAFTING => [self::WON],
        // Reopenable: the customer came back.
        self::LOST => [self::REQUESTING],
    ];

    /** Reasons a case can be lost. `insurer_declined` is kept separate from
     *  `customer_declined` on purpose — underwriting refusal and a sales loss
     *  are different outcomes and must not be averaged together. */
    public const LOST_REASONS = [
        'price_too_high',
        'chose_competitor',
        'customer_declined',
        'insurer_declined',
        'no_response',
        'other',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::TRANSITIONS);
    }

    /** @return list<string> */
    public static function allowedFrom(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    public static function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return false;
        }

        return in_array($to, self::allowedFrom($from), true);
    }

    public static function isTerminal(string $status): bool
    {
        return self::allowedFrom($status) === [];
    }

    /** Thai label, matching the wording agreed in the spec. */
    public static function label(string $status): string
    {
        return [
            self::NEW => 'ใหม่',
            self::REQUESTING => 'กำลังขอใบเสนอราคา',
            self::QUOTES_RECEIVED => 'ได้รับใบเสนอราคา',
            self::SENT_TO_AGENT => 'ส่งให้ตัวแทนแล้ว',
            self::WON => 'ลูกค้าตัดสินใจทำ',
            self::DRAFTING => 'ส่งร่างกรมธรรม์แล้ว',
            self::LOST => 'ลูกค้าปฏิเสธ',
        ][$status] ?? $status;
    }
}
