<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

/**
 * POST /admin/users — an admin creates a login user and assigns its role in a
 * single step (the feature the Access Control "สร้างผู้ใช้" button drives).
 */
class CreateUserTest extends TestCase
{
    use BuildsPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacPermissionSeeder::class);
        $this->buildFixtures();
    }

    private function adminUser(): User
    {
        $u = User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Admin', 'email' => 'admin-'.uniqid().'@example.test',
            'password' => Hash::make('secret-pass'), 'role' => 'admin',
            'role_id' => Role::query()->where('key', 'admin')->value('id'), 'locale' => 'th', 'active' => true,
        ]);

        return $u;
    }

    public function test_admin_creates_a_user_with_a_role(): void
    {
        Sanctum::actingAs($this->adminUser());
        $roleId = Role::query()->where('key', 'finance')->value('id');

        $res = $this->postJson('/api/v1/admin/users', [
            'name' => 'เจ้าหน้าที่ใหม่',
            'email' => 'newstaff@example.test',
            'password' => 'InitPass123',
            'roleId' => $roleId,
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.name', 'เจ้าหน้าที่ใหม่')
            ->assertJsonPath('data.email', 'newstaff@example.test')
            ->assertJsonPath('data.roleKey', 'finance')
            ->assertJsonPath('data.active', true);

        $user = User::query()->where('email', 'newstaff@example.test')->first();
        $this->assertNotNull($user);
        $this->assertSame((int) $roleId, (int) $user->role_id);
        $this->assertSame('finance', $user->role, 'legacy role string column kept in sync');
        $this->assertSame((int) $this->tenant->id, (int) $user->tenant_id, 'scoped to the admin tenant');
        $this->assertTrue(Hash::check('InitPass123', $user->password), 'password is hashed');
    }

    public function test_duplicate_email_within_tenant_is_rejected(): void
    {
        Sanctum::actingAs($this->adminUser());
        $roleId = Role::query()->where('key', 'finance')->value('id');

        User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Existing', 'email' => 'dupe@example.test',
            'password' => Hash::make('x'), 'role' => 'finance', 'role_id' => $roleId, 'active' => true,
        ]);

        $this->postJson('/api/v1/admin/users', [
            'name' => 'Another', 'email' => 'dupe@example.test', 'password' => 'InitPass123', 'roleId' => $roleId,
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_short_password_is_rejected(): void
    {
        Sanctum::actingAs($this->adminUser());
        $roleId = Role::query()->where('key', 'finance')->value('id');

        $this->postJson('/api/v1/admin/users', [
            'name' => 'Weak', 'email' => 'weak@example.test', 'password' => 'short', 'roleId' => $roleId,
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_non_admin_cannot_create_a_user(): void
    {
        // A user whose role has no admin.users permission.
        $nonAdmin = User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Agent', 'email' => 'agent-'.uniqid().'@example.test',
            'password' => Hash::make('secret-pass'), 'role' => 'agent',
            'role_id' => Role::query()->where('key', 'agent')->value('id'), 'active' => true,
        ]);
        Sanctum::actingAs($nonAdmin);

        $this->postJson('/api/v1/admin/users', [
            'name' => 'Nope', 'email' => 'nope@example.test', 'password' => 'InitPass123',
            'roleId' => Role::query()->where('key', 'finance')->value('id'),
        ])->assertForbidden();
    }
}
