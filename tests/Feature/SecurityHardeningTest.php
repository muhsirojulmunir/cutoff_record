<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CreativeRoleAndUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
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

        $throttleKey = 'adminlock@test.local|127.0.0.1';
        Cache::forget("login_attempts:{$throttleKey}");
        Cache::forget("login_lock_until:{$throttleKey}");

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
                // Penalti penuh 60 detik dihitung sejak salah ke-5
                $this->assertStringContainsString('dalam 60 detik.', $msg);
            }

            $this->assertGuest();
        }

        // Meskipun halaman /login di-refresh, penalti tetap aktif dan dikirim ke frontend
        $refreshResp = $this->get('/login')->assertOk();
        $refreshResp->assertInertia(fn ($page) => $page
            ->component('Auth/Login')
            ->where('initialLockout.username', 'adminlock@test.local')
            ->where('initialLockout.seconds', fn ($s) => $s >= 58 && $s <= 60)
        );

        // Percobaan ke-6 saat masih terkunci meskipun password benar tetap ditolak
        $blocked = $this->post('/login', [
            'username' => 'adminlock@test.local',
            'password' => 'SecretPass123!',
        ]);
        $blocked->assertSessionHasErrors('username');
        $this->assertGuest();

        // Simulasikan 60 detik sudah lewat, lalu gagal lagi -> penalti naik jadi 120 detik (2 menit)
        Cache::forget("login_lock_until:{$throttleKey}");
        $sixthFail = $this->post('/login', [
            'username' => 'adminlock@test.local',
            'password' => 'still-wrong',
        ]);
        $sixthFail->assertSessionHasErrors('username');
        $this->assertStringContainsString('dalam 120 detik.', session('errors')->first('username'));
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

        // Dengan token valid diizinkan & menyertakan jl_number serta urutan SH -> jeda -> TT
        $today = now('Asia/Jakarta')->toDateString();
        $yesterday = now('Asia/Jakarta')->subDay()->toDateString();

        \App\Models\CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-YEST-1',
            'jl_number'    => 'JL/00100549',
            'order_date'   => $yesterday . ' 10:00:00',
            'processed_at' => $yesterday . ' 10:05:00',
            'qty'          => 1,
        ]);
        \App\Models\CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-EXP-1',
            'jl_number'    => 'JL/00100550',
            'order_date'   => $today . ' 10:00:00',
            'processed_at' => $today . ' 10:05:00',
            'qty'          => 1,
        ]);
        \App\Models\CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-EXP-1',
            'jl_number'    => 'JL/00100551',
            'order_date'   => $today . ' 10:10:00',
            'processed_at' => $today . ' 10:15:00',
            'qty'          => 1,
        ]);

        $this->getJson("/api/cutoff/export-sheet?token=tok_rahasiaku_998877&date={$today}")
            ->assertOk()
            ->assertJsonPath('rows.0.toko', 'SH')
            ->assertJsonPath('rows.0.jl_number', 'JL/00100550')
            ->assertJsonPath('rows.1.is_separator', true)
            ->assertJsonPath('rows.2.toko', 'TT')
            ->assertJsonPath('rows.2.jl_number', 'JL/00100551')
            ->assertJsonPath('recent_jl_map.SH-YEST-1', 'JL/00100549')
            ->assertJsonPath('recent_jl_map.SH-EXP-1', 'JL/00100550');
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
