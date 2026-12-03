<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\Role;
use App\Models\TiktokAccount;
use App\Models\TiktokProduct;
use App\Models\User;
use App\Services\TiktokSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TiktokProductSyncAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        $role = Role::firstOrCreate(
            ['name' => 'Super Admin'],
            ['description' => 'Akses penuh sistem']
        );

        $this->superAdmin = User::create([
            'name'     => 'Super Admin',
            'email'    => 'admin@tiktok-test.local',
            'password' => Hash::make('password'),
            'role_id'  => $role->id,
            'status'   => 'active',
        ]);
    }

    public function test_sync_products_paginates_signs_body_passes_shop_cipher_and_removes_demo_catalog(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'app_key'           => 'test_app_key',
            'app_secret'        => 'test_app_secret',
            'shop_id'           => '7494083438199277309',
            'shop_cipher'       => '', // Kosong agar memastikan fetchAuthorizedShops dipanggil otomatis
            'access_token'      => 'valid_access_token',
            'refresh_token'     => 'valid_refresh_token',
            'token_expires_at'  => now()->addHours(4),
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);

        /** @var TiktokSyncService $service */
        $service = app(TiktokSyncService::class);
        $service->ensureProductSchema();
        // Simulasikan katalog contoh 46 SKU yang sebelumnya ter-seed sebelum terhubung
        $service->seedInitialProducts($account);
        $this->assertEquals(46, TiktokProduct::where('tiktok_account_id', $account->id)->count());

        Http::fake([
            '*/authorization/202309/shops*' => Http::response([
                'code'    => 0,
                'message' => 'Success',
                'data'    => [
                    'shops' => [[
                        'id'     => '7494083438199277309',
                        'cipher' => 'GCP_CIPHER_123',
                        'name'   => 'RecordShoesOfficial',
                    ]],
                ],
            ], 200),

            '*/product/202309/products/search*' => function (HttpClientRequest $request) use ($service) {
                $url = $request->url();
                $parts = parse_url($url);
                parse_str($parts['query'] ?? '', $query);

                $this->assertEquals('GCP_CIPHER_123', $query['shop_cipher'] ?? null);
                $this->assertEquals('100', $query['page_size'] ?? null);

                $expectedSign = $service->generateSignature(
                    '/product/202309/products/search',
                    $query,
                    'test_app_secret',
                    $request->body()
                );
                $this->assertEquals($expectedSign, $query['sign'] ?? null);

                if (($query['page_token'] ?? '') === 'PAGE_2_TOKEN') {
                    return Http::response([
                        'code'    => 0,
                        'message' => 'Success',
                        'data'    => [
                            'next_page_token' => '',
                            'products'        => [[
                                'id'     => '1729999999999999002',
                                'title'  => 'RECORD BLANCO SEPATU SEKOLAH HITAM POLOS 36-43',
                                'status' => 'ACTIVATE',
                                'skus'   => [
                                    [
                                        'id'               => '1729999999999999201',
                                        'seller_sku'       => 'RECORD-BLANCO-H-39_01246239',
                                        'price'            => ['sale_price' => '179000'],
                                        'inventory'        => [['warehouse_id' => 'wh1', 'quantity' => 14]],
                                        'sales_attributes' => [
                                            ['value_name' => 'Hitam'],
                                            ['value_name' => '39'],
                                        ],
                                    ],
                                    [
                                        'id'               => '1729999999999999202',
                                        'seller_sku'       => 'RECORD-BLANCO-H-40_01246240',
                                        'price'            => ['sale_price' => '179000'],
                                        'inventory'        => [['warehouse_id' => 'wh1', 'quantity' => 9]],
                                        'sales_attributes' => [
                                            ['value_name' => 'Hitam'],
                                            ['value_name' => '40'],
                                        ],
                                    ],
                                ],
                            ]],
                        ],
                    ], 200);
                }

                return Http::response([
                    'code'    => 0,
                    'message' => 'Success',
                    'data'    => [
                        'next_page_token' => 'PAGE_2_TOKEN',
                        'products'        => [[
                            'id'     => '1729999999999999001',
                            'title'  => 'RECORD ALPHA SEPATU RUNNING',
                            'status' => 'ACTIVATE',
                            // Sengaja tanpa sales_attributes untuk menguji fallback detail produk
                            'skus'   => [
                                ['id' => '1729999999999999101', 'seller_sku' => 'RECORD-ALPHA-H-38_01200038'],
                                ['id' => '1729999999999999102', 'seller_sku' => 'RECORD-ALPHA-H-39_01200039'],
                            ],
                        ]],
                    ],
                ], 200);
            },

            '*/product/202309/products/1729999999999999001*' => Http::response([
                'code'    => 0,
                'message' => 'Success',
                'data'    => [
                    'id'     => '1729999999999999001',
                    'title'  => 'RECORD ALPHA SEPATU RUNNING',
                    'status' => 'ACTIVATE',
                    'skus'   => [
                        [
                            'id'               => '1729999999999999101',
                            'seller_sku'       => 'RECORD-ALPHA-H-38_01200038',
                            'price'            => ['sale_price' => '199000'],
                            'inventory'        => [['quantity' => 5], ['quantity' => 3]],
                            'sales_attributes' => [['value_name' => 'Hitam'], ['value_name' => '38']],
                        ],
                        [
                            'id'               => '1729999999999999102',
                            'seller_sku'       => 'RECORD-ALPHA-H-39_01200039',
                            'price'            => ['sale_price' => '199000'],
                            'inventory'        => [['quantity' => 11]],
                            'sales_attributes' => [['value_name' => 'Hitam'], ['value_name' => '39']],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = $service->syncProductsFromTiktok($account);

        $this->assertEquals('success', $result['status']);
        $this->assertEquals(2, $result['total_items']);
        $this->assertEquals(4, $result['total_variants']);

        // Produk contoh demo 46 SKU harus terhapus, hanya tersisa 4 SKU asli dari API
        $this->assertEquals(4, TiktokProduct::where('tiktok_account_id', $account->id)->count());

        $blanco39 = TiktokProduct::where('sku', 'RECORD-BLANCO-H-39_01246239')->first();
        $this->assertNotNull($blanco39);
        $this->assertEquals('Hitam, 39', $blanco39->model_name);
        $this->assertEquals(14, $blanco39->stock);

        $alpha38 = TiktokProduct::where('sku', 'RECORD-ALPHA-H-38_01200038')->first();
        $this->assertNotNull($alpha38);
        $this->assertEquals('Hitam, 38', $alpha38->model_name);
        $this->assertEquals(8, $alpha38->stock);
    }

    public function test_search_variants_finds_blanco_and_multiword_queries(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);

        TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => '1729999999999999002',
            'model_id'          => '1729999999999999201',
            'item_name'         => 'RECORD BLANCO SEPATU SEKOLAH',
            'model_name'        => 'Hitam, 39',
            'sku'               => 'RECORD-BLANCO-H-39_01246239',
            'stock'             => 14,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => '1729999999999999002',
            'model_id'          => '1729999999999999202',
            'item_name'         => 'RECORD BLANCO SEPATU SEKOLAH',
            'model_name'        => 'Hitam, 40',
            'sku'               => 'RECORD-BLANCO-H-40_01246240',
            'stock'             => 9,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        // Pencarian 1 kata: blanco
        $respSingle = $this->actingAs($this->superAdmin)
            ->getJson('/tiktok-products/search-variants?q=blanco');
        $respSingle->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data');

        // Pencarian multi-kata: blanco 39
        $respMulti = $this->actingAs($this->superAdmin)
            ->getJson('/tiktok-products/search-variants?q=blanco+39');
        $respMulti->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sku', 'RECORD-BLANCO-H-39_01246239');
    }

    public function test_tiktok_products_real_sales_sorting_filtering_and_auto_update(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);

        // Kolom sales di DB sengaja diset 0 semua untuk membuktikan hitungan real langsung dari cut_off_orders channel TT
        TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => 'ITEM-1',
            'model_id'          => 'MOD-1',
            'item_name'         => 'RECORD BLANCO',
            'model_name'        => 'Hitam, 39',
            'sku'               => 'RECORD-BLANCO-H-39_01246239',
            'stock'             => 20,
            'sales'             => 0,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => 'ITEM-2',
            'model_id'          => 'MOD-2',
            'item_name'         => 'RECORD ALPHA',
            'model_name'        => 'Hitam, 40',
            'sku'               => 'RECORD-ALPHA-H-40_01200040',
            'stock'             => 15,
            'sales'             => 0,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => 'ITEM-3',
            'model_id'          => 'MOD-3',
            'item_name'         => 'RECORD ZERO',
            'model_name'        => 'Hitam, 41',
            'sku'               => 'RECORD-ZERO-H-41_01299941',
            'stock'             => 10,
            'sales'             => 99, // angka basi dari DB harus diabaikan jika tidak ada order real TT
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        // Order TT valid (total BLANCO=5, ALPHA=2) + order Batal & Shopee SH yang harus diabaikan
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-ORD-1',
            'order_date'   => $yesterday . ' 10:00:00',
            'sku_utama'    => 'RECORD-BLANCO-H-39_01246239',
            'qty'          => 5,
            'order_status' => 'Selesai',
        ]);

        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-ORD-2',
            'order_date'   => $today . ' 11:00:00',
            'sku_utama'    => 'RECORD-ALPHA-H-40_01200040',
            'qty'          => 2,
            'order_status' => 'Dikirim',
        ]);

        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-ORD-BATAL',
            'order_date'   => $today . ' 12:00:00',
            'sku_utama'    => 'RECORD-ZERO-H-41_01299941',
            'qty'          => 10,
            'order_status' => 'Batal',
        ]);

        CutOffOrder::create([
            'channel'      => 'SH',
            'order_number' => 'SH-ORD-1',
            'order_date'   => $today . ' 12:00:00',
            'sku_utama'    => 'RECORD-ZERO-H-41_01299941',
            'qty'          => 15,
            'order_status' => 'Selesai',
        ]);

        // 1. Sort penjualan terbanyak + filter has_sales (date_from=yesterday agar BLANCO & ALPHA keduanya masuk)
        $this->actingAs($this->superAdmin)
            ->get('/tiktok-products?stock_status=has_sales&sort=sales_desc&date_from=' . $yesterday . '&date_to=' . $today)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tiktok/Products')
                ->where('summary.has_sales_count', 2)
                ->where('summary.total_sales', 7)
                ->where('summary.total_period_sales', 7)
                ->where('summary.period_sales_count', 2)
                ->has('products.data', 2)
                ->where('products.data.0.sku', 'RECORD-BLANCO-H-39_01246239')
                ->where('products.data.0.sales', 5)
                ->where('products.data.1.sku', 'RECORD-ALPHA-H-40_01200040')
                ->where('products.data.1.sales', 2)
            );

        // 2. Filter belum pernah terjual (no_sales) -> hanya RECORD ZERO (dalam range yesterday..today)
        $this->actingAs($this->superAdmin)
            ->get('/tiktok-products?stock_status=no_sales&date_from=' . $yesterday . '&date_to=' . $today)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.sku', 'RECORD-ZERO-H-41_01299941')
            );

        // 3. Auto-update saat ada pesanan TT baru masuk (tanpa sync produk ulang)
        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-ORD-3',
            'order_date'   => $today . ' 09:00:00',
            'sku_utama'    => 'RECORD-ALPHA-H-40_01200040',
            'qty'          => 8,
            'order_status' => 'Pesanan Baru',
        ]);

        // Sekarang dalam range yesterday..today: ALPHA = 10 > BLANCO = 5
        $this->actingAs($this->superAdmin)
            ->get('/tiktok-products?stock_status=has_sales&sort=sales_desc&date_from=' . $yesterday . '&date_to=' . $today)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_sales', 15)
                ->where('products.data.0.sku', 'RECORD-ALPHA-H-40_01200040')
                ->where('products.data.0.sales', 10)
                ->where('products.data.1.sku', 'RECORD-BLANCO-H-39_01246239')
                ->where('products.data.1.sales', 5)
            );

        // 4. Filter rentang tanggal hari ini saja -> hanya ALPHA (qty=10 dari TT-ORD-2 & TT-ORD-3)
        $this->actingAs($this->superAdmin)
            ->get('/tiktok-products?stock_status=has_sales&sort=sales_desc&date_from=' . $today . '&date_to=' . $today)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_period_sales', 10)
                ->where('summary.period_sales_count', 1)
                ->has('products.data', 1)
                ->where('products.data.0.sku', 'RECORD-ALPHA-H-40_01200040')
                ->where('products.data.0.sales', 10)
            );
    }

    public function test_tiktok_product_sync_refreshes_sales_column_from_cut_off_orders(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);

        $product = TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => 'ITEM-SYNC-1',
            'model_id'          => 'MOD-SYNC-1',
            'item_name'         => 'RECORD BLANCO',
            'model_name'        => 'Hitam, 39',
            'sku'               => 'RECORD-BLANCO-H-39_01246239',
            'stock'             => 12,
            'sales'             => 0,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        CutOffOrder::create([
            'channel'      => 'TT',
            'order_number' => 'TT-SYNC-SALES-1',
            'order_date'   => '2026-11-28 10:00:00',
            'sku_utama'    => 'RECORD-BLANCO-H-39_01246239',
            'qty'          => 6,
            'order_status' => 'Selesai',
        ]);

        /** @var TiktokSyncService $service */
        $service = app(TiktokSyncService::class);
        $service->syncProductsFromTiktok($account);

        $product->refresh();
        $this->assertEquals(6, $product->sales);
    }

    public function test_bulk_map_pushes_new_seller_sku_to_tiktok_and_keeps_other_variants(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'app_key'           => 'test_app_key',
            'app_secret'        => 'test_app_secret',
            'shop_id'           => '7494083438199277309',
            'shop_cipher'       => 'GCP_CIPHER_123',
            'access_token'      => 'valid_access_token',
            'refresh_token'     => 'valid_refresh_token',
            'token_expires_at'  => now()->addHours(4),
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);
        app(TiktokSyncService::class)->ensureProductSchema();

        $target = TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => '1729000000000000001',
            'model_id'          => '1729000000000000101',
            'item_name'         => 'RECORD BLANCO',
            'model_name'        => 'Hitam, 39',
            'sku'               => 'RECORD-BLANCO-H-39_01246239',
            'stock'             => 14,
            'item_status'       => 'ACTIVATE',
            'has_model'         => true,
        ]);

        $sentBody = null;
        Http::fake([
            '*/product/202309/products/1729000000000000001/partial_edit*' => function (HttpClientRequest $request) use (&$sentBody) {
                $sentBody = json_decode($request->body(), true);

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => []], 200);
            },
            '*/product/202309/products/1729000000000000001*' => Http::response([
                'code' => 0,
                'data' => [
                    'id'   => '1729000000000000001',
                    'skus' => [
                        [
                            'id'               => '1729000000000000101',
                            'seller_sku'       => 'RECORD-BLANCO-H-39_01246239',
                            'price'            => ['currency' => 'IDR', 'tax_exclusive_price' => '189999', 'sale_price' => '189999'],
                            'inventory'        => [['warehouse_id' => 'WH1', 'quantity' => 14]],
                            'sales_attributes' => [['id' => '100000', 'name' => 'Ukuran', 'value_id' => '7001', 'value_name' => '39']],
                        ],
                        [
                            'id'               => '1729000000000000102',
                            'seller_sku'       => 'RECORD-BLANCO-H-40_01246240',
                            'price'            => ['currency' => 'IDR', 'tax_exclusive_price' => '189999', 'sale_price' => '189999'],
                            'inventory'        => [['warehouse_id' => 'WH1', 'quantity' => 9]],
                            'sales_attributes' => [['id' => '100000', 'name' => 'Ukuran', 'value_id' => '7002', 'value_name' => '40']],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->superAdmin)->postJson('/tiktok-products/bulk-map', [
            'mappings' => [[
                'id'        => $target->id,
                'item_code' => '01279139',
                'sku'       => 'RECORD-BLANCO-H-39_01279139',
            ]],
        ]);

        $response->assertOk()->assertJson(['status' => 'success', 'updated_count' => 1, 'warning' => null]);
        $this->assertEquals('RECORD-BLANCO-H-39_01279139', $target->fresh()->sku);

        $this->assertNotNull($sentBody, 'Partial edit ke TikTok tidak dipanggil.');
        $this->assertCount(2, $sentBody['skus']);
        $this->assertEquals('RECORD-BLANCO-H-39_01279139', $sentBody['skus'][0]['seller_sku']);
        $this->assertEquals(['amount' => '189999', 'currency' => 'IDR'], $sentBody['skus'][0]['price']);
        $this->assertEquals([['warehouse_id' => 'WH1', 'quantity' => 14]], $sentBody['skus'][0]['inventory']);
        $this->assertEquals('RECORD-BLANCO-H-40_01246240', $sentBody['skus'][1]['seller_sku']);
        $this->assertEquals([['warehouse_id' => 'WH1', 'quantity' => 9]], $sentBody['skus'][1]['inventory']);
    }

    public function test_bulk_map_returns_warning_when_tiktok_rejects_sku_update(): void
    {
        $account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'app_key'           => 'test_app_key',
            'app_secret'        => 'test_app_secret',
            'shop_id'           => '7494083438199277309',
            'shop_cipher'       => 'GCP_CIPHER_123',
            'access_token'      => 'valid_access_token',
            'refresh_token'     => 'valid_refresh_token',
            'token_expires_at'  => now()->addHours(4),
            'status'            => 'active',
            'connection_status' => 'connected',
        ]);
        app(TiktokSyncService::class)->ensureProductSchema();

        $target = TiktokProduct::create([
            'tiktok_account_id' => $account->id,
            'item_id'           => '1729000000000000001',
            'model_id'          => '1729000000000000101',
            'item_name'         => 'RECORD BLANCO',
            'sku'               => 'RECORD-BLANCO-H-39_01246239',
            'stock'             => 14,
            'item_status'       => 'ACTIVATE',
            'has_model'         => false,
        ]);

        Http::fake([
            '*/partial_edit*' => Http::response(['code' => 12052048, 'message' => 'Product is under review'], 200),
            '*/product/202309/products/1729000000000000001*' => Http::response([
                'code' => 0,
                'data' => ['skus' => [[
                    'id'         => '1729000000000000101',
                    'seller_sku' => 'RECORD-BLANCO-H-39_01246239',
                    'price'      => ['currency' => 'IDR', 'tax_exclusive_price' => '189999'],
                ]]],
            ], 200),
        ]);

        $response = $this->actingAs($this->superAdmin)->postJson('/tiktok-products/bulk-map', [
            'mappings' => [['id' => $target->id, 'item_code' => '01279139', 'sku' => 'RECORD-BLANCO-H-39_01279139']],
        ]);

        $response->assertOk()->assertJson(['status' => 'success']);
        $this->assertStringContainsString('Product is under review', (string) $response->json('warning'));
    }
}
