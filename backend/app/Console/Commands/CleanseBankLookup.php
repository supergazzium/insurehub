<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cleanse the `banks` lookup table (feedback #10 — "comment 25112026").
 *
 * The legacy migration dumped agents' free-text bank names straight into
 * `banks`, producing (a) duplicate rows for the same bank (short name +
 * "ธนาคาร … จำกัด (มหาชน)" full name + bare abbreviations like SCB / Kbank),
 * and (b) junk rows where an ACCOUNT NUMBER was stored as the bank name
 * (e.g. "053-3-94119-2"). All of these surface in the bank dropdown.
 *
 * IDs 1–11 are the original clean seed (database/seed-data/bankname_para.csv)
 * and stay as the canonical rows. The dirty rows (117–131 + junk) are merged
 * into their canonical equivalent:
 *
 *   - any agent pointing at a dirty row is re-pointed to the canonical id,
 *   - the dirty row is then deactivated (active=0) so it leaves the dropdown
 *     but is never deleted (preserves the id for audit / rollback).
 *
 * Account-number junk rows (119, 120) have NO real bank — their agents are
 * re-pointed to bank_id = NULL and the junk `bank_name_text` (which holds the
 * same account-number string) is cleared, so the operator re-selects a bank.
 *
 * Banks that legitimately did not exist in the seed (ซีไอเอ็มบี / CIMB, id 127)
 * are KEPT active and given a proper code — they are not duplicates.
 *
 * TMB (6) / ธนชาต (9) are intentionally NOT merged into ทีเอ็มบีธนชาต (7):
 * that is a bank-identity business decision, not a dedup, so they stay as
 * distinct active rows.
 *
 * Idempotent: re-running after a clean pass changes nothing (dirty rows are
 * already inactive and nothing references them).
 *
 *   php artisan banks:cleanse [--dry-run]
 */
class CleanseBankLookup extends Command
{
    protected $signature = 'banks:cleanse {--dry-run : report only, write nothing}';

    protected $description = 'Merge duplicate/junk bank rows into canonical banks and re-point agents.';

    /**
     * dirty bank id → canonical bank id (NULL = unknown, re-point to no bank).
     *
     * @var array<int, int|null>
     */
    private const MERGE = [
        117 => 1,   // ธนาคาร กสิกรไทย จำกัด (มหาชน) → กสิกรไทย
        121 => 1,   // กสิกร                         → กสิกรไทย
        123 => 1,   // Kbank                          → กสิกรไทย
        125 => 1,   // ธนาคารกสิกรไทย                 → กสิกรไทย
        122 => 2,   // SCB                            → ไทยพาณิชย์
        128 => 2,   // ธนาคาร ไทยพาณิซย์ … (typo)     → ไทยพาณิชย์
        124 => 3,   // ธนาคารกรุงเทพ                  → กรุงเทพ
        126 => 4,   // ธนาคารกรุงไทย                  → กรุงไทย
        129 => 4,   // ธนาคาร กรุงไทย จำกัต … (typo)  → กรุงไทย
        118 => 5,   // กรุงศรี                        → กรุงศรีอยุธยา
        130 => 5,   // ธนาคาร กรุงศรีอยุธยา จำกัด …   → กรุงศรีอยุธยา
        131 => 10,  // ธนาคารออมสิน                   → ออมสิน
        119 => null, // "137-8-58227-6"  account-number junk
        120 => null, // "053-3-94119-2"  account-number junk
    ];

    /**
     * Canonical rows that should carry a proper bank code (name_th stays as-is).
     *
     * @var array<int, string>
     */
    private const CANONICAL_CODES = [
        1 => 'KBANK',
        2 => 'SCB',
        3 => 'BBL',
        4 => 'KTB',
        5 => 'BAY',
        6 => 'TMB',
        7 => 'TTB',
        8 => 'BAAC',
        9 => 'TBANK',
        10 => 'GSB',
        11 => 'GHB',
        127 => 'CIMB',
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        return DB::transaction(function () use ($dry): int {
            $repointed = 0;
            $cleared = 0;

            foreach (self::MERGE as $dirtyId => $canonicalId) {
                $query = DB::table('agents')->where('bank_id', $dirtyId);
                $count = (clone $query)->count();

                if ($count > 0) {
                    $this->line(sprintf(
                        '  agents.bank_id %d → %s  (%d row%s)',
                        $dirtyId,
                        $canonicalId === null ? 'NULL' : (string) $canonicalId,
                        $count,
                        $count === 1 ? '' : 's',
                    ));
                    $repointed += $count;

                    if (! $dry) {
                        (clone $query)->update(['bank_id' => $canonicalId]);
                    }
                }

                // Junk rows also poisoned bank_name_text with the account number;
                // clear it so the agent reads as "no bank" instead of showing junk.
                if ($canonicalId === null) {
                    $junkName = DB::table('banks')->where('id', $dirtyId)->value('name_th');
                    if ($junkName !== null) {
                        $jq = DB::table('agents')
                            ->where('bank_name_text', $junkName);
                        $jc = (clone $jq)->count();
                        if ($jc > 0) {
                            $cleared += $jc;
                            if (! $dry) {
                                (clone $jq)->update(['bank_name_text' => null]);
                            }
                        }
                    }
                }
            }

            // Deactivate every dirty row (merged or junk) — never delete.
            $deactivate = array_keys(self::MERGE);
            $toDeactivate = DB::table('banks')
                ->whereIn('id', $deactivate)
                ->where('active', true)
                ->count();
            if (! $dry && $toDeactivate > 0) {
                DB::table('banks')->whereIn('id', $deactivate)->update(['active' => false]);
            }

            // Stamp canonical codes.
            $coded = 0;
            foreach (self::CANONICAL_CODES as $id => $code) {
                $row = DB::table('banks')->where('id', $id)->first();
                if ($row && $row->code !== $code) {
                    $coded++;
                    if (! $dry) {
                        DB::table('banks')->where('id', $id)->update(['code' => $code, 'active' => true]);
                    }
                }
            }

            $this->info(sprintf(
                '%s %d agent rows re-pointed, %d junk names cleared, %d dirty rows deactivated, %d codes set.',
                $dry ? '[dry-run]' : 'Done:',
                $repointed,
                $cleared,
                $toDeactivate,
                $coded,
            ));

            // Clear the server-side lookup cache so the dropdown refreshes.
            if (! $dry) {
                \Illuminate\Support\Facades\Cache::forget('lookup:banks');
            }

            return self::SUCCESS;
        });
    }
}
