<?php

namespace Tests\Feature;

use App\Models\DownloadedWaybill;
use App\Models\Role;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use App\Models\User;
use App\Services\WaybillArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WaybillHistorySearchTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(
            ['name' => 'Super Admin'],
            ['description' => 'Akses penuh sistem']
        );

        $this->superAdmin = User::create([
            'name'     => 'Super Admin',
            'email'    => 'admin@waybill-search.test',
            'password' => Hash::make('password'),
            'role_id'  => $role->id,
            'status'   => 'active',
        ]);
    }

    public function test_waybill_history_searches_by_order_sn_tracking_number_and_buyer_username(): void
    {
        $now = now('Asia/Jakarta');

        $shopeeAccount = ShopeeAccount::create([
            'account_name'      => 'RecordShoesShopee',
            'shop_id'           => 124788976,
            'partner_id'        => 2001,
            'partner_key'       => 'test_key',
            'access_token'      => 'test_tok',
            'refresh_token'     => 'test_ref',
            'token_expires_at'  => now()->addDay(),
            'connection_status' => 'connected',
            'status'            => 'active',
        ]);

        ShopeeOrder::create([
            'shopee_account_id' => $shopeeAccount->id,
            'order_sn'          => '261203MATCH01',
            'tracking_number'   => 'SPXID06198964931C',
            'buyer_username'    => 'basmabashay',
            'order_status'      => 'PROCESSED',
            'order_created_at'  => $now,
        ]);

        ShopeeOrder::create([
            'shopee_account_id' => $shopeeAccount->id,
            'order_sn'          => '261203OTHER02',
            'tracking_number'   => 'SPXID99999999999X',
            'buyer_username'    => 'pembeli_lain',
            'order_status'      => 'PROCESSED',
            'order_created_at'  => $now,
        ]);

        $tiktokAccount = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'app_key'           => 'tt_key',
            'app_secret'        => 'tt_sec',
            'shop_id'           => 'tt_shop_search',
            'shop_cipher'       => 'tt_cipher',
            'access_token'      => 'tt_tok',
            'refresh_token'     => 'tt_ref',
            'token_expires_at'  => now()->addDay(),
            'connection_status' => 'connected',
            'status'            => 'active',
        ]);

        TiktokOrder::create([
            'tiktok_account_id' => $tiktokAccount->id,
            'order_sn'          => '579000111222',
            'tracking_number'   => 'ID260815193684U',
            'buyer_username'    => 'dinnara23',
            'order_status'      => 'AWAITING_COLLECTION',
            'order_created_at'  => $now,
        ]);

        app(WaybillArchiveService::class)->ensureSchema();

        DownloadedWaybill::create([
            'channel'            => 'shopee',
            'file_name'          => 'RESI_SHOPEE_MASSAL_2PESANAN_20261203.pdf',
            'file_path'          => 'waybills/shopee/test1.pdf',
            'file_size'          => 1024,
            'order_count'        => 2,
            'order_sns'          => ['261203FIRST00', '261203MATCH01'],
            'downloaded_by'      => $this->superAdmin->id,
            'downloaded_by_name' => 'Super Admin',
            'downloaded_at'      => $now,
            'expires_at'         => $now->copy()->addDays(90),
        ]);

        DownloadedWaybill::create([
            'channel'            => 'shopee',
            'file_name'          => 'RESI_SHOPEE_261203OTHER02.pdf',
            'file_path'          => 'waybills/shopee/test2.pdf',
            'file_size'          => 1024,
            'order_count'        => 1,
            'order_sns'          => ['261203OTHER02'],
            'downloaded_by'      => $this->superAdmin->id,
            'downloaded_by_name' => 'Super Admin',
            'downloaded_at'      => $now->copy()->subMinute(),
            'expires_at'         => $now->copy()->addDays(90),
        ]);

        DownloadedWaybill::create([
            'channel'            => 'tiktok',
            'file_name'          => 'RESI_TIKTOK_579000111222.pdf',
            'file_path'          => 'waybills/tiktok/test1.pdf',
            'file_size'          => 1024,
            'order_count'        => 1,
            'order_sns'          => ['579000111222'],
            'downloaded_by'      => $this->superAdmin->id,
            'downloaded_by_name' => 'Super Admin',
            'downloaded_at'      => $now,
            'expires_at'         => $now->copy()->addDays(90),
        ]);

        // 1. Cari pakai No. Resi Kurir (tracking_number) Shopee
        $this->actingAs($this->superAdmin)
            ->getJson('/shopee-orders/waybill-history?search=SPXID06198964931C')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.file_name', 'RESI_SHOPEE_MASSAL_2PESANAN_20261203.pdf');

        // 2. Cari pakai nama pembeli Shopee
        $this->actingAs($this->superAdmin)
            ->getJson('/shopee-orders/waybill-history?search=basmabashay')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.file_name', 'RESI_SHOPEE_MASSAL_2PESANAN_20261203.pdf');

        // 3. Cari pakai potongan Order SN
        $this->actingAs($this->superAdmin)
            ->getJson('/shopee-orders/waybill-history?search=MATCH01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.file_name', 'RESI_SHOPEE_MASSAL_2PESANAN_20261203.pdf');

        // 4. Cari pakai No. Resi Kurir TikTok
        $this->actingAs($this->superAdmin)
            ->getJson('/tiktok-orders/waybill-history?search=ID260815193684U')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.file_name', 'RESI_TIKTOK_579000111222.pdf');

        // 5. Tanpa search tetap mengembalikan semua riwayat aktif channel masing-masing
        $this->actingAs($this->superAdmin)
            ->getJson('/shopee-orders/waybill-history')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
