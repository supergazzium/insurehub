<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Rbac\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent: safe to run on every deploy. Adds new permissions to the
 * catalog, updates human-readable names/descriptions, and grants every
 * catalog permission to `admin` so the god-tier role stays complete when
 * new permissions land.
 */
class RbacPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PermissionCatalog::all() as $row) {
            Permission::updateOrCreate(
                ['key' => $row['key']],
                [
                    'module' => $row['module'],
                    'name_th' => $row['name_th'],
                    'name_en' => $row['name_en'],
                    'description' => $row['description'],
                ],
            );
        }

        // Grant EVERY permission to the `admin` role. super_admin bypasses
        // via the Gate::before hook and doesn't need a grant table entry,
        // but writing them here anyway makes the UI display "all boxes ticked"
        // when someone opens super_admin (locked / read-only for those two).
        $adminRole = Role::query()->where('key', 'admin')->first();
        $superAdminRole = Role::query()->where('key', 'super_admin')->first();
        $allPermissionIds = Permission::query()->pluck('id')->all();
        if ($adminRole !== null) {
            $adminRole->permissions()->sync($allPermissionIds);
        }
        if ($superAdminRole !== null) {
            $superAdminRole->permissions()->sync($allPermissionIds);
        }

        $financeRole = Role::query()->where('key', 'finance')->first();
        if ($financeRole !== null) {
            $financeRole->permissions()->syncWithoutDetaching(
                Permission::query()
                    ->where(fn ($q) => $q->where('key', 'like', 'payouts.%')->orWhere('key', 'like', 'receipts.%')->orWhere('key', 'like', 'payments.%'))
                    // payouts.override forces a payout past the eligibility gates —
                    // reserve it for wildcard (admin) roles, not finance operators.
                    ->where('key', '!=', 'payouts.override')
                    ->pluck('id')->all()
            );
        }

        foreach (['sales_support', 'operations'] as $staffKey) {
            $staffRole = Role::query()->where('key', $staffKey)->first();
            if ($staffRole !== null) {
                $staffRole->permissions()->syncWithoutDetaching(
                    Permission::query()->where('key', 'payments.record')->pluck('id')->all()
                );
                // Support cases are these roles' core job — running the
                // quotation-shopping desk. Without this they'd get a 403 on
                // every endpoint of the module they're meant to live in.
                $staffRole->permissions()->syncWithoutDetaching(
                    Permission::query()->where('module', 'support_cases')->pluck('id')->all()
                );
                // Campaigns — the "ทีมแคมเปญ" day job: read the board, chase
                // agents who are close to target, log the calls. Deliberately
                // NOT granted here: approve/publish/terminate (a separate
                // approver must hold those — the spec forbids self-approval),
                // contact.view (phone numbers are a privacy tick), and the
                // rewards.* / accounting.* ticks (fulfilment + finance).
                $staffRole->permissions()->syncWithoutDetaching(
                    Permission::query()->whereIn('key', [
                        'campaigns.view',
                        'campaigns.create',
                        'campaigns.edit',
                        'campaigns.products.select',
                        'campaigns.audience.edit',
                        'campaigns.submit',
                        'campaigns.audience.view',
                        'campaigns.performance.view',
                        'campaigns.jobs.view',
                        'campaigns.calls.view',
                        'campaigns.calls.write',
                    ])->pluck('id')->all()
                );
            }
        }

        // Finance sees the reward accounting side only — no campaign editing,
        // no phone numbers, no status changes.
        if ($financeRole !== null) {
            $financeRole->permissions()->syncWithoutDetaching(
                Permission::query()->whereIn('key', [
                    'campaigns.view',
                    'campaigns.rewards.view',
                    'campaigns.accounting.view',
                    'campaigns.accounting.export',
                ])->pluck('id')->all()
            );
        }

        $executiveRole = Role::query()->where('key', 'executive')->first();
        if ($executiveRole !== null) {
            $executiveRole->permissions()->syncWithoutDetaching(
                Permission::query()->where('key', 'receipts.view')->pluck('id')->all()
            );
        }

        // Agent baseline. Idempotent — attach if missing.
        $agentRole = Role::query()->where('key', 'agent')->first();
        if ($agentRole !== null) {
            $portalPermIds = Permission::query()
                ->whereIn('key', ['portal.view', 'portal.update_profile'])
                ->pluck('id')
                ->all();
            $agentRole->permissions()->syncWithoutDetaching($portalPermIds);
        }
    }
}
