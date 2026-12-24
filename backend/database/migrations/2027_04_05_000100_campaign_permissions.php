<?php

declare(strict_types=1);

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Campaign module — permission rows + role grants (module shell, step 2).
 *
 * The 24 ticks mirror `IHOS_Campaign_Spec_V2.docx` §03 one-for-one. They also
 * live in App\Rbac\PermissionCatalog (the real source of truth, upserted by
 * RbacPermissionSeeder on every deploy) — this migration exists only so the
 * rows and grants appear immediately on an environment that has already been
 * seeded, without waiting for the next seeder run. Both paths are idempotent.
 *
 * Grants deliberately withheld from sales_support / operations:
 *   • approve / publish / terminate — the spec requires a separate approver and
 *     forbids approving your own campaign, so these belong to a manager role.
 *   • contact.view — phone numbers are a privacy tick, granted per-person.
 *   • rewards.* / accounting.* — fulfilment and finance, not the campaign desk.
 *
 * No schema changes here; campaign tables land in a later migration.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        // จัดทำแคมเปญ
        ['key' => 'campaigns.view',              'module' => 'campaigns', 'name_th' => 'ดูรายการและรายละเอียดแคมเปญ',          'name_en' => 'View campaigns'],
        ['key' => 'campaigns.create',            'module' => 'campaigns', 'name_th' => 'สร้างแคมเปญและบันทึกร่าง',              'name_en' => 'Create campaigns'],
        ['key' => 'campaigns.edit',              'module' => 'campaigns', 'name_th' => 'แก้ไขข้อมูลในแบบร่าง',                  'name_en' => 'Edit campaign drafts'],
        ['key' => 'campaigns.products.select',   'module' => 'campaigns', 'name_th' => 'เลือกผลิตภัณฑ์ที่เข้าร่วม',              'name_en' => 'Select campaign products'],
        ['key' => 'campaigns.audience.edit',     'module' => 'campaigns', 'name_th' => 'กำหนดผู้เห็นการ์ดในแบบร่าง',             'name_en' => 'Set campaign audience'],
        ['key' => 'campaigns.submit',            'module' => 'campaigns', 'name_th' => 'ส่งแคมเปญขออนุมัติ',                    'name_en' => 'Submit for approval'],
        // อนุมัติและเผยแพร่
        ['key' => 'campaigns.return',            'module' => 'campaigns', 'name_th' => 'ส่งกลับให้แก้ไข',                       'name_en' => 'Return for revision'],
        ['key' => 'campaigns.approve',           'module' => 'campaigns', 'name_th' => 'อนุมัติแคมเปญ',                         'name_en' => 'Approve campaigns'],
        ['key' => 'campaigns.publish',           'module' => 'campaigns', 'name_th' => 'เผยแพร่แคมเปญที่อนุมัติแล้ว',            'name_en' => 'Publish campaigns'],
        ['key' => 'campaigns.audience.add',      'module' => 'campaigns', 'name_th' => 'เพิ่มผู้เห็นการ์ดหลังเผยแพร่',           'name_en' => 'Add audience after publish'],
        ['key' => 'campaigns.terminate',         'module' => 'campaigns', 'name_th' => 'ยุติแคมเปญก่อนกำหนด',                   'name_en' => 'Terminate early'],
        ['key' => 'campaigns.audit.view',        'module' => 'campaigns', 'name_th' => 'ดูประวัติการเปลี่ยนแปลง',                'name_en' => 'View change history'],
        // ผลงานและการติดตาม
        ['key' => 'campaigns.audience.view',     'module' => 'campaigns', 'name_th' => 'ดูรายชื่อผู้เห็นการ์ดและสถานะเข้าร่วม',    'name_en' => 'View audience & join status'],
        ['key' => 'campaigns.performance.view',  'module' => 'campaigns', 'name_th' => 'ดูสรุปผลงานและอันดับรายตัวแทน',          'name_en' => 'View performance & ranking'],
        ['key' => 'campaigns.jobs.view',         'module' => 'campaigns', 'name_th' => 'ดูรายการงานที่ใช้คำนวณยอด',               'name_en' => 'View qualifying jobs'],
        ['key' => 'campaigns.contact.view',      'module' => 'campaigns', 'name_th' => 'ดูเบอร์โทรและกดโทรหาตัวแทน',              'name_en' => 'View phone & click-to-call'],
        ['key' => 'campaigns.calls.view',        'module' => 'campaigns', 'name_th' => 'ดูประวัติการติดตาม',                     'name_en' => 'View follow-up history'],
        ['key' => 'campaigns.calls.write',       'module' => 'campaigns', 'name_th' => 'บันทึกผลการโทรและนัดติดตาม',              'name_en' => 'Record calls & follow-ups'],
        // รางวัลและบัญชี
        ['key' => 'campaigns.rewards.view',      'module' => 'campaigns', 'name_th' => 'ดูรายการคำขอแลกรางวัล',                  'name_en' => 'View reward requests'],
        ['key' => 'campaigns.rewards.verify',    'module' => 'campaigns', 'name_th' => 'ตรวจสอบสิทธิ์และยืนยันคำขอ',              'name_en' => 'Verify reward requests'],
        ['key' => 'campaigns.rewards.hold',      'module' => 'campaigns', 'name_th' => 'พักการจัดส่งเพื่อตรวจสอบ',                'name_en' => 'Hold reward delivery'],
        ['key' => 'campaigns.rewards.deliver',   'module' => 'campaigns', 'name_th' => 'บันทึกการส่งมอบและเลขติดตาม',             'name_en' => 'Record reward delivery'],
        ['key' => 'campaigns.accounting.view',   'module' => 'campaigns', 'name_th' => 'ดูข้อมูลรางวัลสำหรับทำบัญชี',              'name_en' => 'View reward accounting'],
        ['key' => 'campaigns.accounting.export', 'module' => 'campaigns', 'name_th' => 'ส่งออกข้อมูลรางวัลสำหรับทำบัญชี',          'name_en' => 'Export reward accounting'],
    ];

    /** Staff desk: build + watch + chase. No approve/publish/phone/rewards. */
    private const DESK_KEYS = [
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
    ];

    private const FINANCE_KEYS = [
        'campaigns.view',
        'campaigns.rewards.view',
        'campaigns.accounting.view',
        'campaigns.accounting.export',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $row) {
            if (DB::table('permissions')->where('key', $row['key'])->exists()) {
                DB::table('permissions')->where('key', $row['key'])->update($row + ['updated_at' => $now]);
            } else {
                DB::table('permissions')->insert($row + ['description' => null, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        $allKeys = array_column(self::PERMISSIONS, 'key');
        $grants = [
            // Wildcard roles bypass the Gate anyway, but the rows make the
            // /admin/access matrix render "all ticked" for them.
            'super_admin' => $allKeys,
            'admin' => $allKeys,
            'sales_support' => self::DESK_KEYS,
            'operations' => self::DESK_KEYS,
            'finance' => self::FINANCE_KEYS,
        ];

        foreach ($grants as $roleKey => $keys) {
            $roleId = DB::table('roles')->where('key', $roleKey)->value('id');
            if ($roleId === null) {
                continue;
            }
            foreach (DB::table('permissions')->whereIn('key', $keys)->pluck('id') as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        try {
            app(Rbac::class)->invalidateAll();
        } catch (\Throwable) {
            // Cache store may be unavailable during a fresh migrate; the 5-min
            // TTL expires on its own.
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('key', array_column(self::PERMISSIONS, 'key'))->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('user_permission_overrides')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        try {
            app(Rbac::class)->invalidateAll();
        } catch (\Throwable) {
        }
    }
};
