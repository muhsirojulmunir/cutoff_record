<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class InstantOrderAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_pending_instant_orders_on_cutoff_page_and_polling_endpoint(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'Admin'], ['description' => 'Admin']);
        $admin = User::create([
            'name'     => 'Admin Instan',
            'email'    => 'admin-instant@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ]);

        $picGudangRole = Role::firstOrCreate(['name' => 'PIC Gudang'], ['description' => 'PIC Gudang']);
        $picGudang = User::create([
            'name'     => 'PIC Gudang',
            'email'    => 'pic-gudang@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $picGudangRole->id,
            'status'   => 'active',
        ]);

        $direkturRole = Role::firstOrCreate(['name' => 'Direktur'], ['description' => 'Direktur']);
        $direktur = User::create([
            'name'     => 'Direktur',
            'email'    => 'direktur@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $direkturRole->id,
            'status'   => 'active',
        ]);

        $shopeeAcc = ShopeeAccount::create(['account_name' => 'Shopee Instan']);
        $tiktokAcc = TiktokAccount::create([
            'account_name'      => 'Tiktok Instan',
            'app_key'           => 'k',
            'app_secret'        => 's',
            'shop_id'           => 'shop1',
            'shop_cipher'       => 'c1',
            'access_token'      => 'tok',
            'refresh_token'     => 'ref',
            'token_expires_at'  => now()->addDay(),
            'connection_status' => 'connected',
            'status'            => 'active',
        ]);

        $now = now('Asia/Jakarta');

        // 1. Shopee Instan belum diproses -> WAJIB muncul
        ShopeeOrder::create([
            'shopee_account_id' => $shopeeAcc->id,
            'order_sn'          => 'SH-INSTANT-01',
            'order_status'      => 'READY_TO_SHIP',
            'shipping_carrier'  => 'SPX Instant',
            'buyer_username'    => 'pembeli_cepat',
            'order_created_at'  => $now->copy()->subMinutes(10),
            'ship_by_date'      => $now->copy()->addMinutes(50),
            'items_json'        => [[
                'item_name'                => 'Sepatu Motobike',
                'model_name'               => 'Navy, 28',
                'model_quantity_purchased' => 2,
            ]],
        ]);

        // 2. Shopee Reguler -> dikecualikan
        ShopeeOrder::create([
            'shopee_account_id' => $shopeeAcc->id,
            'order_sn'          => 'SH-REGULER-02',
            'order_status'      => 'READY_TO_SHIP',
            'shipping_carrier'  => 'SPX Hemat',
            'order_created_at'  => $now->copy()->subMinutes(5),
        ]);

        // 3. Shopee Instan sudah diproses -> dikecualikan
        ShopeeOrder::create([
            'shopee_account_id'    => $shopeeAcc->id,
            'order_sn'             => 'SH-INSTANT-DONE',
            'order_status'         => 'PROCESSED',
            'shipping_carrier'     => 'SPX Instant',
            'shipping_arranged_at' => $now,
        ]);

        // 4. TikTok Instan belum diproses -> WAJIB muncul (lebih mendesak karena ship_by_date lebih dekat)
        TiktokOrder::create([
            'tiktok_account_id' => $tiktokAcc->id,
            'order_sn'          => 'TT-INSTANT-01',
            'order_status'      => 'AWAITING_SHIPMENT',
            'shipping_carrier'  => 'GrabExpress Instant',
            'buyer_username'    => 'tt_buyer',
            'order_created_at'  => $now->copy()->subMinutes(20),
            'ship_by_date'      => $now->copy()->addMinutes(20),
            'items_json'        => [[
                'item_name'  => 'Sepatu Blanco',
                'model_name' => 'Hitam, 40',
                'quantity'   => 1,
            ]],
        ]);

        // Inertia prop tersedia saat Admin membuka Pesanan Cut Off
        $this->actingAs($admin)
            ->get('/cut-off-orders')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('CutOff/Index')
                ->where('instantOrders.total', 2)
                ->where('instantOrders.shopee_count', 1)
                ->where('instantOrders.tiktok_count', 1)
                ->where('instantOrders.items.0.order_sn', 'TT-INSTANT-01')
                ->where('instantOrders.items.0.product_summary', 'Sepatu Blanco · Hitam, 40')
                ->where('instantOrders.items.1.order_sn', 'SH-INSTANT-01')
                ->where('instantOrders.items.1.total_qty', 2)
            );

        // Endpoint polling JSON bekerja untuk PIC Gudang
        $this->actingAs($picGudang)
            ->getJson('/instant-orders/alerts')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('shopee_count', 1)
            ->assertJsonPath('tiktok_count', 1);

        // Role Direktur (non-operasional) tidak menerima alert order Instan
        $this->actingAs($direktur)
            ->getJson('/instant-orders/alerts')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'items');
    }
}
