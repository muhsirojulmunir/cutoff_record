<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\CutOffReturn;
use App\Models\TiktokAccount;
use App\Services\TiktokSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class TiktokReturnSyncTest extends TestCase
{
    use RefreshDatabase;

    private TiktokAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = TiktokAccount::create([
            'account_name'      => 'RecordShoesOfficial',
            'app_key'           => 'test_app_key',
            'app_secret'        => 'test_app_secret',
            'shop_id'           => '7494083438199277309',
            'shop_cipher'       => 'TTP_test_cipher',
            'access_token'      => 'valid_access_token',
            'refresh_token'     => 'valid_refresh_token',
            'token_expires_at'  => now()->addDay(),
            'connection_status' => 'connected',
            'status'            => 'active',
        ]);
    }

    public function test_sync_returns_parses_tiktok_return_orders_pagination_and_stages(): void
    {
        CutOffOrder::create([
            'order_date'       => now('Asia/Jakarta')->subDays(3),
            'processed_at'     => now('Asia/Jakarta')->subDays(3),
            'channel'          => 'TT',
            'order_number'     => '587404766285367290',
            'sku_utama'        => 'RECORD-TUCSON-HH-32',
            'qty'              => 1,
            'shipping_courier' => 'J&T Express',
            'order_status'     => 'Tiba di Tujuan',
        ]);

        // Pesanan Batal biasa dengan cancel_reason TIDAK boleh dianggap sebagai retur
        CutOffOrder::create([
            'order_date'       => now('Asia/Jakarta')->subDay(),
            'processed_at'     => now('Asia/Jakarta')->subDay(),
            'channel'          => 'TT',
            'order_number'     => '587404766285999999',
            'sku_utama'        => 'RECORD-CANCEL-ONLY',
            'qty'              => 1,
            'shipping_courier' => 'J&T Express',
            'order_status'     => 'Batal',
            'cancel_reason'    => 'Berubah pikiran sebelum kirim',
        ]);

        $nowEpoch      = time();
        $deadlineEpoch = now('Asia/Jakarta')->addDays(2)->timestamp;
        $capturedQueries = [];

        Http::fake(function (HttpRequest $request) use (&$capturedQueries, $nowEpoch, $deadlineEpoch) {
            if (! str_contains($request->url(), '/return_refund/202309/returns/search')) {
                return Http::response(['code' => 0, 'data' => []], 200);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $body = json_decode($request->body(), true) ?: [];
            $capturedQueries[] = ['query' => $query, 'body' => $body];

            // Pass update_time page 1 -> kembalikan next_page_token
            if (isset($body['update_time_ge']) && empty($query['page_token'])) {
                return Http::response([
                    'code'    => 0,
                    'message' => 'success',
                    'data'    => [
                        'return_orders'   => [
                            [
                                'return_id'              => '4035318504086604100',
                                'order_id'               => '587404766285367290',
                                'return_type'            => 'RETURN_AND_REFUND',
                                'return_status'          => 'BUYER_SHIPPED_ITEM',
                                'arbitration_status'     => 'NONE',
                                'return_reason_text'     => 'Salah ukuran sepatu',
                                'return_tracking_number' => 'JX3301928374',
                                'return_provider_name'   => 'J&T Express',
                                'create_time'            => $nowEpoch - 86400,
                                'update_time'            => $nowEpoch - 3600,
                                'refund_amount'          => [
                                    'currency'     => 'IDR',
                                    'refund_total' => '175000',
                                ],
                                'return_line_items'      => [
                                    [
                                        'seller_sku'   => 'RECORD-TUCSON-HH-32',
                                        'sku_name'     => 'HITAM, 32',
                                        'product_name' => 'Record Tucson',
                                        'quantity'     => 1,
                                    ],
                                ],
                            ],
                            [
                                'return_id'                    => '4035318504086604200',
                                'order_id'                     => '587404766285367291',
                                'return_type'                  => 'RETURN_AND_REFUND',
                                'return_status'                => 'REJECT_RECEIVE_PACKAGE',
                                'arbitration_status'           => 'NONE',
                                'return_reason_text'           => 'Paket tidak sesuai',
                                'create_time'                  => $nowEpoch - 7200,
                                'update_time'                  => $nowEpoch - 1800,
                                'seller_next_action_response'  => [
                                    [
                                        'action'   => 'SELLER_RESPOND_RETURN',
                                        'deadline' => $deadlineEpoch,
                                    ],
                                ],
                                'return_line_items'            => [
                                    [
                                        'sku_name'      => 'BIRU, 30',
                                        'product_name'  => 'Record Motobike',
                                        'quantity'      => 2,
                                        'refund_amount' => ['refund_total' => '240000'],
                                    ],
                                ],
                            ],
                        ],
                        'next_page_token' => 'page_2_token',
                    ],
                ], 200);
            }

            // Pass update_time page 2 -> pastikan page_token dikirim lewat query param, bukan body
            if (isset($body['update_time_ge']) && ($query['page_token'] ?? null) === 'page_2_token') {
                return Http::response([
                    'code'    => 0,
                    'message' => 'success',
                    'data'    => [
                        'return_orders'   => [
                            [
                                'return_id'          => '4035318504086604300',
                                'order_id'           => '587404766285367292',
                                'return_status'      => 'RETURN_OR_REFUND_REQUEST_PENDING',
                                'arbitration_status' => 'NONE',
                                'return_reason_text' => 'Ajukan refund',
                                'create_time'        => $nowEpoch - 3600,
                                'return_line_items'  => [
                                    ['seller_sku' => 'RECORD-STRIDE-40', 'quantity' => 1],
                                ],
                            ],
                            [
                                'return_id'          => '4035318504086604400',
                                'order_id'           => '587404766285367293',
                                'return_status'      => 'RETURN_OR_REFUND_REQUEST_COMPLETE',
                                'arbitration_status' => 'SUPPORT_BUYER',
                                'create_time'        => $nowEpoch - 172800,
                                'return_line_items'  => [
                                    ['seller_sku' => 'RECORD-PHANTOM-39', 'quantity' => 1],
                                ],
                            ],
                        ],
                        'next_page_token' => '',
                    ],
                ], 200);
            }

            return Http::response([
                'code'    => 0,
                'message' => 'success',
                'data'    => ['return_orders' => [], 'next_page_token' => ''],
            ], 200);
        });

        $result = app(TiktokSyncService::class)->syncReturnsToCutOff(
            $this->account,
            $nowEpoch - 7 * 86400,
            $nowEpoch
        );

        $this->assertSame(4, $result['total_fetched']);
        $this->assertSame(4, $result['created']);
        $this->assertSame(1, $result['orders_linked']);

        // Pastikan page_token dikirim di query parameter, tidak di body
        $this->assertGreaterThanOrEqual(2, count($capturedQueries));
        $this->assertSame('page_2_token', $capturedQueries[1]['query']['page_token'] ?? null);
        $this->assertArrayNotHasKey('page_token', $capturedQueries[1]['body']);

        // 1. Retur dalam perjalanan kurir -> masuk stage otw_office
        $otw = CutOffReturn::where('no_retur', '4035318504086604100')->firstOrFail();
        $this->assertSame('TT', $otw->marketplace);
        $this->assertSame('otw_office', $otw->workflow_stage);
        $this->assertSame('JX3301928374', $otw->barcode);
        $this->assertEquals(175000.0, $otw->refund_amount);
        $this->assertSame('[BUYER_SHIPPED_ITEM] Salah ukuran sepatu', $otw->keterangan);

        // Pesanan terkait di cut_off_orders otomatis berubah ke RJ (Retur)
        $this->assertSame('RJ (Retur)', CutOffOrder::where('order_number', '587404766285367290')->value('order_status'));

        // 2. Retur tolak paket + seller_next_action_response -> awaiting_appeal + refund_amount dari item
        $awaiting = CutOffReturn::where('no_retur', '4035318504086604200')->firstOrFail();
        $this->assertSame('awaiting_appeal', $awaiting->workflow_stage);
        $this->assertTrue($awaiting->needs_action);
        $this->assertNotNull($awaiting->due_date);
        $this->assertEquals(240000.0, $awaiting->refund_amount);
        $this->assertSame(2, $awaiting->jml_produk_mp);

        // 3. Request pending -> masuk platform_review
        $pending = CutOffReturn::where('no_retur', '4035318504086604300')->firstOrFail();
        $this->assertSame('platform_review', $pending->workflow_stage);

        // 4. Selesai -> masuk resolved
        $completed = CutOffReturn::where('no_retur', '4035318504086604400')->firstOrFail();
        $this->assertSame('resolved', $completed->workflow_stage);

        // 5. Pesanan Batal biasa tidak boleh masuk cut_off_returns
        $this->assertDatabaseMissing('cut_off_returns', [
            'no_invoice_mp' => '587404766285999999',
        ]);
    }

    public function test_sync_returns_surfaces_permission_error_when_tiktok_api_rejects_scope(): void
    {
        Http::fake([
            '*/return_refund/202309/returns/search*' => Http::response([
                'code'    => 105002,
                'message' => 'Permission denied: seller.return_refund.basic scope is not authorized',
            ], 403),
        ]);

        try {
            app(TiktokSyncService::class)->syncReturnsToCutOff($this->account);
            $this->fail('Expected RuntimeException when TikTok Return API rejects permission.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Return & Refund Basic', $e->getMessage());
            $this->assertSame('failed', $this->account->fresh()->last_sync_status);
            $this->assertStringContainsString('seller.return_refund.basic', (string) $this->account->fresh()->last_sync_error);
        }
    }

    public function test_exchange_code_flags_warning_when_granted_scopes_lack_return_refund_basic(): void
    {
        Http::fake([
            '*/api/v2/token/get*' => Http::response([
                'code'    => 0,
                'message' => 'success',
                'data'    => [
                    'access_token'             => 'new_token_without_return',
                    'refresh_token'            => 'new_refresh',
                    'access_token_expire_in'   => 86400,
                    'refresh_token_expire_in'  => 31536000,
                    'seller_name'              => 'RecordShoesOfficial',
                    'granted_scopes'           => ['seller.order.info', 'seller.product.basic'],
                ],
            ], 200),
            '*/authorization/202309/shops*' => Http::response([
                'code' => 0,
                'data' => [
                    'shops' => [
                        ['id' => '7494083438199277309', 'cipher' => 'TTP_test_cipher', 'name' => 'RecordShoesOfficial'],
                    ],
                ],
            ], 200),
        ]);

        $updated = app(TiktokSyncService::class)->exchangeCode($this->account, 'auth_code_123');

        $this->assertSame('warning', $updated->last_sync_status);
        $this->assertStringContainsString('seller.return_refund.basic', (string) $updated->last_sync_error);
        $this->assertStringContainsString('seller.order.info', (string) $updated->last_sync_error);
    }
}
