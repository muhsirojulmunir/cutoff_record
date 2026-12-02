<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
}
