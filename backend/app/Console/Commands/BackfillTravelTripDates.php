<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed trip_start / trip_end on imported TRAVEL policies from their coverage
 * window (effective_date / expiry_date).
 *
 * The legacy Access source (Application.xlsx) has NO travel-specific detail
 * columns — no trip destination, departure/return date, traveler count, or
 * passport. The only travel data it carries is Coverage_amt + Coverage_start +
 * Coverage_End, which were imported into coverage / effective_date / expiry_date.
 * For a travel policy the coverage window IS the trip window, so this command
 * copies effective_date -> trip_start and expiry_date -> trip_end so the policy
 * form shows the trip dates instead of blank fields. trip_destination,
 * traveler_count and traveler_passport stay NULL (the source never had them).
 *
 * Idempotent: only fills a travel policy whose trip_start AND trip_end are both
 * NULL and whose effective_date AND expiry_date are both present. Never
 * overwrites a trip date already set (e.g. entered in the new system).
 *
 *   php artisan policies:backfill-travel-trip-dates          # dry-run (report only)
 *   php artisan policies:backfill-travel-trip-dates --apply  # write the values
 *       [--tenant=1]
 */
class BackfillTravelTripDates extends Command
{
    protected $signature = 'policies:backfill-travel-trip-dates
        {--apply : Write the trip dates (otherwise dry-run / report only)}
        {--tenant= : Only this tenant id}';

    protected $description = 'Seed trip_start/trip_end on travel policies from their coverage dates (source has no trip detail)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        // Travel policies (by product type) missing BOTH trip dates but having
        // BOTH coverage dates to seed from.
        $q = DB::table('policies as p')
            ->join('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('pr.type', 'travel')
            ->whereNull('p.deleted_at')
            ->whereNull('p.trip_start')
            ->whereNull('p.trip_end')
            ->whereNotNull('p.effective_date')
            ->whereNotNull('p.expiry_date')
            ->when($this->option('tenant'), fn ($w, $t) => $w->where('p.tenant_id', $t));

        $candidates = (clone $q)->count();
        $this->info("Travel policies eligible to seed: {$candidates}");

        // For context, report the ones that CANNOT be seeded (no coverage dates).
        $noCoverage = DB::table('policies as p')
            ->join('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('pr.type', 'travel')
            ->whereNull('p.deleted_at')
            ->whereNull('p.trip_start')
            ->whereNull('p.trip_end')
            ->where(fn ($w) => $w->whereNull('p.effective_date')->orWhereNull('p.expiry_date'))
            ->when($this->option('tenant'), fn ($w, $t) => $w->where('p.tenant_id', $t))
            ->count();
        if ($noCoverage > 0) {
            $this->warn("Skipped (no coverage dates to seed from): {$noCoverage}");
        }

        if (! $apply) {
            $this->line('Dry-run — pass --apply to write. Sample of what would be set:');
            foreach ((clone $q)->orderBy('p.id')->limit(5)->get(['p.application_no', 'p.effective_date', 'p.expiry_date']) as $r) {
                $this->line("  {$r->application_no}: trip_start={$r->effective_date}  trip_end={$r->expiry_date}");
            }

            return self::SUCCESS;
        }

        // Single set-based UPDATE (same filter), copying the coverage window.
        $updated = DB::table('policies as p')
            ->join('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('pr.type', 'travel')
            ->whereNull('p.deleted_at')
            ->whereNull('p.trip_start')
            ->whereNull('p.trip_end')
            ->whereNotNull('p.effective_date')
            ->whereNotNull('p.expiry_date')
            ->when($this->option('tenant'), fn ($w, $t) => $w->where('p.tenant_id', $t))
            ->update([
                'p.trip_start' => DB::raw('p.effective_date'),
                'p.trip_end' => DB::raw('p.expiry_date'),
                'p.updated_at' => now(),
            ]);

        $this->info("Seeded trip_start/trip_end on {$updated} travel policies.");

        return self::SUCCESS;
    }
}
