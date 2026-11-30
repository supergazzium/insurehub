<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fix payment payee PER POLICY from the source Payment_InsComp_To.
 *
 * The earlier BackfillPaymentPayee keyed off individual legacy `payments.id`
 * rows (pp.id == lp.id) and skipped method='legacyImport'. That missed every
 * SYNTHESIZED payment (legacy-backfill rows with no source id) and every
 * legacyImport row on a carrier policy — they kept the default payee
 * 'insurehub'. Result: ~104 payments on ~33 policies had the wrong payee even
 * though their source says otherwise.
 *
 * Payee is a PER-POLICY attribute: no application has mixed destinations across
 * its payments (verified: 0 apps with >1 distinct to_company). So the correct
 * model is to read Payment_InsComp_To from stg_application once per policy and
 * set EVERY live payment on that policy to match.
 *
 *   ISH / 1 / ISH/SBJ  → insurehub
 *   IC  / 2            → carrier
 *   SBJ / Special / blank → left untouched (ambiguous — pending a mapping decision)
 *
 * Only writes `payee` + `payment_inscomp_to_id`; amount/date/policy untouched.
 * Idempotent: only updates rows whose payee currently differs from the target.
 *
 *   php artisan payments:fix-payee-by-policy [--dry-run]
 */
class FixPaymentPayeeByPolicy extends Command
{
    protected $signature = 'payments:fix-payee-by-policy {--dry-run : report only, write nothing}';

    protected $description = 'Set payment payee per policy from source Payment_InsComp_To (1/ISH=insurehub, 2/IC=carrier).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $tos = DB::table('payment_inscomp_tos')->pluck('id', 'name_th');
        $idInsurehub = (int) ($tos['อินชัวร์ฮับ'] ?? 1);
        $idCarrier = (int) ($tos['บริษัทประกัน'] ?? 2);

        $map = static function (?string $code): ?string {
            $c = strtoupper(trim((string) $code));

            return match (true) {
                $c === 'ISH' || $c === '1' || $c === 'ISH/SBJ' => 'insurehub',
                $c === 'IC' || $c === '2' => 'carrier',
                default => null, // SBJ / Special / blank — leave as-is
            };
        };

        // source: application_code → Payment_InsComp_To
        $srcByCode = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')
            ->select('application_code', 'payment_inscomp_to')->cursor() as $r) {
            $code = trim((string) $r->application_code);
            if ($code !== '') {
                $srcByCode[$code] = $r->payment_inscomp_to;
            }
        }

        $toInsurehub = 0;
        $toCarrier = 0;
        $policiesTouched = 0;
        $skippedAmbiguous = 0;

        DB::table('policies as p')
            ->whereNotNull('p.application_no')
            ->select('p.id', 'p.application_no')
            ->orderBy('p.id')
            ->chunk(1000, function ($policies) use (
                $srcByCode, $map, $idInsurehub, $idCarrier, $dry,
                &$toInsurehub, &$toCarrier, &$policiesTouched, &$skippedAmbiguous
            ): void {
                foreach ($policies as $pol) {
                    $code = trim((string) $pol->application_no);
                    if (! array_key_exists($code, $srcByCode)) {
                        continue;
                    }
                    $payee = $map($srcByCode[$code]);
                    if ($payee === null) {
                        $skippedAmbiguous++;

                        continue;
                    }
                    $toId = $payee === 'carrier' ? $idCarrier : $idInsurehub;

                    // Only the live payments whose payee is currently wrong.
                    $wrong = DB::table('policy_payments')
                        ->where('policy_id', $pol->id)
                        ->whereNull('voided_at')
                        ->where(fn ($q) => $q->where('payee', '<>', $payee)->orWhereNull('payee'));

                    $n = (clone $wrong)->count();
                    if ($n === 0) {
                        continue;
                    }
                    $policiesTouched++;
                    $payee === 'carrier' ? $toCarrier += $n : $toInsurehub += $n;

                    if (! $dry) {
                        $wrong->update([
                            'payee' => $payee,
                            'payment_inscomp_to_id' => $toId,
                            'updated_at' => now(),
                        ]);
                    }
                }
            });

        $this->info(sprintf(
            '%spayee corrected → carrier: %d, insurehub: %d  across %d policies  (ambiguous SBJ/Special/blank skipped: %d).',
            $dry ? '[dry-run] ' : '', $toCarrier, $toInsurehub, $policiesTouched, $skippedAmbiguous
        ));
        if ($dry) {
            $this->warn('DRY RUN — nothing written.');
        }

        return self::SUCCESS;
    }
}
