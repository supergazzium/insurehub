<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductType;
use Illuminate\Console\Command;

/**
 * One-off data fix: the migrated book filed every ประกันขนส่ง product under
 * MISC. Split them into the two real types by their source sub_category + name:
 *   - ประกันภัยทางทะเล / Marine  → MARINE (ประกันขนส่งทางเรือ, kind fire)
 *   - everything else ขนส่ง      → CARGO_LAND (ประกันขนส่งทางบก, kind cargo_land)
 * Idempotent; only touches products whose source sub_category is 'ขนส่ง'.
 */
class ReassignTransportProducts extends Command
{
    protected $signature = 'products:reassign-transport {--dry-run}';

    protected $description = 'Re-file ขนส่ง products into ทางเรือ (MARINE) / ทางบก (CARGO_LAND)';

    public function handle(): int
    {
        foreach (ProductType::query()->whereIn('code', ['MARINE', 'CARGO_LAND'])->get()->groupBy('tenant_id') as $tenantId => $types) {
            $marine = $types->firstWhere('code', 'MARINE');
            $land = $types->firstWhere('code', 'CARGO_LAND');
            if ($marine === null || $land === null) {
                $this->warn("tenant {$tenantId}: missing MARINE/CARGO_LAND type — run ProductTypeSeeder first.");

                continue;
            }

            $products = Product::query()
                ->where('tenant_id', $tenantId)
                ->where('sub_category', 'ขนส่ง')
                ->get();

            foreach ($products as $p) {
                // Sea when the name mentions ทะเล or Marine; otherwise land.
                $isSea = str_contains($p->name, 'ทะเล') || stripos($p->name, 'marine') !== false;
                $target = $isSea ? $marine->id : $land->id;
                if ((int) $p->product_type_id === (int) $target) {
                    continue;
                }
                $this->line(($this->option('dry-run') ? '[dry] ' : '')."#{$p->id} {$p->name} → ".($isSea ? 'ทางเรือ' : 'ทางบก'));
                if (! $this->option('dry-run')) {
                    $p->product_type_id = $target;
                    $p->save();
                }
            }
        }

        $this->info('done');

        return self::SUCCESS;
    }
}
