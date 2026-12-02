<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TiktokOrderExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_tiktok_export_data_matches_official_65_column_format_without_descriptions_row(): void
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin']);
        $user = User::create([
            'name'     => 'Super Admin Test',
            'email'    => 'superadmin@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $role->id,
            'status'   => 'active',
        ]);

        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoes',
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);

        $today = now('Asia/Jakarta')->toDateString();

        TiktokOrder::create([
            'tiktok_account_id'    => $account->id,
            'order_sn'             => '587509886299374787',
            'order_status'         => 'AWAITING_COLLECTION',
            'tracking_number'      => 'JY2430704324',
            'shipping_carrier'     => 'J&T Express',
            'buyer_username'       => 'a***246312398208',
            'total_amount'         => 184415,
            'payment_method'       => 'DANA',
            'order_created_at'     => $today . ' 22:47:51',
            'shipping_arranged_at' => $today . ' 23:00:00',
            'recipient_data'       => [
                'name'         => 'A** S*******',
                'phone'        => '(+62)858******15',
                'city'         => 'Kab. Majalengka',
                'province'     => 'Jawa Barat',
                'full_address' => '***************************',
            ],
            'items_json'           => [
                [
                    'sku_id'                    => '1736802792557348605',
                    'seller_sku'                => 'PALISADE-PH-36_01253536',
                    'product_name'              => 'Record Sepatu Sneakers Sekolah Anak',
                    'variation'                 => 'PALISADE PUTIH HITAM, 36(22,5CM)',
                    'quantity'                  => 1,
                    'original_price'            => 500000,
                    'sale_price'                => 184415,
                    'platform_discount'         => 11771,
                    'seller_discount'           => 303814,
                ],
            ],
            'raw_payload'          => json_encode([
                'delivery_option_name' => 'Pengiriman standar',
                'warehouse_name'       => 'RecordShoes',
                'order_channel'        => 'Videos',
                'creator_handle'       => 'vzkidsshope',
                'payment'              => [
                    'shipping_fee'                   => 0,
                    'original_shipping_fee'          => 21500,
                    'shipping_fee_seller_discount'   => 0,
                    'shipping_fee_platform_discount' => 21500,
                ],
            ]),
        ]);

        $resp = $this->actingAs($user)
            ->getJson("/tiktok-orders/export-data?tab=to_ship&date_from={$today}&date_to={$today}")
            ->assertOk();

        $json = $resp->json();

        $this->assertEquals('OrderSKUList -', $json['sheet_name']);
        $this->assertArrayNotHasKey('descriptions', $json);
        $this->assertCount(65, $json['headers']);
        $this->assertEquals('Order ID', $json['headers'][0]);
        $this->assertEquals('Creator Handle', $json['headers'][64]);
        $this->assertCount(1, $json['rows']);

        $row = $json['rows'][0];
        $this->assertCount(65, $row);
        $this->assertEquals('587509886299374787', $row[0]);
        $this->assertEquals('Perlu dikirim', $row[1]);
        $this->assertEquals('Menunggu pengambilan', $row[2]);
        $this->assertEquals('1736802792557348605', $row[5]);
        $this->assertEquals('PALISADE-PH-36_01253536', $row[6]);
        $this->assertEquals('11771', $row[13]);
        $this->assertEquals('303814', $row[14]);
        $this->assertEquals('0', $row[16]);
        $this->assertEquals('21500', $row[17]);
        $this->assertEquals('21500', $row[19]);
        $this->assertEquals('JY2430704324', $row[39]);
        $this->assertEquals('Videos', $row[63]);
        $this->assertEquals('vzkidsshope', $row[64]);

        // Pastikan filter print_status ikut diteruskan dari halaman utama ke export-data
        $this->actingAs($user)
            ->getJson("/tiktok-orders/export-data?tab=to_ship&print_status=printed&date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('total_orders', 0);
    }
}
