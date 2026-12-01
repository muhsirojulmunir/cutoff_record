<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CreativeRoleAndUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_locks_out_after_five_failed_attempts_for_60_seconds(): void
    {
        $role = Role::firstOrCreate(['name' => 'Admin']);
        User::create([
            'name'     => 'Admin Lockout',
            'email'    => 'adminlock@test.local',
            'password' => Hash::make('SecretPass123!'),
            'role_id'  => $role->id,
            'status'   => 'active',
        ]);

        RateLimiter::clear('adminlock@test.local|127.0.0.1');

        for ($i = 1; $i <= 5; $i++) {
            $resp = $this->post('/login', [
                'username' => 'adminlock@test.local',
                'password' => 'wrong-password-' . $i,
            ]);
            $resp->assertSessionHasErrors('username');
            $msg = session('errors')->first('username');

            if ($i === 4) {
                $this->assertStringContainsString('Peringatan: sekali lagi salah akan tidak bisa login', $msg);
            } elseif ($i === 5) {
                $this->assertStringContainsString('maksimal 5x', $msg);
                $this->assertMatchesRegularExpression('/coba lagi dalam \d+ detik/i', $msg);
            }

            $this->assertGuest();
        }

        // Percobaan ke-6 meskipun password benar tetap ditolak selama masa tunggu 60 detik
        $blocked = $this->post('/login', [
            'username' => 'adminlock@test.local',
            'password' => 'SecretPass123!',
        ]);
        $blocked->assertSessionHasErrors('username');
        $errorMsg = session('errors')->first('username');
        $this->assertStringContainsString('maksimal 5x', $errorMsg);
        $this->assertGuest();
    }

    public function test_sheet_api_and_cron_endpoints_reject_missing_or_default_tokens(): void
    {
        config(['services.cron.sync_token' => 'tok_rahasiaku_998877']);

        // Tanpa token harus 403 (dulu lolos karena bug if ($token && ...))
        $this->postJson('/api/cutoff/sync-sheet', [
            'order_number' => 'FAKE-1',
        ])->assertForbidden();

        $this->getJson('/api/cutoff/export-sheet')->assertForbidden();
        $this->getJson('/cron/cutoff-sync')->assertForbidden();
        $this->getJson('/cron/shopee-products-sync')->assertForbidden();
        $this->getJson('/cron/tiktok-products-sync')->assertForbidden();
        $this->getJson('/cron/shopee-auto-boost')->assertForbidden();
        $this->getJson('/system/migrate')->assertForbidden();

        // Token lama hardcoded di source code tidak boleh tembus lagi
        $this->getJson('/cron/cutoff-sync/recordsh_cutoff_sync_2026')->assertForbidden();
        $this->getJson('/api/cutoff/export-sheet?token=recordsh_cutoff_sync_2026')->assertForbidden();

        // Dengan token valid diizinkan
        $this->getJson('/api/cutoff/export-sheet?token=tok_rahasiaku_998877')->assertOk();
    }

    public function test_unauthorized_role_cannot_access_or_clear_stock_modules(): void
    {
        $kreatifRole = Role::firstOrCreate(['name' => 'Kreatif']);
        $kreatifUser = User::create([
            'name'     => 'Kreatif User',
            'email'    => 'kreatif@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $kreatifRole->id,
            'status'   => 'active',
        ]);

        $this->actingAs($kreatifUser)->get('/master-stock')->assertForbidden();
        $this->actingAs($kreatifUser)->postJson('/master-stock/clear', ['warehouse' => 'ALL'])->assertForbidden();
        $this->actingAs($kreatifUser)->get('/shopee-products')->assertForbidden();
        $this->actingAs($kreatifUser)->get('/tiktok-products')->assertForbidden();
    }

    public function test_non_super_admin_cannot_escalate_to_or_modify_super_admin(): void
    {
        $superRole = Role::firstOrCreate(['name' => 'Super Admin']);
        $adminRole = Role::firstOrCreate(['name' => 'Admin']);

        $perms = collect(['user.view', 'user.create', 'user.edit', 'user.delete'])
            ->map(fn ($name) => Permission::firstOrCreate(['name' => $name], ['description' => $name])->id)
            ->all();
        $adminRole->permissions()->sync($perms);

        $superUser = User::create([
            'name'     => 'Root Super Admin',
            'email'    => 'root@test.local',
            'password' => Hash::make('RootSecret123!'),
            'role_id'  => $superRole->id,
            'status'   => 'active',
        ]);

        $adminUser = User::create([
            'name'     => 'Sub Admin',
            'email'    => 'subadmin@test.local',
            'password' => Hash::make('SubSecret123!'),
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ]);

        // Admin mencoba membuat user baru dengan role Super Admin -> 403
        $this->actingAs($adminUser)->post('/users', [
            'name'     => 'Rogue Admin',
            'email'    => 'rogue@test.local',
            'password' => 'password123',
            'role_id'  => $superRole->id,
            'status'   => 'active',
        ])->assertForbidden();

        // Admin mencoba mengganti password akun Super Admin -> 403
        $this->actingAs($adminUser)->put("/users/{$superUser->id}", [
            'name'     => 'Root Super Admin',
            'email'    => 'root@test.local',
            'password' => 'hacked123',
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ])->assertForbidden();
    }

    public function test_seeder_does_not_overwrite_existing_user_password_and_oauth_callbacks_require_auth(): void
    {
        $kreatifRole = Role::firstOrCreate(['name' => 'Kreatif']);
        $user = User::updateOrCreate(
            ['email' => 'kreatif'],
            [
                'name'     => 'Tim Kreatif',
                'password' => Hash::make('CustomChangedPassword!99'),
                'role_id'  => $kreatifRole->id,
                'status'   => 'inactive',
            ]
        );

        $this->seed(CreativeRoleAndUserSeeder::class);

        $user->refresh();
        $this->assertTrue(Hash::check('CustomChangedPassword!99', $user->password));
        $this->assertEquals('inactive', $user->status);

        // Callback OAuth wajib login, pengunjung anonim diarahkan ke /login
        $this->get('/marketplace/shopee/callback?code=abc&shop_id=123')->assertRedirect(route('login'));
        $this->get('/marketplace/tiktok/callback?code=abc')->assertRedirect(route('login'));
    }
}
