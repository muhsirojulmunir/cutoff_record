<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\Role;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use App\Models\ShopeeProduct;
use App\Models\TiktokAccount;
use App\Models\User;
use App\Services\ShopeeOrderService;
use App\Services\TiktokSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class CutOffSyncFromSheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_from_sheet_does_not_overwrite_processed_at_or_existing_fields(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $yesterday = now('Asia/Jakarta')->subDay()->format('Y-m-d');
        $originalProcessedAt = $yesterday . ' 14:20:00';

        CutOffOrder::create([
            'channel'        => 'SH',
            'order_number'   => '261130NGGXJ42T',
            'order_date'     => '2026-11-30 10:00:00',
            'processed_at'   => $originalProcessedAt,
            'product_name'   => 'MOTOBIKE SITRUN BIRU,26 (15cm)',
            'sku_utama'      => 'RECORD-SPK19-SB-26_01225426',
            'qty'            => 1,
            'order_status'   => 'Dikirim',
            'est_net_income' => 134299,
        ]);

        // Simulasi sheet mengedit/mengirim ulang baris pesanan lama hanya dengan tanggal sheet & JL
        $this->postJson('/api/cutoff/sync-sheet', [
            'secret_token' => 'tok_sheet_test_123',
            'rows'         => [[
                'order_number' => '261130NGGXJ42T',
                'order_date'   => '01-12-26',
                'channel'      => 'SH',
                'jl_number'    => 'JL/00100592',
            ]],
        ])->assertOk();

        $order = CutOffOrder::where('order_number', '261130NGGXJ42T')->firstOrFail();

        // processed_at harus tetap kemarin 14:20:00, TIDAK berubah jadi hari ini
        $this->assertEquals($originalProcessedAt, $order->processed_at->format('Y-m-d H:i:s'));
        $this->assertEquals('JL/00100592', $order->jl_number);
        $this->assertEquals('Dikirim', $order->order_status);
        $this->assertEquals(134299, (float) $order->est_net_income);
        $this->assertEquals('MOTOBIKE SITRUN BIRU,26 (15cm)', $order->product_name);
    }

    public function test_new_historical_order_from_sheet_uses_its_date_for_processed_at(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $this->postJson('/api/cutoff/sync-sheet', [
            'secret_token' => 'tok_sheet_test_123',
            'rows'         => [[
                'order_number' => 'SH-HIST-01',
                'order_date'   => '01-12-26',
                'channel'      => 'SH',
                'product_name' => 'SEPATU TEST',
                'qty'          => 1,
            ]],
        ])->assertOk();

        $order = CutOffOrder::where('order_number', 'SH-HIST-01')->firstOrFail();
        $this->assertEquals('2026-12-01', $order->order_date->format('Y-m-d'));
        $this->assertEquals('2026-12-01 00:00:00', $order->processed_at->format('Y-m-d H:i:s'));
    }

    public function test_repair_migration_restores_overwritten_processed_at_from_shipping_arranged_at(): void
    {
        $account = ShopeeAccount::create(['account_name' => 'Shopee Test']);

        ShopeeOrder::create([
            'shopee_account_id'    => $account->id,
            'order_sn'             => '261130NGGXJ42T',
            'order_status'         => 'SHIPPED',
            'order_created_at'     => '2026-11-30 10:00:00',
            'shipping_arranged_at' => '2026-12-01 11:15:00',
        ]);

        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => '261130NGGXJ42T',
            'order_date'   => '2026-11-30 10:00:00',
            'processed_at' => '2026-12-02 16:27:00', // tanggal meloncat karena bug lama
            'qty'          => 1,
            'order_status' => 'Dikirim',
        ]);

        $migration = require database_path('migrations/2026_12_02_163500_repair_cut_off_processed_at_from_shipping_arranged.php');
        $migration->up();

        $repaired = DB::table('cut_off_orders')->where('order_number', '261130NGGXJ42T')->first();
        $this->assertEquals('2026-12-01 11:15:00', $repaired->processed_at);
    }

    public function test_export_sheet_returns_variant_name_and_sanitized_package_count(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $today = now('Asia/Jakarta')->format('Y-m-d');

        CutOffOrder::create([
            'channel'        => 'SH',
            'order_number'   => '261203VAR001',
            'order_date'     => $today . ' 08:00:00',
            'processed_at'   => $today . ' 08:05:00',
            'product_name'   => 'RECORD NOVA KIDS FASHION Sepatu Lampu Anak',
            'variation_name' => 'JAYDEN HITAM PUTIH,35 (23CM)',
            'sku_utama'      => 'RECORD-JY-35',
            'qty'            => 1,
            'package_count'  => '11004764100721', // simulasi no resi nyasar di DB
            'order_status'   => 'Diproses',
            'est_net_income' => 134299,
        ]);

        $res = $this->getJson("/api/cutoff/export-sheet?token=tok_sheet_test_123&date={$today}")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $row = $res->json('rows.0');
        $this->assertSame('JAYDEN HITAM PUTIH,35 (23CM)', $row['nama_barang']);
        $this->assertSame('RECORD NOVA KIDS FASHION Sepatu Lampu Anak', $row['raw_product_name']);
        $this->assertSame('1', $row['paket_resi']);
        $this->assertEquals(134299, $row['est_bersih']);
    }

    public function test_refresh_single_order_fetches_escrow_and_keeps_package_count_numeric(): void
    {
        $account = ShopeeAccount::create([
            'account_name'      => 'Shopee Test Escrow',
            'shop_id'           => '889900',
            'partner_id'        => '1001',
            'partner_key'       => 'test_partner_key',
            'access_token'      => 'test_access_token',
            'status'            => 'active',
            'connection_status' => 'connected',
            'token_expires_at'  => now()->addHours(4),
        ]);

        $orderSn = '261203ESCROW01';

        Http::fake([
            '*/api/v2/order/get_order_detail*' => Http::response([
                'error'    => '',
                'response' => [
                    'order_list' => [[
                        'order_sn'         => $orderSn,
                        'order_status'     => 'PROCESSED',
                        'shipping_carrier' => 'Anteraja Reguler',
                        'payment_method'   => 'ShopeePay',
                        'total_amount'     => 190000,
                        'package_list'     => [[
                            'package_number'   => 'OFG-001',
                            'logistics_status' => 'LOGISTICS_REQUEST_CREATED',
                            'shipping_carrier' => 'Anteraja Reguler',
                        ]],
                        'item_list'        => [[
                            'item_id'                  => 10001,
                            'item_name'                => 'RECORD TUCSON SEPATU SEKOLAH',
                            'model_name'               => 'TUCSON HITAM,36',
                            'model_sku'                => 'RECORD-TC-36',
                            'model_quantity_purchased' => 1,
                            'model_discounted_price'   => 190000,
                        ]],
                    ]],
                ],
            ], 200),
            '*/api/v2/payment/get_escrow_detail*' => Http::response([
                'error'    => '',
                'response' => [
                    'order_sn'     => $orderSn,
                    'order_income' => [
                        'escrow_amount'       => 134300,
                        'voucher_from_seller' => 20000,
                    ],
                ],
            ], 200),
            '*/api/v2/logistics/get_tracking_number*' => Http::response([
                'error'    => '',
                'response' => [
                    'tracking_number' => '11004764100721',
                ],
            ], 200),
        ]);

        $service = app(ShopeeOrderService::class);
        $service->refreshSingleOrder($account, $orderSn);
        $service->fetchTrackingNumber($account, $orderSn, 'OFG-001');

        $cutOff = CutOffOrder::where('channel', 'SH')->where('order_number', $orderSn)->firstOrFail();

        // (190.000 - voucher 20.000) * 79% = 134.300 langsung terhitung saat diproses
        $this->assertEquals(134300.0, (float) $cutOff->est_net_income);
        $this->assertSame('TUCSON HITAM,36', $cutOff->variation_name);
        // package_count tetap '1', tidak tertimpa nomor resi 11004764100721
        $this->assertSame('1', (string) $cutOff->package_count);
    }

    public function test_export_sheet_only_includes_non_return_sh_and_tt_and_sync_rejects_shifted_jl_rows(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $today = now('Asia/Jakarta')->format('Y-m-d');

        // Simulasi sheet mengirim baris salah kolom (channel='1', order_number='JL/00100129') dan TEST-
        $this->postJson('/api/cutoff/sync-sheet', [
            'secret_token' => 'tok_sheet_test_123',
            'rows'         => [
                [
                    'order_number' => 'JL/00100129',
                    'order_date'   => $today,
                    'channel'      => '1',
                    'jl_number'    => '261125087E1984X',
                ],
                [
                    'order_number' => 'TEST-12345',
                    'order_date'   => $today,
                    'channel'      => 'TEST',
                ],
            ],
        ])->assertOk()->assertJsonPath('synced', 0);

        $this->assertDatabaseMissing('cut_off_orders', ['order_number' => 'JL/00100129']);
        $this->assertDatabaseMissing('cut_off_orders', ['order_number' => 'TEST-12345']);

        // Buat berbagai baris di DB: SH valid, TT valid, retur, manual/1
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => '261203VALIDSH1',
            'order_date'   => $today . ' 08:00:00',
            'processed_at' => $today . ' 08:05:00',
            'order_status' => 'Diproses',
            'qty'          => 1,
        ]);
        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => '587512345VALIDTT1',
            'order_date'   => $today . ' 08:10:00',
            'processed_at' => $today . ' 08:15:00',
            'order_status' => 'Menunggu Pickup',
            'qty'          => 1,
        ]);
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => '261125087E1984X',
            'order_date'   => $today . ' 08:20:00',
            'processed_at' => $today . ' 08:20:00',
            'order_status' => 'RJ (Retur)',
            'qty'          => 1,
        ]);
        CutOffOrder::create([
            'channel'      => '1',
            'order_number' => 'JL/00100129',
            'order_date'   => $today . ' 08:25:00',
            'processed_at' => $today . ' 08:25:00',
            'qty'          => 1,
        ]);

        $res = $this->getJson("/api/cutoff/export-sheet?token=tok_sheet_test_123&date={$today}")
            ->assertOk()
            ->assertJsonPath('total_orders', 2)
            ->assertJsonPath('total_sh', 1)
            ->assertJsonPath('total_tt', 1);

        $exportedOrderNos = collect($res->json('rows'))
            ->filter(fn ($r) => empty($r['is_separator']))
            ->pluck('no_pesanan')
            ->values()
            ->all();

        $this->assertSame(['261203VALIDSH1', '587512345VALIDTT1'], $exportedOrderNos);

        // Verifikasi migrasi membersihkan baris nyasar JL/00100129 dari DB
        $migration = require database_path('migrations/2026_12_03_100500_soft_delete_invalid_jl_sheet_rows_in_cut_off_orders.php');
        $migration->up();

        $this->assertSoftDeleted('cut_off_orders', ['order_number' => 'JL/00100129']);
        $this->assertDatabaseHas('cut_off_orders', ['order_number' => '261203VALIDSH1', 'deleted_at' => null]);
    }

    public function test_sync_shopee_affiliate_extension_maps_sku_and_preserves_existing_jl(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $account = ShopeeAccount::create(['account_name' => 'Shopee KOL Test']);
        ShopeeProduct::create([
            'shopee_account_id' => $account->id,
            'item_id'           => 29916454468,
            'model_id'          => 325635677246,
            'item_name'         => 'RECORD SUPER KIDS19',
            'model_name'        => 'MOTOBIKE NAVY,28 (17cm)',
            'sku'               => 'RECORD-SPK19-BA-28_01273728',
            'stock'             => 10,
            'price'             => 189999,
        ]);

        // Tanpa token harus 403
        $this->postJson('/api/cutoff/sync-shopee-affiliate', ['orders' => []])->assertForbidden();

        // Payload sesuai exact response free_sample/order_list Shopee
        $payload = [
            'secret_token' => 'tok_sheet_test_123',
            'orders'       => [
                [
                    'affiliate_info'   => ['shopee_username' => 'basmabashay'],
                    'order_detail'     => [
                        'order_id'       => '1796077636010900206',
                        'order_status'   => 4,
                        'item_details'   => [[
                            'item_id'    => 29916454468,
                            'model_id'   => 325635677246,
                            'item_name'  => 'RECORD SUPER KIDS19 FASHIONABLE',
                            'model_name' => 'MOTOBIKE NAVY,28 (17cm)',
                            'quantity'   => 1,
                        ]],
                        'logistics_info' => [
                            'logistics_order_id'     => '2-1796180695020900193',
                            'shipping_provider_name' => 'SPX Express',
                        ],
                    ],
                    'order_extra_info' => [
                        'request_time'  => 1796077636,
                        'approved_time' => 1796180601,
                        'shipped_time'  => 1796202373,
                    ],
                ],
                [
                    // Belum disetujui (tidak punya logistics_order_id 2-...) -> wajib di-skip
                    'affiliate_info'   => ['shopee_username' => 'pending_kol'],
                    'order_detail'     => [
                        'order_id'       => '1796077636099999999',
                        'order_status'   => 2,
                        'item_details'   => [['item_id' => 29916454468, 'model_id' => 325635677246, 'quantity' => 1]],
                        'logistics_info' => ['logistics_order_id' => ''],
                    ],
                    'order_extra_info' => ['request_time' => 1796077636],
                ],
            ],
        ];

        $this->postJson('/api/cutoff/sync-shopee-affiliate', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('created', 1)
            ->assertJsonPath('skipped', 1);

        $kol = CutOffOrder::where('order_number', '2-1796180695020900193')->firstOrFail();
        $this->assertSame('SH_KOL', $kol->channel);
        $this->assertSame('RECORD-SPK19-BA-28_01273728', $kol->sku_utama);
        $this->assertSame('MOTOBIKE NAVY,28 (17cm)', $kol->variation_name);
        $this->assertSame('basmabashay', $kol->buyer_username);
        $this->assertSame('SPX Express', $kol->shipping_courier);
        $this->assertSame('Dikirim', $kol->order_status);
        $this->assertSame('1', (string) $kol->package_count);
        $this->assertEquals(0.0, (float) $kol->est_net_income);
        $expectedProc = \Carbon\Carbon::createFromTimestamp(1796180601, 'Asia/Jakarta')->format('Y-m-d H:i:s');
        $this->assertSame($expectedProc, $kol->processed_at->format('Y-m-d H:i:s'));

        // Pastikan JL & processed_at tidak tertimpa saat sync ulang
        $kol->update(['jl_number' => 'JL/00100631']);
        $this->postJson('/api/cutoff/sync-shopee-affiliate', $payload)
            ->assertOk()
            ->assertJsonPath('updated', 1);
        $kol->refresh();
        $this->assertSame('JL/00100631', $kol->jl_number);
        $this->assertSame($expectedProc, $kol->processed_at->format('Y-m-d H:i:s'));
    }

    public function test_tiktok_sample_order_syncs_as_tt_kol_and_export_sheet_orders_all_four_channels(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);

        $account = TiktokAccount::create([
            'account_name'      => 'TikTok KOL Test',
            'app_key'           => 'app_k',
            'app_secret'        => 'app_s',
            'shop_id'           => '749000111',
            'shop_cipher'       => 'cipher_x',
            'access_token'      => 'tok_x',
            'status'            => 'active',
            'connection_status' => 'connected',
            'token_expires_at'  => now()->addHours(2),
        ]);

        $nowTs = time();
        Http::fake([
            '*open-api.tiktokglobalshop.com/order/202309/orders/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [[
                        'id'                => '587519999000111222',
                        'status'            => 'AWAITING_COLLECTION',
                        'is_sample_order'   => true,
                        'create_time'       => $nowTs - 600,
                        'rts_time'          => $nowTs,
                        'shipping_provider' => 'J&T Express',
                        'buyer_email'       => 'creator_tt_01',
                        'payment'           => ['total_amount' => '150000'],
                        'line_items'        => [[
                            'product_name' => 'Sepatu TikTok KOL',
                            'sku_name'     => 'HITAM, 40',
                            'seller_sku'   => 'TT-SKU-40',
                            'quantity'     => 1,
                            'sale_price'   => '150000',
                        ]],
                    ]],
                    'next_page_token' => '',
                ],
            ], 200),
        ]);

        app(TiktokSyncService::class)->syncOrdersToCutOff($account, $nowTs - 3600, $nowTs + 60);

        $ttKol = CutOffOrder::where('order_number', '587519999000111222')->firstOrFail();
        $this->assertSame('TT_KOL', $ttKol->channel);
        $this->assertEquals(0.0, (float) $ttKol->est_net_income);

        $today = now('Asia/Jakarta')->format('Y-m-d');
        CutOffOrder::create([
            'channel'        => 'SH',
            'order_number'   => 'SH-ORD-1',
            'order_date'     => $today . ' 08:00:00',
            'processed_at'   => $today . ' 08:01:00',
            'order_status'   => 'Diproses',
            'qty'            => 1,
        ]);
        CutOffOrder::create([
            'channel'        => 'SH_KOL',
            'order_number'   => '2-1796000000000000001',
            'order_date'     => $today . ' 08:02:00',
            'processed_at'   => $today . ' 08:03:00',
            'order_status'   => 'Diproses',
            'qty'            => 1,
        ]);
        CutOffOrder::create([
            'channel'        => 'TT',
            'order_number'   => 'TT-ORD-1',
            'order_date'     => $today . ' 08:04:00',
            'processed_at'   => $today . ' 08:05:00',
            'order_status'   => 'Menunggu Pickup',
            'qty'            => 1,
        ]);

        // Pastikan urutan persis: SH -> SH_KOL -> separator -> TT -> TT_KOL
        $resAll = $this->getJson("/api/cutoff/export-sheet?token=tok_sheet_test_123&date={$today}")
            ->assertOk()
            ->assertJsonPath('total_orders', 4)
            ->assertJsonPath('total_sh', 1)
            ->assertJsonPath('total_sh_kol', 1)
            ->assertJsonPath('total_tt', 1)
            ->assertJsonPath('total_tt_kol', 1);

        $rows = $resAll->json('rows');
        $this->assertSame('SH', $rows[0]['toko']);
        $this->assertSame('SH_KOL', $rows[1]['toko']);
        $this->assertTrue($rows[2]['is_separator']);
        $this->assertSame('TT', $rows[3]['toko']);
        $this->assertSame('TT_KOL', $rows[4]['toko']);

        // Pastikan jika TT reguler tidak ada, TT_KOL tetap di bawah jeda kosong setelah SH_KOL
        CutOffOrder::where('order_number', 'TT-ORD-1')->delete();
        $resNoTt = $this->getJson("/api/cutoff/export-sheet?token=tok_sheet_test_123&date={$today}")->assertOk();
        $rowsNoTt = $resNoTt->json('rows');
        $this->assertSame('SH', $rowsNoTt[0]['toko']);
        $this->assertSame('SH_KOL', $rowsNoTt[1]['toko']);
        $this->assertTrue($rowsNoTt[2]['is_separator']);
        $this->assertSame('TT_KOL', $rowsNoTt[3]['toko']);
    }

    public function test_cut_off_index_defaults_to_50_per_page_and_counts_unique_resis(): void
    {
        $gudangRole = Role::firstOrCreate(['name' => 'Gudang'], ['description' => 'Gudang']);
        $gudangUser = User::create([
            'name'     => 'Gudang Uji',
            'email'    => 'gudang-resi@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $gudangRole->id,
            'status'   => 'active',
        ]);

        $account = ShopeeAccount::create(['account_name' => 'Shopee Resi Test']);
        $today = now('Asia/Jakarta')->format('Y-m-d');

        // 2 pesanan berbeda memakai 1 nomor resi ekspedisi yang sama
        ShopeeOrder::create([
            'shopee_account_id' => $account->id,
            'order_sn'          => 'SH-RESI-A',
            'order_status'      => 'PROCESSED',
            'tracking_number'   => 'SPXID-SHARED-01',
            'label_print_count' => 1,
        ]);
        ShopeeOrder::create([
            'shopee_account_id' => $account->id,
            'order_sn'          => 'SH-RESI-B',
            'order_status'      => 'PROCESSED',
            'tracking_number'   => 'SPXID-SHARED-01',
            'label_print_count' => 0,
        ]);

        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-RESI-A',
            'order_date'   => $today . ' 09:00:00',
            'processed_at' => $today . ' 09:05:00',
            'order_status' => 'Diproses',
            'qty'          => 2,
        ]);
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-RESI-B',
            'order_date'   => $today . ' 09:01:00',
            'processed_at' => $today . ' 09:06:00',
            'order_status' => 'Diproses',
            'qty'          => 1,
        ]);

        $this->actingAs($gudangUser)
            ->get('/cut-off-orders')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('CutOff/Index')
                ->where('orders.per_page', 50)
                ->where('summary.daily_orders', 2)
                ->where('summary.daily_products', 3)
                ->where('summary.daily_unique_resis', 1)
                ->where('orders.data.0.tracking_number', 'SPXID-SHARED-01')
                ->where('orders.data.1.label_print_count', 1)
            );
    }

    public function test_cut_off_index_provides_daily_channel_print_and_missing_jl_summary_for_admin(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'Admin'], ['description' => 'Admin']);
        $adminUser = User::create([
            'name'     => 'Admin Uji',
            'email'    => 'admin-summary@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ]);

        $account = ShopeeAccount::create(['account_name' => 'Shopee Summary Test']);
        $tiktokAccount = \App\Models\TiktokAccount::create([
            'account_name'      => 'Tiktok Summary Test',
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

        $today = now('Asia/Jakarta')->format('Y-m-d');
        $yesterday = now('Asia/Jakarta')->subDay()->format('Y-m-d');

        ShopeeOrder::create([
            'shopee_account_id' => $account->id,
            'order_sn'          => 'SH-TODAY-1',
            'order_status'      => 'PROCESSED',
            'tracking_number'   => 'SPX01',
            'label_print_count' => 2,
        ]);
        \App\Models\TiktokOrder::create([
            'tiktok_account_id' => $tiktokAccount->id,
            'order_sn'          => 'TT-TODAY-1',
            'order_status'      => 'AWAITING_COLLECTION',
            'tracking_number'   => 'TTX01',
            'label_print_count' => 0,
        ]);

        // Hari ini: 2 Shopee (SH + SH_KOL), 1 TikTok (TT), 1 Batal (dikecualikan)
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-TODAY-1',
            'jl_number'    => 'JL/2026/001',
            'order_date'   => $today . ' 08:00:00',
            'processed_at' => $today . ' 08:05:00',
            'order_status' => 'Diproses',
            'qty'          => 2,
        ]);
        CutOffOrder::create([
            'channel'      => 'SH_KOL',
            'order_number' => 'SH-KOL-TODAY-2',
            'jl_number'    => null,
            'order_date'   => $today . ' 08:10:00',
            'processed_at' => $today . ' 08:15:00',
            'order_status' => 'Diproses',
            'qty'          => 1,
        ]);
        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-TODAY-1',
            'jl_number'    => null,
            'order_date'   => $today . ' 09:00:00',
            'processed_at' => $today . ' 09:05:00',
            'order_status' => 'Menunggu Pickup',
            'qty'          => 3,
        ]);
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-BATAL-1',
            'jl_number'    => null,
            'order_date'   => $today . ' 09:10:00',
            'processed_at' => $today . ' 09:15:00',
            'order_status' => 'Batal',
            'qty'          => 5,
        ]);

        // Kemarin: 1 belum JL, 1 sudah JL
        CutOffOrder::create([
            'channel'      => 'TT_KOL',
            'order_number' => 'TT-YEST-1',
            'jl_number'    => null,
            'order_date'   => $yesterday . ' 14:00:00',
            'processed_at' => $yesterday . ' 14:05:00',
            'order_status' => 'Diproses',
            'qty'          => 1,
        ]);
        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-YEST-2',
            'jl_number'    => 'JL/2026/000',
            'order_date'   => $yesterday . ' 15:00:00',
            'processed_at' => $yesterday . ' 15:05:00',
            'order_status' => 'Selesai',
            'qty'          => 1,
        ]);

        $this->actingAs($adminUser)
            ->get('/cut-off-orders')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('CutOff/Index')
                ->where('summary.daily_orders', 3)
                ->where('summary.daily_products', 6)
                ->where('summary.daily_shopee_orders', 2)
                ->where('summary.daily_tiktok_orders', 1)
                ->where('summary.daily_printed_orders', 1)
                ->where('summary.daily_unprinted_orders', 2)
                ->where('summary.daily_missing_jl', 2)
                ->where('summary.total_missing_jl', 3)
                ->where('summary.total_has_resi', 2)
            );
    }

    public function test_cut_off_index_builds_pickup_queue_and_excludes_scanned_or_shipped_orders(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'Admin'], ['description' => 'Admin']);
        $adminUser = User::create([
            'name'     => 'Admin Pickup',
            'email'    => 'admin-pickup@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ]);

        $account = ShopeeAccount::create(['account_name' => 'Shopee Pickup Test']);
        $today = now('Asia/Jakarta')->format('Y-m-d');

        // Masih menunggu pickup (belum di-scan kurir)
        ShopeeOrder::create([
            'shopee_account_id' => $account->id,
            'order_sn'          => 'PK-SPX-1',
            'order_status'      => 'PROCESSED',
            'logistics_status'  => 'LOGISTICS_REQUEST_CREATED',
        ]);
        // Sudah di-scan kurir di shopee_orders meski status cut_off belum sempat berubah
        ShopeeOrder::create([
            'shopee_account_id' => $account->id,
            'order_sn'          => 'PK-SPX-SCANNED',
            'order_status'      => 'PROCESSED',
            'logistics_status'  => 'LOGISTICS_PICKUP_DONE',
        ]);

        // 2 item pada 1 order PK-SPX-1 -> harus terhitung 1 paket SPX Hemat
        CutOffOrder::create([
            'channel'          => 'SH',
            'order_number'     => 'PK-SPX-1',
            'shipping_courier' => 'SPX Hemat',
            'order_date'       => $today . ' 09:00:00',
            'processed_at'     => $today . ' 09:05:00',
            'order_status'     => 'Diproses',
            'qty'              => 1,
        ]);
        CutOffOrder::create([
            'channel'          => 'SH',
            'order_number'     => 'PK-SPX-1',
            'shipping_courier' => 'SPX Hemat',
            'order_date'       => $today . ' 09:00:00',
            'processed_at'     => $today . ' 09:05:00',
            'order_status'     => 'Diproses',
            'qty'              => 2,
        ]);
        // Order kedua SPX Hemat yang masih Diproses
        CutOffOrder::create([
            'channel'          => 'SH',
            'order_number'     => 'PK-SPX-2',
            'shipping_courier' => 'SPX Hemat',
            'order_date'       => $today . ' 09:10:00',
            'processed_at'     => $today . ' 09:15:00',
            'order_status'     => 'Diproses',
            'qty'              => 1,
        ]);
        // Order ketiga SPX Hemat yang sudah di-scan ekspedisi -> harus dikecualikan
        CutOffOrder::create([
            'channel'          => 'SH',
            'order_number'     => 'PK-SPX-SCANNED',
            'shipping_courier' => 'SPX Hemat',
            'order_date'       => $today . ' 09:20:00',
            'processed_at'     => $today . ' 09:25:00',
            'order_status'     => 'Diproses',
            'qty'              => 1,
        ]);
        // 1 paket J&T Express Menunggu Pickup
        CutOffOrder::create([
            'channel'          => 'TT',
            'order_number'     => 'PK-JNT-1',
            'shipping_courier' => 'J&T Express',
            'order_date'       => $today . ' 09:30:00',
            'processed_at'     => $today . ' 09:35:00',
            'order_status'     => 'Menunggu Pickup',
            'qty'              => 1,
        ]);
        // 1 paket JNE yang sudah Dikirim -> harus dikecualikan
        CutOffOrder::create([
            'channel'          => 'SH',
            'order_number'     => 'PK-JNE-SENT',
            'shipping_courier' => 'JNE Reguler',
            'order_date'       => $today . ' 09:40:00',
            'processed_at'     => $today . ' 09:45:00',
            'order_status'     => 'Dikirim',
            'qty'              => 1,
        ]);

        $this->actingAs($adminUser)
            ->get('/cut-off-orders')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('CutOff/Index')
                ->has('summary.pickup_queue', 2)
                ->where('summary.pickup_queue.0.courier', 'SPX Hemat')
                ->where('summary.pickup_queue.0.count', 2)
                ->where('summary.pickup_queue.1.courier', 'J&T Express')
                ->where('summary.pickup_queue.1.count', 1)
            );
    }

    public function test_jl_import_edit_and_corrupted_upload_protection(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'Admin'], ['description' => 'Admin']);
        $adminUser = User::create([
            'name'     => 'Admin JL',
            'email'    => 'admin-jl@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $adminRole->id,
            'status'   => 'active',
        ]);

        $today = now('Asia/Jakarta')->format('Y-m-d');

        $order1 = CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => '261205ABC12345',
            'order_date'   => $today . ' 09:00:00',
            'processed_at' => $today . ' 09:05:00',
            'order_status' => 'Diproses',
            'qty'          => 1,
        ]);
        $order2 = CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => '587560466432820870',
            'order_date'   => $today . ' 09:10:00',
            'processed_at' => $today . ' 09:15:00',
            'order_status' => 'Menunggu Pickup',
            'qty'          => 1,
        ]);

        // 1. Upload Excel korup (RJ/..., JL/..., channel berupa tanggal 05-12-26) wajib ditolak
        $this->actingAs($adminUser)
            ->post('/cut-off-orders/import', [
                'rows' => [
                    [
                        'channel'       => '05-12-26',
                        'order_number'  => 'RJ/00019440',
                        'sku_pengganti' => '94004407',
                        'order_status'  => 'Dikirim',
                        'dpp_number'    => '-1875',
                    ],
                    [
                        'channel'       => '05-12-26',
                        'order_number'  => 'JL/00100730',
                        'sku_pengganti' => '94015657',
                        'order_status'  => 'Dikirim',
                        'dpp_number'    => '153750',
                    ],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('cut_off_orders', ['order_number' => 'RJ/00019440']);
        $this->assertDatabaseMissing('cut_off_orders', ['order_number' => 'JL/00100730']);

        // 2. syncFromSheet juga wajib menolak baris RJ/... atau channel tanggal
        config(['services.cron.sync_token' => 'test-token']);
        $this->postJson('/api/cutoff/sync-sheet', [
            'secret_token' => 'test-token',
            'rows'         => [
                ['channel' => '05-12-26', 'order_number' => 'RJ/00019439', 'qty' => 1],
                ['channel' => 'SH', 'order_number' => '261205ABC12345', 'shipping_courier' => 'SPX Hemat'],
            ],
        ])->assertOk();
        $this->assertDatabaseMissing('cut_off_orders', ['order_number' => 'RJ/00019439']);

        // 3. Preview & Import No. JL mencocokkan case-insensitive dan memperbarui jl_number
        $this->actingAs($adminUser)
            ->postJson('/cut-off-orders/import-jl/preview', [
                'items' => [
                    ['order_number' => '261205abc12345', 'jl_number' => 'JL/00100730'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('total_matched', 1)
            ->assertJsonPath('matched.0.order_number', '261205ABC12345');

        $this->actingAs($adminUser)
            ->post('/cut-off-orders/import-jl', [
                'items' => [
                    ['order_number' => '261205abc12345', 'jl_number' => 'JL/00100730'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('JL/00100730', $order1->fresh()->jl_number);

        // 4. Edit modal (PUT /cut-off-orders/{id}) bisa mengisi No. JL secara langsung
        $this->actingAs($adminUser)
            ->put("/cut-off-orders/{$order2->id}", [
                'jl_number' => 'JL/00100729',
            ])
            ->assertRedirect();

        $this->assertSame('JL/00100729', $order2->fresh()->jl_number);

        // 5. softDeleteCorruptedImportRows membersihkan baris korup lama tanpa menghapus pesanan valid
        \Illuminate\Support\Facades\DB::table('cut_off_orders')->insert([
            'channel'       => '05-12-26',
            'order_number'  => 'RJ/00019440',
            'order_date'    => $today,
            'processed_at'  => $today . ' 16:54:00',
            'order_status'  => 'Dikirim',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('cut_off_orders')->insert([
            'channel'       => '05-12-26',
            'order_number'  => 'JL/00100728',
            'order_date'    => $today,
            'processed_at'  => $today . ' 16:54:00',
            'order_status'  => 'Dikirim',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('cut_off_orders')->insert([
            'channel'       => 'Tanggal',
            'order_number'  => 'Nomor Bukti',
            'sku_utama'     => 'Kredit',
            'sku_pengganti' => 'Saldo',
            'dpp_number'    => 'Debet',
            'order_date'    => $today,
            'processed_at'  => $today . ' 16:54:00',
            'order_status'  => 'Dikirim',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $cleaned = \App\Http\Controllers\CutOffOrderController::softDeleteCorruptedImportRows();
        $this->assertSame(3, $cleaned);
        $this->assertSame(2, CutOffOrder::query()->count());
    }

    public function test_export_for_sheet_splits_multi_item_order_with_paket_1_then_0(): void
    {
        config(['services.cron.sync_token' => 'tok_sheet_test_123']);
        $today = now('Asia/Jakarta')->format('Y-m-d');

        CutOffOrder::create([
            'channel'             => 'SH',
            'order_number'        => '2612078WR66W8Y',
            'order_date'          => $today . ' 08:00:00',
            'processed_at'        => $today . ' 08:05:00',
            'buyer_username'      => 'smiling_01_g',
            'shipping_courier'    => 'SPX Hemat',
            'product_name'        => 'MOTOBIKE MERAH',
            'variation_name'      => 'MOTOBIKE MERAH,28 (17cm) (+2 item)',
            'sku_utama'           => 'RECORD-SPK19-MH-28_01273628',
            'qty'                 => 3,
            'package_count'       => '3',
            'order_status'        => 'Diproses',
            'est_net_income'      => 446980,
            'financial_breakdown' => [
                'subtotal_order' => 565797,
                'est_net_income' => 446980,
                'items'          => [
                    [
                        'name'           => 'RECORD SUPER KIDS',
                        'variation'      => 'MOTOBIKE MERAH,28 (17cm)',
                        'sku'            => 'RECORD-SPK19-MH-28_01273628',
                        'qty'            => 1,
                        'est_net_income' => 148993,
                    ],
                    [
                        'name'           => 'RECORD SUPER KIDS',
                        'variation'      => 'MOTOBIKE MERAH,29 (17,5cm)',
                        'sku'            => 'RECORD-SPK19-MH-29_01273629',
                        'qty'            => 1,
                        'est_net_income' => 148993,
                    ],
                    [
                        'name'           => 'RECORD SUPER KIDS',
                        'variation'      => 'MOTOBIKE MERAH,30 (18cm)',
                        'sku'            => 'RECORD-SPK19-MH-30_01273630',
                        'qty'            => 1,
                        'est_net_income' => 148994,
                    ],
                ],
            ],
        ]);

        $res = $this->getJson("/api/cutoff/export-sheet?token=tok_sheet_test_123&date={$today}")
            ->assertOk()
            ->assertJsonPath('total_orders', 1)
            ->assertJsonCount(3, 'rows')
            ->assertJsonPath('rows.0.no', 1)
            ->assertJsonPath('rows.0.no_pesanan', '2612078WR66W8Y')
            ->assertJsonPath('rows.0.nama_barang', 'MOTOBIKE MERAH,28 (17cm)')
            ->assertJsonPath('rows.0.sku_utama', 'RECORD-SPK19-MH-28_01273628')
            ->assertJsonPath('rows.0.qty', 1)
            ->assertJsonPath('rows.0.paket_resi', '1')
            ->assertJsonPath('rows.0.is_multi_item', true)
            ->assertJsonPath('rows.1.no', 2)
            ->assertJsonPath('rows.1.no_pesanan', '2612078WR66W8Y')
            ->assertJsonPath('rows.1.nama_barang', 'MOTOBIKE MERAH,29 (17,5cm)')
            ->assertJsonPath('rows.1.sku_utama', 'RECORD-SPK19-MH-29_01273629')
            ->assertJsonPath('rows.1.qty', 1)
            ->assertJsonPath('rows.1.paket_resi', '0')
            ->assertJsonPath('rows.1.is_multi_item', true)
            ->assertJsonPath('rows.2.no', 3)
            ->assertJsonPath('rows.2.no_pesanan', '2612078WR66W8Y')
            ->assertJsonPath('rows.2.nama_barang', 'MOTOBIKE MERAH,30 (18cm)')
            ->assertJsonPath('rows.2.sku_utama', 'RECORD-SPK19-MH-30_01273630')
            ->assertJsonPath('rows.2.qty', 1)
            ->assertJsonPath('rows.2.paket_resi', '0')
            ->assertJsonPath('rows.2.est_bersih', 148994);
    }
}
