<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The insured person IS the policyholder (customer) in this product book, so the
 * risk-schema "insured_person" section (name / id_card / birth_date / sum_assured
 * / premium_paying_term / declaration) duplicated data already held on the
 * customer record and forced re-entry on every policy.
 *
 * This strips the "insured_person" section from the health + life risk_schemas,
 * leaving only the genuinely policy-specific sections (beneficiary / beneficiaries
 * / riders). The wizard sources the insured's birth date (for age-based coverage
 * and commission-band math) from the selected customer instead.
 *
 * Idempotent and JSON-aware: re-running removes nothing further. Mirrors the
 * canonical files under database/seed-data/risk-schemas/{health,life}.json.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('product_types')
            ->whereIn('kind', ['health', 'life'])
            ->whereNotNull('risk_schema')
            ->where('risk_schema', 'like', '%insured_person%')
            ->get(['id', 'risk_schema']) as $row) {
            $schema = json_decode((string) $row->risk_schema, true);
            if (! is_array($schema) || ! isset($schema['sections']) || ! is_array($schema['sections'])) {
                continue;
            }
            $schema['sections'] = array_values(array_filter(
                $schema['sections'],
                static fn ($s) => ($s['key'] ?? null) !== 'insured_person',
            ));
            DB::table('product_types')->where('id', $row->id)->update([
                'risk_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }

    public function down(): void
    {
        // No-op: the removed section held duplicate customer data; restoring it
        // would reintroduce the redundant fields. Re-seed from the historical
        // JSON if a rollback is ever genuinely needed.
    }
};
