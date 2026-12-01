<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Link every product to a product_type (UAT C14).
 *
 * The migration left products.product_type_id NULL on all 940 products, so no
 * product resolves a risk_schema — the รายละเอียด section renders no fields for
 * ANY product (e.g. no car-detail fields for a motor policy).
 *
 * The risk schema is identical across subtypes of the same kind (verified:
 * every motor subtype shares the same vehicle fields, every life subtype the
 * same person+rider fields, etc.), so a product only needs a product_type of
 * the RIGHT KIND for the form to render correctly. The subtype distinction
 * (class1-garage vs dealer) matters only for pricing, which is not migrated.
 *
 * Mapping (product.type → product_type), using the SOURCE where it adds detail:
 *   motor  + source การประกันรถโดยข้อบังคับ (พรบ) → PORROR_CAR
 *   motor  (voluntary / default)                 → MOTOR_CLASS23
 *   life   + main_rider='Rider'                   → LIFE_RIDER
 *   life   (Main / default)                       → WHOLE_LIFE_STANDARD
 *   health                                        → HEALTH_ADULT
 *   accident                                      → GROUP_ACCIDENT (person schema)
 *   group                                         → GROUP_HEALTH
 *   home                                          → FIRE_HOUSE_BASIC
 *   travel                                        → TA_INDIVIDUAL
 *   other / anything else                         → MISC
 *
 * Idempotent: only fills products whose product_type_id is NULL.
 *
 *   php artisan products:link-types [--dry-run]
 */
class LinkProductTypes extends Command
{
    protected $signature = 'products:link-types {--dry-run : report only, write nothing}';

    protected $description = 'Link products to a product_type by kind so the risk schema (รายละเอียด fields) renders (UAT C14).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // Resolve the target product_type ids by code (per tenant-agnostic seed).
        $typeId = DB::table('product_types')->pluck('id', 'code');
        $need = ['MOTOR_CLASS23', 'PORROR_CAR', 'WHOLE_LIFE_STANDARD', 'LIFE_RIDER',
            'HEALTH_ADULT', 'GROUP_ACCIDENT', 'GROUP_HEALTH', 'FIRE_HOUSE_BASIC', 'TA_INDIVIDUAL', 'MISC'];
        foreach ($need as $code) {
            if (! isset($typeId[$code])) {
                $this->error("Missing product_type '{$code}' — cannot map. Aborting.");

                return self::FAILURE;
            }
        }

        // พรบ (compulsory motor) product codes, from the source category. Read
        // from the legacy source DB when reachable; otherwise fall back to a
        // name/code heuristic so the command still runs on prod (where the
        // source DB isn't attached).
        $porrorCodes = [];
        try {
            $porrorCodes = DB::connection('insurehub_legacy')->table('products')
                ->where('insure_category', 'การประกันรถโดยข้อบังคับแห่งกฏหมาย')
                ->pluck('product_code')->map(fn ($c) => (string) $c)->all();
        } catch (\Throwable $e) {
            $this->warn('Legacy source DB not reachable — identifying พรบ motor products by name/code.');
            $porrorCodes = DB::table('products')->where('type', 'motor')
                ->where(fn ($w) => $w->where('name', 'like', '%พ.ร.บ%')
                    ->orWhere('name', 'like', '%พรบ%')
                    ->orWhere('name', 'like', '%ข้อบังคับ%')
                    ->orWhere('name', 'like', '%ภาคบังคับ%'))
                ->pluck('code')->map(fn ($c) => (string) $c)->all();
        }
        $porrorSet = array_flip($porrorCodes);

        $products = DB::table('products')->whereNull('product_type_id')
            ->get(['id', 'code', 'type', 'main_rider']);

        if ($products->isEmpty()) {
            $this->info('Nothing to link — every product already has a product_type.');

            return self::SUCCESS;
        }

        $counts = [];
        DB::beginTransaction();
        try {
            foreach ($products as $p) {
                $target = $this->targetCode((string) $p->type, (string) ($p->main_rider ?? ''), isset($porrorSet[(string) $p->code]));
                $counts["{$p->type} → {$target}"] = ($counts["{$p->type} → {$target}"] ?? 0) + 1;
                if (! $dry) {
                    DB::table('products')->where('id', $p->id)->update(['product_type_id' => $typeId[$target]]);
                }
            }
            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        ksort($counts);
        $this->table(['mapping', 'count'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info(($dry ? '[dry-run] would link ' : 'linked ').$products->count().' products.');

        return self::SUCCESS;
    }

    private function targetCode(string $type, string $mainRider, bool $isPorror): string
    {
        return match ($type) {
            'motor' => $isPorror ? 'PORROR_CAR' : 'MOTOR_CLASS23',
            'life' => $mainRider === 'Rider' ? 'LIFE_RIDER' : 'WHOLE_LIFE_STANDARD',
            'health' => 'HEALTH_ADULT',
            'accident' => 'GROUP_ACCIDENT',
            'group' => 'GROUP_HEALTH',
            'home' => 'FIRE_HOUSE_BASIC',
            'travel' => 'TA_INDIVIDUAL',
            default => 'MISC',
        };
    }
}
