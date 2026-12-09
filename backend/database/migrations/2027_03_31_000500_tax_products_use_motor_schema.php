<?php

declare(strict_types=1);

use App\Models\CommissionTier;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ประกันภาษี (ต่อภาษีรถ) should show the SAME vehicle fields as a motor policy
 * (ยี่ห้อ/รุ่น/ทะเบียน/ปีจดทะเบียน). The tax products currently sit on the shared
 * MISC product_type (kind=misc, empty schema), which 40+ unrelated misc products
 * also use — so we can't add vehicle fields there.
 *
 * Create a dedicated TAX_VEHICLE product_type (kind=motor → motor.json vehicle
 * schema) per tenant and move every product sold by a tax-type carrier onto it.
 * Matches ProductTypeSeeder's TAX_VEHICLE row so fresh installs line up.
 */
return new class extends Migration
{
    public function up(): void
    {
        $motorSchema = $this->motorSchema();

        foreach (Tenant::query()->get() as $tenant) {
            $tierId = CommissionTier::query()
                ->where('tenant_id', $tenant->id)
                ->where('code', 'TIER_DIRECT_ONLY')
                ->value('id')
                ?? CommissionTier::query()->where('tenant_id', $tenant->id)->value('id');

            $type = ProductType::updateOrCreate(
                ['tenant_id' => $tenant->id, 'code' => 'TAX_VEHICLE'],
                [
                    'name_th' => 'ภาษีรถ',
                    'name_en' => 'Vehicle Tax',
                    'sub_of' => 'Other',
                    'kind' => 'motor',
                    'risk_schema' => $motorSchema,
                    'tier_id' => $tierId,
                    'sort_order' => 175,
                    'active' => true,
                ],
            );

            // Reassign every product on a tax-type carrier to the new type.
            Product::query()
                ->where('products.tenant_id', $tenant->id)
                ->whereIn('products.carrier_id', function ($q) use ($tenant): void {
                    $q->select('id')->from('carriers')
                        ->where('tenant_id', $tenant->id)
                        ->where('insure_type', 'tax');
                })
                ->update(['product_type_id' => $type->id]);
        }
    }

    public function down(): void
    {
        // Move tax products back to MISC, then drop TAX_VEHICLE.
        foreach (Tenant::query()->get() as $tenant) {
            $misc = ProductType::query()->where('tenant_id', $tenant->id)->where('code', 'MISC')->value('id');
            $tax = ProductType::query()->where('tenant_id', $tenant->id)->where('code', 'TAX_VEHICLE')->first();
            if ($tax === null) {
                continue;
            }
            if ($misc !== null) {
                Product::query()->where('product_type_id', $tax->id)->update(['product_type_id' => $misc]);
            }
            $tax->delete();
        }
    }

    /** The motor risk schema (seed-data/risk-schemas/motor.json) as a decoded array. */
    private function motorSchema(): ?array
    {
        $path = database_path('seed-data/risk-schemas/motor.json');
        if (! is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }
};
