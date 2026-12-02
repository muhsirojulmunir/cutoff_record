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
            'package_number'       => 'PKG-587509886299374787', // simulasi nilai fallback lama di DB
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
                'full_address' => 'Indonesia, Jawa Barat, Kab. Majalengka, ****, ********, ***************************',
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
                    // Sengaja tidak diisi di items_json untuk menguji pembacaan dari raw_payload.line_items / payment
                ],
            ],
            'raw_payload'          => json_encode([
                'delivery_option_name' => 'Pengiriman standar',
                'warehouse_name'       => 'RecordShoes',
                'order_channel'        => 'Videos',
                'creator_handle'       => 'vzkidsshope',
                'line_items'           => [
                    [
                        'sku_id'            => '1736802792557348605',
                        'platform_discount' => '11771',
                        'seller_discount'   => '303814',
                    ],
                ],
                'packages'             => [
                    ['id' => '1221084097882326211'],
                ],
                'recipient_address'    => [
                    'address_detail' => '***************************',
                    'district_info'  => [
                        ['address_level' => 'L1', 'address_level_name' => 'Province', 'address_name' => 'Jawa Barat'],
                        ['address_level' => 'L2', 'address_level_name' => 'Regency', 'address_name' => 'Kab. Majalengka'],
                        ['address_level' => 'L3', 'address_level_name' => 'District', 'address_name' => '****'],
                        ['address_level' => 'L4', 'address_level_name' => 'Village', 'address_name' => '********'],
                    ],
                ],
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
        $this->assertEquals('****', $row[50]); // Districts
        $this->assertEquals('********', $row[51]); // Villages
        $this->assertEquals('***************************', $row[52]); // Detail Address tanpa prefix Indonesia
        $this->assertEquals('1221084097882326211', $row[57]); // Package ID asli bukan PKG-...
        $this->assertEquals('Videos', $row[63]);
        $this->assertEquals('vzkidsshope', $row[64]);

        // Pastikan filter print_status ikut diteruskan dari halaman utama ke export-data
        $this->actingAs($user)
            ->getJson("/tiktok-orders/export-data?tab=to_ship&print_status=printed&date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('total_orders', 0);
    }
}
