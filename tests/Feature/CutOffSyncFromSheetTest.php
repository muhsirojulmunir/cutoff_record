<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use App\Services\ShopeeOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
}
