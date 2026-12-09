<?php

namespace App\Services;

use App\Models\CutOffOrder;
use App\Models\CutOffReturn;
use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TiktokSyncService
{
    private string $authHost;
    private string $openHost;
    private string $authUrl;

    public function __construct()
    {
        $this->authHost = config('services.tiktok.auth_host', 'https://auth.tiktok-shops.com');
        $this->openHost = config('services.tiktok.open_host', 'https://open-api.tiktokglobalshop.com');
        $this->authUrl  = config('services.tiktok.auth_url', 'https://services.tiktokshop.com/open/authorize');
    }

    /**
     * Generate TikTok Shop OAuth authorization URL.
     */
    public function getAuthorizationUrl(TiktokAccount $account, string $redirectUrl, ?string $state = null): string
    {
        $serviceId = $account->service_id ?: $account->app_key;

        if (empty($serviceId)) {
            throw new RuntimeException('App Key atau Service ID belum diisi.');
        }

        $state = $state ?: bin2hex(random_bytes(8));

        return sprintf(
            '%s?service_id=%s&state=%s',
            $this->authUrl,
            urlencode($serviceId),
            urlencode($state)
        );
    }

    /**
     * Exchange auth code for access_token and refresh_token.
     */
    public function exchangeCode(TiktokAccount $account, string $code): TiktokAccount
    {
        $appKey    = $account->app_key;
        $appSecret = $account->app_secret;

        if (empty($appKey) || empty($appSecret)) {
            throw new RuntimeException('App Key dan App Secret belum dikonfigurasi.');
        }

        $url = sprintf(
            '%s/api/v2/token/get?app_key=%s&app_secret=%s&auth_code=%s&grant_type=authorized_code',
            $this->authHost,
            urlencode($appKey),
            urlencode($appSecret),
            urlencode($code)
        );

        $response = Http::timeout(15)->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("Gagal menghubungi TikTok Auth API: HTTP {$response->status()}");
        }

        $data = $response->json();

        if (($data['code'] ?? -1) !== 0) {
            $msg = $data['message'] ?? 'Unknown error';
            throw new RuntimeException("TikTok Auth API error ({$data['code']}): {$msg}");
        }

        $tokenData = $data['data'] ?? [];
        $accessToken  = $tokenData['access_token'] ?? null;
        $refreshToken = $tokenData['refresh_token'] ?? null;
        $expireIn     = (int) ($tokenData['access_token_expire_in'] ?? 86400);
        $refreshExpireIn = (int) ($tokenData['refresh_token_expire_in'] ?? 31536000);
        $sellerName   = $tokenData['seller_name'] ?? null;

        $rawScopes     = $tokenData['granted_scopes'] ?? $tokenData['scope'] ?? [];
        $grantedScopes = is_array($rawScopes)
            ? array_values(array_filter(array_map('strval', $rawScopes)))
            : (is_string($rawScopes) ? array_values(array_filter(array_map('trim', explode(',', $rawScopes)))) : []);

        Log::info('TikTok OAuth token exchanged', [
            'account_id'     => $account->id,
            'seller_name'    => $sellerName,
            'granted_scopes' => $grantedScopes,
        ]);

        if (! $accessToken) {
            throw new RuntimeException('Tidak ada access_token dalam respon TikTok.');
        }

        $missingReturnScope = ! empty($grantedScopes) && ! in_array('seller.return_refund.basic', $grantedScopes, true);

        $updateData = [
            'access_token'       => $accessToken,
            'refresh_token'      => $refreshToken,
            'token_expires_at'   => now()->addSeconds($expireIn),
            'refresh_expires_at' => now()->addSeconds($refreshExpireIn),
            'connection_status'  => 'connected',
            'last_sync_status'   => $missingReturnScope ? 'warning' : null,
            'last_sync_error'    => $missingReturnScope
                ? "Toko terhubung, tetapi token baru belum mendapatkan scope 'seller.return_refund.basic'. Scope yang diberikan TikTok saat ini: "
                    . implode(', ', $grantedScopes)
                    . '. Silakan Putuskan/Batalkan otorisasi aplikasi di TikTok Seller Center > Aplikasi & Layanan > Aplikasi Saya terlebih dahulu, lalu klik Hubungkan Ulang Toko TikTok menggunakan akun Pemilik Toko.'
                : null,
        ];

        if (! empty($sellerName)) {
            $updateData['account_name'] = $sellerName;
        }

        $account->update($updateData);

        // Fetch authorized shops immediately to get shop_id and shop_cipher
        try {
            $this->fetchAuthorizedShops($account);
        } catch (\Exception $e) {
            Log::warning('TikTok fetchAuthorizedShops error right after OAuth: ' . $e->getMessage());
        }

        return $account->fresh();
    }

    /**
     * Refresh an expired access_token using refresh_token.
     */
    public function refreshToken(TiktokAccount $account): TiktokAccount
    {
        $appKey       = $account->app_key;
        $appSecret    = $account->app_secret;
        $refreshToken = $account->refresh_token;

        if (empty($appKey) || empty($appSecret) || empty($refreshToken)) {
            throw new RuntimeException('Kredensial atau Refresh Token TikTok tidak tersedia.');
        }

        $url = sprintf(
            '%s/api/v2/token/refresh?app_key=%s&app_secret=%s&refresh_token=%s&grant_type=refresh_token',
            $this->authHost,
            urlencode($appKey),
            urlencode($appSecret),
            urlencode($refreshToken)
        );

        $response = Http::timeout(15)->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("Gagal merefresh token TikTok: HTTP {$response->status()}");
        }

        $data = $response->json();

        if (($data['code'] ?? -1) !== 0) {
            $msg = $data['message'] ?? 'Unknown error';
            $account->update([
                'connection_status' => 'expired',
                'last_sync_error'   => "Gagal merefresh token: {$msg}",
            ]);
            throw new RuntimeException("TikTok Token Refresh error ({$data['code']}): {$msg}");
        }

        $tokenData = $data['data'] ?? [];
        $newAccess  = $tokenData['access_token'] ?? null;
        $newRefresh = $tokenData['refresh_token'] ?? $refreshToken;
        $expireIn   = (int) ($tokenData['access_token_expire_in'] ?? 86400);
        $refreshExpireIn = (int) ($tokenData['refresh_token_expire_in'] ?? 31536000);

        $account->update([
            'access_token'       => $newAccess,
            'refresh_token'      => $newRefresh,
            'token_expires_at'   => now()->addSeconds($expireIn),
            'refresh_expires_at' => now()->addSeconds($refreshExpireIn),
            'connection_status'  => 'connected',
            'last_sync_error'    => null,
        ]);

        return $account->fresh();
    }

    /**
     * Generate HMAC-SHA256 signature for TikTok Shop Open API request.
     * Official specification: app_secret + path + sorted_params + body + app_secret
     */
    public function generateSignature(string $path, array $params, string $appSecret, string $body = ''): string
    {
        unset($params['sign'], $params['access_token']);

        ksort($params);

        $paramString = '';
        foreach ($params as $k => $v) {
            $paramString .= (string) $k . (string) $v;
        }

        $stringToSign = $appSecret . $path . $paramString . $body . $appSecret;

        return hash_hmac('sha256', $stringToSign, $appSecret);
    }

    /**
     * Fetch authorized shops list and update shop_id and shop_cipher.
     */
    public function fetchAuthorizedShops(TiktokAccount $account): array
    {
        $this->ensureValidAccessToken($account);

        $path      = '/authorization/202309/shops';
        $timestamp = time();

        $params = [
            'app_key'   => $account->app_key,
            'timestamp' => (string) $timestamp,
        ];

        $sign = $this->generateSignature($path, $params, $account->app_secret);
        $params['sign'] = $sign;

        $url = $this->openHost . $path . '?' . http_build_query($params);

        $response = Http::timeout(15)
            ->withHeaders([
                'Content-Type'       => 'application/json',
                'x-tts-access-token' => $account->access_token,
            ])
            ->get($url);

        if (! $response->successful()) {
            $errData = $response->json();
            $detail  = $errData['message'] ?? $response->body();
            throw new RuntimeException("Gagal mengambil info toko TikTok: HTTP {$response->status()} - {$detail}");
        }

        $res = $response->json();

        if (($res['code'] ?? -1) !== 0) {
            $msg = $res['message'] ?? 'Gagal query toko';
            throw new RuntimeException("TikTok API error ({$res['code']}): {$msg}");
        }

        $shops = $res['data']['shops'] ?? [];

        if (! empty($shops)) {
            $firstShop = $shops[0];
            $account->update([
                'shop_id'     => (string) ($firstShop['id'] ?? $account->shop_id),
                'shop_cipher' => (string) ($firstShop['cipher'] ?? $account->shop_cipher),
                'account_name'=> (string) ($firstShop['name'] ?? $account->account_name),
            ]);
        }

        return $shops;
    }

    /**
     * Test TikTok API connection.
     */
    public function testConnection(TiktokAccount $account): array
    {
        if (empty($account->app_key) || empty($account->app_secret)) {
            return [
                'success' => false,
                'message' => 'App Key dan App Secret belum dikonfigurasi.',
            ];
        }

        if (empty($account->access_token)) {
            return [
                'success' => false,
                'message' => 'Akun belum diotorisasi via OAuth. Silakan klik Hubungkan Toko TikTok terlebih dahulu.',
            ];
        }

        try {
            $shops = $this->fetchAuthorizedShops($account);
            $shopName = $account->account_name ?: 'Toko TikTok';
            $shopId   = $account->shop_id ?: '-';

            return [
                'success' => true,
                'message' => "Koneksi ke TikTok Shop ({$shopName} - ID: {$shopId}) aktif dan valid!",
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Gagal verifikasi koneksi TikTok: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Ensure access token is still fresh, refresh automatically if close to expiration.
     */
    public function ensureValidAccessToken(TiktokAccount $account): void
    {
        if (! $account->token_expires_at || $account->token_expires_at->lessThanOrEqualTo(now()->addMinutes(30))) {
            if (! empty($account->refresh_token)) {
                $this->refreshToken($account);
            }
        }
    }

    /**
     * Sync orders from TikTok Shop API directly into CutOffOrder table.
     */
    public function syncOrdersToCutOff(TiktokAccount $account, int $timeFrom, int $timeTo): array
    {
        $this->ensureValidAccessToken($account);

        if (empty($account->shop_cipher)) {
            $this->fetchAuthorizedShops($account);
        }

        $shopCipher = $account->shop_cipher;
        if (empty($shopCipher)) {
            throw new RuntimeException('Shop Cipher TikTok tidak ditemukan. Pastikan toko sudah terhubung dengan benar.');
        }

        $path = '/order/202309/orders/search';
        $allOrders = [];
        $pageToken = null;
        $maxPages  = 10;
        $pageCount = 0;

        do {
            $pageCount++;
            $timestamp = time();

            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
                'page_size'   => '50',
            ];

            $bodyPayload = [
                'create_time_ge' => $timeFrom,
                'create_time_lt' => $timeTo,
                'page_size'      => 50,
            ];
            if (! empty($pageToken)) {
                $bodyPayload['page_token'] = $pageToken;
            }
            $bodyJson = json_encode($bodyPayload);

            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, $bodyJson);
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(25)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->withBody($bodyJson, 'application/json')
                ->send('POST', $url);

            if (! $response->successful()) {
                $errData = $response->json();
                $detail  = $errData['message'] ?? $response->body();
                throw new RuntimeException("Gagal mengambil pesanan TikTok: HTTP {$response->status()} - {$detail}");
            }

            $res = $response->json();

            if (($res['code'] ?? -1) !== 0) {
                $msg = $res['message'] ?? 'Gagal query pesanan TikTok';
                $account->update([
                    'last_sync_status' => 'failed',
                    'last_sync_error'  => $msg,
                ]);
                throw new RuntimeException("TikTok Order API error ({$res['code']}): {$msg}");
            }

            $pageOrders = $res['data']['orders'] ?? [];
            if (! empty($pageOrders)) {
                $allOrders = array_merge($allOrders, $pageOrders);
            }

            $pageToken = $res['data']['next_page_token'] ?? null;
        } while (! empty($pageToken) && $pageCount < $maxPages);

        app(ShopeeSyncService::class)->ensureSchema();
        $hasCancelBy           = Schema::hasColumn('cut_off_orders', 'cancel_by');
        $hasCancelReason       = Schema::hasColumn('cut_off_orders', 'cancel_reason');
        $hasFinancialBreakdown = Schema::hasColumn('cut_off_orders', 'financial_breakdown');
        $hasProcessedAt        = Schema::hasColumn('cut_off_orders', 'processed_at');

        $createdCount = 0;
        $updatedCount = 0;

        // Jika pesanan real dari TikTok API ditemukan, otomatis bersihkan data pesanan contoh (dummy)
        if (count($allOrders) > 0 && class_exists(TiktokOrder::class) && Schema::hasTable('tiktok_orders')) {
            try {
                TiktokOrder::whereIn('order_sn', TiktokOrderService::DUMMY_ORDER_SNS)->delete();
            } catch (\Throwable $e) {
                Log::warning('TiktokSyncService clear dummy orders notice: ' . $e->getMessage());
            }
        }

        foreach ($allOrders as $order) {
            $orderId = (string) ($order['id'] ?? '');
            if (empty($orderId)) continue;

            $lineItems = $order['line_items'] ?? [];
            $firstItem = $lineItems[0] ?? [];
            $totalQty  = 0;
            $normalizedItems = [];
            foreach ($lineItems as $item) {
                $itemQty = max(1, (int) ($item['quantity'] ?? 1));
                $totalQty += $itemQty;
                $unitPrice = (float) ($item['sale_price'] ?? $item['original_price'] ?? 0);
                $normalizedItems[] = [
                    'name'      => $item['product_name'] ?? 'Produk TikTok Shop',
                    'variation' => ! empty($item['sku_name']) ? trim((string) $item['sku_name']) : null,
                    'sku'       => $item['seller_sku'] ?? $item['sku_id'] ?? null,
                    'qty'       => $itemQty,
                    'subtotal'  => round($unitPrice * $itemQty, 2),
                ];
            }
            if ($totalQty <= 0) $totalQty = 1;

            $statusRaw  = (string) ($order['order_status'] ?? $order['status'] ?? '');
            $statusText = $this->mapOrderStatus($statusRaw);

            // Rumus ERP Khusus TikTok: Order Amount x 75%
            $payment     = $order['payment'] ?? [];
            $orderAmount = (float) ($payment['total_amount'] ?? $payment['original_total_product_price'] ?? 0);
            if (empty($normalizedItems)) {
                $normalizedItems[] = [
                    'name'      => 'Produk TikTok Shop',
                    'variation' => null,
                    'sku'       => null,
                    'qty'       => $totalQty,
                    'subtotal'  => round($orderAmount, 2),
                ];
            }
            $isOrderCancelled = CutOffOrder::isCancelledStatus($statusText, $statusRaw);
            $isSampleOrder = ! empty($order['is_sample_order']);
            $channel = $isSampleOrder ? 'TT_KOL' : 'TT';
            $breakdown = CutOffOrder::buildFinancialBreakdown(
                $normalizedItems,
                0.0,  // Order Amount adalah nilai bersih pesanan
                0.75, // Khusus TikTok: Order Amount x 75%
                $orderAmount > 0 ? $orderAmount : null,
                $isOrderCancelled || $isSampleOrder
            );
            $calculatedNet = ($isOrderCancelled || $isSampleOrder) ? 0.0 : $breakdown['est_net_income'];

            $variationName = ! empty($firstItem['sku_name']) ? trim((string) $firstItem['sku_name']) : null;
            if (count($lineItems) > 1 && $variationName) {
                $variationName .= ' (+' . (count($lineItems) - 1) . ' item)';
            }

            // Format tanggal tepat WIB (Asia/Jakarta)
            $createTime = $order['create_time'] ?? null;
            $orderDate  = $createTime 
                ? Carbon::createFromTimestamp((int) $createTime, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                : now('Asia/Jakarta')->toDateTimeString();

            // Batas kirim (ship by date) WIB jika tersedia
            $shipDueTime = $order['shipping_due_time'] ?? $order['rts_time'] ?? null;
            $shipByDate  = $shipDueTime 
                ? Carbon::createFromTimestamp((int) $shipDueTime, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                : null;

            // Metode pembayaran & deteksi COD
            $paymentMethod = $order['payment_method_name'] ?? $payment['payment_method_name'] ?? null;
            if (! empty($order['is_cod']) || stripos((string) $paymentMethod, 'cod') !== false || stripos((string) $paymentMethod, 'cash on delivery') !== false) {
                $paymentMethod = 'COD (Bayar di Tempat)';
            }

            // Alasan & pembatalan
            $cancelReason = $order['cancel_reason'] ?? $order['cancellation']['cancel_reason'] ?? null;
            $cancelBy     = ! empty($order['cancel_user']) ? ucfirst(strtolower($order['cancel_user'])) : null;

            // 1. Simpan atau perbarui ke tabel tiktok_orders (Pesanan Saya TikTok) untuk SEMUA STATUS pesanan
            /** @var TiktokOrder|null $syncedTiktokOrder */
            $syncedTiktokOrder = null;
            try {
                if (class_exists(TiktokOrder::class) && Schema::hasTable('tiktok_orders')) {
                    $orderItemsJson = $this->buildOrderItemsJson($lineItems);

                    $recip = $order['recipient_address'] ?? [];
                    $distInfo = is_array($recip['district_info'] ?? null) ? $recip['district_info'] : [];
                    $provName = $recip['region'] ?? $recip['state'] ?? null;
                    $cityName = $recip['city'] ?? null;
                    $distName = $recip['district'] ?? null;
                    $villName = $recip['village'] ?? null;
                    foreach ($distInfo as $di) {
                        $lvl = strtoupper((string) ($di['address_level'] ?? ''));
                        $lvlName = strtolower((string) ($di['address_level_name'] ?? ''));
                        $val = $di['address_name'] ?? null;
                        if (! $val) {
                            continue;
                        }
                        if ($lvl === 'L1' || str_contains($lvlName, 'province') || str_contains($lvlName, 'state')) {
                            $provName = $provName ?: $val;
                        } elseif ($lvl === 'L2' || str_contains($lvlName, 'city') || str_contains($lvlName, 'regency')) {
                            $cityName = $cityName ?: $val;
                        } elseif ($lvl === 'L3' || str_contains($lvlName, 'district')) {
                            $distName = $distName ?: $val;
                        } elseif ($lvl === 'L4' || str_contains($lvlName, 'village') || str_contains($lvlName, 'town')) {
                            $villName = $villName ?: $val;
                        }
                    }

                    $pkgList = ! empty($order['package_list']) ? $order['package_list'] : ($order['packages'] ?? []);
                    $firstPkg = $pkgList[0] ?? [];
                    $packageId = $firstPkg['package_id']
                        ?? $firstPkg['id']
                        ?? ($lineItems[0]['package_id'] ?? null);
                    if (empty($packageId) || str_starts_with((string) $packageId, 'PKG-')) {
                        $packageId = 'PKG-' . $orderId;
                    } else {
                        $packageId = (string) $packageId;
                    }
                    $shippingCarrier = $order['shipping_provider']
                        ?? $order['delivery_option_name']
                        ?? ($firstPkg['shipping_provider_name'] ?? 'J&T Express');
                    $trackingNumber = $order['tracking_number']
                        ?? ($firstPkg['tracking_number'] ?? null)
                        ?? ($firstPkg['tracking_id'] ?? null);

                    $mappedStatus = strtoupper($statusRaw) ?: 'AWAITING_SHIPMENT';
                    if (! empty($trackingNumber) && in_array($mappedStatus, ['AWAITING_SHIPMENT', 'READY_TO_SHIP'], true)) {
                        $mappedStatus = 'AWAITING_COLLECTION';
                    }

                    $arrangedEpoch = ! empty($order['collection_time'])
                        ? (int) $order['collection_time']
                        : (! empty($order['rts_time']) ? (int) $order['rts_time'] : null);
                    $existingArranged = TiktokOrder::where('tiktok_account_id', $account->id)
                        ->where('order_sn', $orderId)
                        ->value('shipping_arranged_at');

                    $syncedTiktokOrder = TiktokOrder::updateOrCreate(
                        [
                            'tiktok_account_id' => $account->id,
                            'order_sn'          => $orderId,
                        ],
                        [
                            'package_number'         => $packageId,
                            'order_status'           => $mappedStatus,
                            'logistics_status'       => $order['fulfillment_type'] ?? null,
                            'shipping_carrier'       => $shippingCarrier,
                            'tracking_number'        => $trackingNumber,
                            'fulfillment_method'     => 'pickup',
                            'buyer_user_id'          => $order['buyer_uid'] ?? null,
                            'buyer_username'         => $order['buyer_email'] ?? $recip['name'] ?? $order['buyer_uid'] ?? null,
                            'buyer_note'             => $order['buyer_message'] ?? null,
                            'recipient_data'         => [
                                'name'           => $recip['name'] ?? null,
                                'phone'          => $recip['phone'] ?? null,
                                'full_address'   => $recip['address_detail'] ?? $recip['address_line1'] ?? $recip['full_address'] ?? null,
                                'address_line2'  => $recip['address_line2'] ?? null,
                                'city'           => $cityName,
                                'province'       => $provName,
                                'district'       => $distName,
                                'village'        => $villName,
                                'zipcode'        => $recip['postal_code'] ?? $recip['zipcode'] ?? null,
                            ],
                            'items_json'             => $orderItemsJson,
                            'package_list_json'      => $pkgList,
                            'payment_method'         => $paymentMethod,
                            'is_cod'                 => ! empty($order['is_cod']),
                            'total_amount'           => $orderAmount,
                            'cancel_by'              => $cancelBy,
                            'cancel_reason'          => $cancelReason,
                            'buyer_cancel_reason'    => $order['buyer_cancel_reason'] ?? null,
                            'order_created_at'       => $orderDate,
                            'ship_by_date'           => $shipByDate,
                            'shipping_arranged_at'   => $arrangedEpoch
                                ? Carbon::createFromTimestamp($arrangedEpoch, 'Asia/Jakarta')
                                : $existingArranged,
                            'raw_payload'            => json_encode($order),
                            'last_synced_at'         => now(),
                        ]
                    );
                }
            } catch (\Throwable $e) {
                Log::warning("TiktokSyncService upsert to tiktok_orders warning ({$orderId}): " . $e->getMessage());
            }

            // 2. Pesanan Cut Off menampung pesanan yang telah diproses ("Diproses" dan seterusnya),
            //    serta pesanan yang sempat diproses lalu dibatalkan pembeli (agar admin gudang tahu dan tidak salah kirim).
            //    JANGAN gunakan tracking_number semata sebagai tanda sudah diproses karena TikTok
            //    sudah mengalokasikan nomor resi sebelum pembayaran/atur pengiriman/cetak resi.
            $existing = CutOffOrder::withTrashed()
                ->where('order_number', $orderId)
                ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('id', 'asc')
                ->first();

            $hasJlNumber = $existing && ! empty($existing->jl_number);
            $hasRtsOrArrangeOrPrint = ! empty($order['rts_time'])
                || ! empty($order['collection_time'])
                || ($syncedTiktokOrder instanceof TiktokOrder && (
                    $syncedTiktokOrder->shipping_arranged_at !== null
                    || $syncedTiktokOrder->label_printed_at !== null
                    || (int) ($syncedTiktokOrder->label_print_count ?? 0) > 0
                ));
            $existingProcessedNonCancelled = $existing
                && ! $existing->trashed()
                && $existing->processed_at !== null
                && ! CutOffOrder::isCancelledStatus($existing->order_status);

            $wasProcessed = $hasJlNumber || $hasRtsOrArrangeOrPrint || $existingProcessedNonCancelled;

            if (CutOffOrder::isExcludedStatus($statusText, $statusRaw, $wasProcessed)) {
                if ($existing && ! $existing->trashed()) {
                    $existing->delete();
                }
                continue;
            }

            if ($existing && $existing->trashed() && $wasProcessed) {
                $existing->restore();
            }

            $shouldKeepProcessedAt = $hasProcessedAt
                && $existing
                && ! $existing->trashed()
                && $existing->processed_at !== null;

            $processedAt = null;
            if ($hasProcessedAt) {
                if ($shouldKeepProcessedAt) {
                    $processedAt = $existing->processed_at->format('Y-m-d H:i:s');
                } else {
                    $isProcessedStatus = strtoupper($statusRaw) === 'AWAITING_COLLECTION'
                        || stripos($statusText, 'menunggu pickup') !== false
                        || stripos($statusText, 'diproses') !== false;
                    if (! empty($order['rts_time'])) {
                        $processedAt = Carbon::createFromTimestamp((int) $order['rts_time'], 'Asia/Jakarta')->format('Y-m-d H:i:s');
                    } elseif ($isProcessedStatus) {
                        $procTs = $order['update_time'] ?? null;
                        $processedAt = ! empty($procTs)
                            ? Carbon::createFromTimestamp((int) $procTs, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                            : now('Asia/Jakarta')->format('Y-m-d H:i:s');
                    } else {
                        $processedAt = $orderDate;
                    }
                }
            }

            $payload = [
                'order_date'             => $orderDate,
                'channel'                => $channel,
                'order_number'           => $orderId,
                'buyer_username'         => $order['buyer_email'] ?? $order['recipient_address']['name'] ?? $order['buyer_uid'] ?? null,
                'shipping_courier'       => $order['shipping_provider'] ?? $order['delivery_option_name'] ?? null,
                'payment_method'         => $paymentMethod,
                'sku_utama'              => $firstItem['seller_sku'] ?? $firstItem['sku_id'] ?? null,
                'product_name'           => $firstItem['product_name'] ?? 'Produk TikTok Shop',
                'variation_name'         => $variationName,
                'qty'                    => $totalQty,
                'package_count'          => count($lineItems) ?: 1,
                'order_status'           => $statusText,
                'est_net_income'         => $calculatedNet,
                'marketplace_net_payout' => $calculatedNet,
            ];

            if ($shipByDate) {
                $payload['ship_by_date'] = $shipByDate;
            }
            if ($hasCancelBy && $cancelBy) {
                $payload['cancel_by'] = $cancelBy;
            }
            if ($hasCancelReason && $cancelReason) {
                $payload['cancel_reason'] = $cancelReason;
            }
            if ($hasFinancialBreakdown) {
                $payload['financial_breakdown'] = $breakdown;
            }
            if ($hasProcessedAt) {
                $payload['processed_at'] = $processedAt;
            }

            if ($existing) {
                $preserveManual = $existing->hasManualEstNetOverride() && ! $isOrderCancelled && ! $isSampleOrder;
                $effectiveNet = $preserveManual ? (float) $existing->est_net_income : $calculatedNet;
                $effectiveBreakdown = $preserveManual
                    ? CutOffOrder::mergeFormulaIntoManualBreakdown(
                        (array) $existing->financial_breakdown,
                        $breakdown,
                        $effectiveNet
                    )
                    : $breakdown;

                $updateFields = [
                    'order_date'             => $orderDate,
                    'channel'                => $channel,
                    'order_status'           => $statusText,
                    'shipping_courier'       => $payload['shipping_courier'] ?? $existing->shipping_courier,
                    'variation_name'         => $payload['variation_name'] ?? $existing->variation_name,
                    'qty'                    => $totalQty,
                    'package_count'          => $payload['package_count'],
                    'est_net_income'         => $effectiveNet,
                    'marketplace_net_payout' => $effectiveNet,
                ];

                if ($hasProcessedAt && ! $shouldKeepProcessedAt) {
                    $updateFields['processed_at'] = $processedAt;
                }

                if ($shipByDate && empty($existing->ship_by_date)) {
                    $updateFields['ship_by_date'] = $shipByDate;
                }
                if ($paymentMethod && empty($existing->payment_method)) {
                    $updateFields['payment_method'] = $paymentMethod;
                }
                if ($hasCancelBy && $cancelBy) {
                    $updateFields['cancel_by'] = $cancelBy;
                }
                if ($hasCancelReason && $cancelReason) {
                    $updateFields['cancel_reason'] = $cancelReason;
                }
                if ($hasFinancialBreakdown) {
                    $updateFields['financial_breakdown'] = $effectiveBreakdown;
                }

                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update($updateFields);
                $updatedCount++;
            } else {
                CutOffOrder::create($payload);
                $createdCount++;
            }
        }

        $account->update([
            'last_synced_at'   => now(),
            'last_sync_status' => 'success',
            'last_sync_error'  => null,
        ]);

        return [
            'total_fetched' => count($allOrders),
            'created'       => $createdCount,
            'updated'       => $updatedCount,
            'message'       => "Sinkronisasi TikTok berhasil! {$createdCount} pesanan baru ditambahkan, {$updatedCount} diperbarui.",
        ];
    }

    /**
     * Ambil detail satu pesanan spesifik langsung dari TikTok Shop API dan simpan ke tabel tiktok_orders.
     */
    public function fetchSingleOrder(TiktokAccount $account, string $orderId): ?TiktokOrder
    {
        $orderId = trim($orderId);
        if ($orderId === '' || $orderId === '-') {
            return null;
        }

        try {
            $this->ensureValidAccessToken($account);
            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
            }

            $shopCipher = $account->shop_cipher;
            if (empty($shopCipher)) {
                return null;
            }

            $path = '/order/202309/orders';
            $timestamp = time();
            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
                'ids'         => $orderId,
            ];

            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, '');
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(15)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();
            $orders = $json['data']['orders'] ?? [];
            if (empty($orders)) {
                return null;
            }

            $order = $orders[0];
            $lineItems = $order['line_items'] ?? [];
            $orderItemsJson = $this->buildOrderItemsJson($lineItems);

            $payment = $order['payment'] ?? [];
            $productPrice = (float) ($payment['original_total_product_price'] ?? $payment['total_amount'] ?? 0);
            $recip = $order['recipient_address'] ?? [];
            $statusRaw = (string) ($order['order_status'] ?? $order['status'] ?? '');
            $createTime = $order['create_time'] ?? null;
            $orderDate = $createTime
                ? Carbon::createFromTimestamp((int) $createTime, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                : now('Asia/Jakarta')->toDateTimeString();

            $paymentMethod = $order['payment_method_name'] ?? $payment['payment_method_name'] ?? null;
            if (! empty($order['is_cod']) || stripos((string) $paymentMethod, 'cod') !== false) {
                $paymentMethod = 'COD (Bayar di Tempat)';
            }

            $pkgList = ! empty($order['package_list']) ? $order['package_list'] : ($order['packages'] ?? []);
            $firstPkg = $pkgList[0] ?? [];
            $lineItems = $order['line_items'] ?? [];
            $packageId = $firstPkg['package_id'] ?? $firstPkg['id'] ?? ($lineItems[0]['package_id'] ?? null);
            if (empty($packageId) || str_starts_with((string) $packageId, 'PKG-')) {
                $packageId = 'PKG-' . $orderId;
            } else {
                $packageId = (string) $packageId;
            }
            $shippingCarrier = $order['shipping_provider']
                ?? $order['delivery_option_name']
                ?? ($firstPkg['shipping_provider_name'] ?? 'J&T Express');
            $trackingNumber = $order['tracking_number']
                ?? ($firstPkg['tracking_number'] ?? null)
                ?? ($firstPkg['tracking_id'] ?? null);

            // Jika nomor resi belum ada dari payload order tapi package_id valid, panggil getPackageDetail
            if (empty($trackingNumber) && ! empty($packageId) && ! str_starts_with($packageId, 'PKG-')) {
                $pkgDetail = $this->getPackageDetail($account, $packageId);
                if (! empty($pkgDetail['tracking_number'])) {
                    $trackingNumber = (string) $pkgDetail['tracking_number'];
                }
                if (! empty($pkgDetail['shipping_provider_name'])) {
                    $shippingCarrier = (string) $pkgDetail['shipping_provider_name'];
                }
            }

            $mappedStatus = strtoupper($statusRaw) ?: 'AWAITING_SHIPMENT';
            if (! empty($trackingNumber) && in_array($mappedStatus, ['AWAITING_SHIPMENT', 'READY_TO_SHIP'], true)) {
                $mappedStatus = 'AWAITING_COLLECTION';
            }

            $arrangedEpoch = ! empty($order['collection_time'])
                ? (int) $order['collection_time']
                : (! empty($order['rts_time']) ? (int) $order['rts_time'] : null);
            $existingArranged = TiktokOrder::where('tiktok_account_id', $account->id)
                ->where('order_sn', (string) ($order['id'] ?? $orderId))
                ->value('shipping_arranged_at');

            $tiktokOrder = TiktokOrder::updateOrCreate(
                [
                    'tiktok_account_id' => $account->id,
                    'order_sn'          => (string) ($order['id'] ?? $orderId),
                ],
                [
                    'package_number'         => $packageId,
                    'order_status'           => $mappedStatus,
                    'logistics_status'       => $order['fulfillment_type'] ?? null,
                    'shipping_carrier'       => $shippingCarrier,
                    'tracking_number'        => $trackingNumber,
                    'fulfillment_method'     => 'pickup',
                    'buyer_user_id'          => $order['buyer_uid'] ?? null,
                    'buyer_username'         => $order['buyer_email'] ?? $recip['name'] ?? $order['buyer_uid'] ?? null,
                    'buyer_note'             => $order['buyer_message'] ?? null,
                    'recipient_data'         => [
                        'name'         => $recip['name'] ?? null,
                        'phone'        => $recip['phone'] ?? null,
                        'full_address' => $recip['full_address'] ?? $recip['address_detail'] ?? null,
                        'city'         => $recip['city'] ?? null,
                        'province'     => $recip['region'] ?? $recip['state'] ?? null,
                    ],
                    'items_json'             => $orderItemsJson,
                    'package_list_json'      => $pkgList,
                    'payment_method'         => $paymentMethod,
                    'is_cod'                 => ! empty($order['is_cod']),
                    'total_amount'           => $productPrice,
                    'cancel_by'              => ! empty($order['cancel_user']) ? ucfirst(strtolower((string) $order['cancel_user'])) : null,
                    'cancel_reason'          => $order['cancel_reason'] ?? $order['cancellation']['cancel_reason'] ?? null,
                    'buyer_cancel_reason'    => $order['buyer_cancel_reason'] ?? null,
                    'order_created_at'       => $orderDate,
                    'shipping_arranged_at'   => $arrangedEpoch
                        ? Carbon::createFromTimestamp($arrangedEpoch, 'Asia/Jakarta')
                        : $existingArranged,
                    'raw_payload'            => json_encode($order),
                    'last_synced_at'         => now(),
                ]
            );

            // Sinkronkan ke CutOffOrder jika ada
            try {
                $cutOff = CutOffOrder::whereIn('channel', ['TT', 'TT_KOL'])
                    ->where('order_number', (string) ($order['id'] ?? $orderId))
                    ->first();
                if ($cutOff) {
                    $cutOffUpdates = [];
                    if (in_array($mappedStatus, ['AWAITING_COLLECTION', 'PROCESSED', 'SHIPPED', 'IN_TRANSIT'], true)) {
                        $cutOffUpdates['order_status'] = 'Menunggu Pickup';
                        if (empty($cutOff->processed_at)) {
                            $cutOffUpdates['processed_at'] = now('Asia/Jakarta')->format('Y-m-d H:i:s');
                        }
                    }
                    if (! empty($cutOffUpdates)) {
                        $cutOff->update($cutOffUpdates);
                        CutOffOrder::bumpCacheVersion();
                    }
                }
            } catch (\Throwable $cutErr) {
                Log::info("CutOffOrder sync in fetchSingleOrder notice: " . $cutErr->getMessage());
            }

            return $tiktokOrder;
        } catch (\Throwable $e) {
            Log::warning("TiktokSyncService fetchSingleOrder error ({$orderId}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Ambil histori dan status pelacakan ekspedisi real-time dari TikTok Shop Open API.
     * Endpoint: GET /fulfillment/202309/orders/{order_id}/tracking
     */
    public function getOrderTracking(TiktokAccount $account, string $orderId): ?array
    {
        try {
            $this->ensureValidAccessToken($account);

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
            }

            $shopCipher = $account->shop_cipher;
            if (empty($shopCipher)) {
                return null;
            }

            $path = "/fulfillment/202309/orders/{$orderId}/tracking";
            $timestamp = time();

            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
            ];

            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, '');
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(15)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->get($url);

            if (! $response->successful()) {
                Log::info("TiktokSyncService getOrderTracking HTTP {$response->status()} ({$orderId}): " . $response->body());
                return null;
            }

            $json = $response->json();
            if (($json['code'] ?? -1) !== 0) {
                Log::info("TiktokSyncService getOrderTracking API notice ({$orderId}): " . ($json['message'] ?? 'Error'));
                return null;
            }

            return $json['data'] ?? null;
        } catch (\Throwable $e) {
            Log::warning("TiktokSyncService getOrderTracking error ({$orderId}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Normalisasi line_items TikTok API menjadi struktur items_json (termasuk diskon platform & seller).
     */
    private function buildOrderItemsJson(array $lineItems): array
    {
        $items = [];
        foreach ($lineItems as $li) {
            $items[] = [
                'item_id'                  => $li['product_id'] ?? null,
                'item_name'                => $li['product_name'] ?? 'Produk TikTok Shop',
                'model_id'                 => $li['sku_id'] ?? null,
                'model_name'               => $li['sku_name'] ?? null,
                'model_sku'                => $li['seller_sku'] ?? $li['sku_id'] ?? null,
                'model_quantity_purchased' => max(1, (int) ($li['quantity'] ?? 1)),
                'model_original_price'     => (float) ($li['original_price'] ?? 0),
                'model_discounted_price'   => (float) ($li['sale_price'] ?? $li['original_price'] ?? 0),
                'platform_discount'        => (float) ($li['platform_discount'] ?? 0),
                'seller_discount'          => (float) ($li['seller_discount'] ?? 0),
                'package_id'               => $li['package_id'] ?? null,
                'image_url'                => $li['sku_image'] ?? $li['product_image'] ?? $li['sku_image_url'] ?? $li['image_url'] ?? $li['main_image_url'] ?? null,
            ];
        }

        return $items;
    }

    /**
     * Atur penjemputan kurir (PICKUP) atau antar ke counter (DROP_OFF) via TikTok Shop Open API.
     * Endpoint: POST /fulfillment/202309/packages/{package_id}/ship
     */
    public function shipPackage(
        TiktokAccount $account,
        string $packageId,
        string $handoverMethod = 'PICKUP',
        ?array $pickupSlot = null
    ): array {
        try {
            $this->ensureValidAccessToken($account);

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
            }

            $shopCipher = $account->shop_cipher;
            if (empty($shopCipher)) {
                return ['success' => false, 'code' => -1, 'message' => 'Shop cipher TikTok tidak ditemukan.'];
            }

            $path = "/fulfillment/202309/packages/{$packageId}/ship";
            $timestamp = time();

            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
            ];

            $normalizedMethod = (strtoupper($handoverMethod) === 'DROPOFF' || strtoupper($handoverMethod) === 'DROP_OFF')
                ? 'DROP_OFF'
                : 'PICKUP';

            $bodyData = [
                'handover_method' => $normalizedMethod,
            ];

            if ($normalizedMethod === 'PICKUP' && ! empty($pickupSlot)) {
                $bodyData['pickup_slot'] = $pickupSlot;
            }

            $bodyJson = json_encode($bodyData, JSON_UNESCAPED_SLASHES);
            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, $bodyJson);
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(20)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->withBody($bodyJson, 'application/json')
                ->post($url);

            if (! $response->successful()) {
                Log::warning("TiktokSyncService shipPackage HTTP {$response->status()} ({$packageId}): " . $response->body());
                $errJson = $response->json();
                return [
                    'success' => false,
                    'code'    => $errJson['code'] ?? $response->status(),
                    'message' => $errJson['message'] ?? 'Gagal menghubungi API fulfillment TikTok Shop.',
                ];
            }

            $json = $response->json();
            $code = $json['code'] ?? -1;

            if ($code !== 0) {
                Log::info("TiktokSyncService shipPackage API error ({$packageId}): " . ($json['message'] ?? 'Error'));
                return [
                    'success' => false,
                    'code'    => $code,
                    'message' => $json['message'] ?? 'Gagal mengatur pengiriman di TikTok Shop.',
                    'data'    => $json['data'] ?? null,
                ];
            }

            return [
                'success' => true,
                'code'    => 0,
                'message' => 'Pengiriman berhasil diatur di TikTok Shop.',
                'data'    => $json['data'] ?? null,
            ];
        } catch (\Throwable $e) {
            Log::warning("TiktokSyncService shipPackage exception ({$packageId}): " . $e->getMessage());
            return [
                'success' => false,
                'code'    => -99,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Ambil rincian paket dan nomor resi dari TikTok Shop Open API.
     * Endpoint: GET /fulfillment/202309/packages/{package_id}
     */
    public function getPackageDetail(TiktokAccount $account, string $packageId): ?array
    {
        try {
            $this->ensureValidAccessToken($account);

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
            }

            $shopCipher = $account->shop_cipher;
            if (empty($shopCipher)) {
                return null;
            }

            $path = "/fulfillment/202309/packages/{$packageId}";
            $timestamp = time();

            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
            ];

            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, '');
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(15)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->get($url);

            if (! $response->successful()) {
                Log::info("TiktokSyncService getPackageDetail HTTP {$response->status()} ({$packageId}): " . $response->body());
                return null;
            }

            $json = $response->json();
            if (($json['code'] ?? -1) !== 0) {
                Log::info("TiktokSyncService getPackageDetail API notice ({$packageId}): " . ($json['message'] ?? 'Error'));
                return null;
            }

            return $json['data'] ?? null;
        } catch (\Throwable $e) {
            Log::warning("TiktokSyncService getPackageDetail error ({$packageId}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Ambil tautan dokumen label pengiriman (Waybill / Resi) resmi TikTok Shop.
     * Endpoint: GET /fulfillment/202309/packages/{package_id}/shipping_documents
     */
    public function fetchPackageShippingDocumentUrl(
        TiktokAccount $account,
        string $packageId,
        string $docSize = 'A6'
    ): ?string {
        // Coba dokumen jenis SHIPPING_LABEL_AND_PACKING_SLIP dan SHIPPING_LABEL
        $docTypes = ['SHIPPING_LABEL_AND_PACKING_SLIP', 'SHIPPING_LABEL'];

        foreach ($docTypes as $docType) {
            $docUrl = $this->queryShippingDocumentUrl($account, $packageId, $docSize, $docType);
            if (! empty($docUrl)) {
                return $docUrl;
            }
        }

        // Coba tanpa parameter document_size jika spesifik ukuran tidak didukung
        foreach ($docTypes as $docType) {
            $docUrl = $this->queryShippingDocumentUrl($account, $packageId, null, $docType);
            if (! empty($docUrl)) {
                return $docUrl;
            }
        }

        return null;
    }

    private function queryShippingDocumentUrl(
        TiktokAccount $account,
        string $packageId,
        ?string $docSize,
        string $docType
    ): ?string {
        try {
            $this->ensureValidAccessToken($account);

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
            }

            $shopCipher = $account->shop_cipher;
            if (empty($shopCipher)) {
                return null;
            }

            $path = "/fulfillment/202309/packages/{$packageId}/shipping_documents";
            $timestamp = time();

            $queryParams = [
                'app_key'         => $account->app_key,
                'timestamp'       => (string) $timestamp,
                'shop_cipher'     => $shopCipher,
                'document_type'   => $docType,
                'document_format' => 'PDF',
            ];

            if (! empty($docSize)) {
                $queryParams['document_size'] = $docSize;
            }

            $sign = $this->generateSignature($path, $queryParams, $account->app_secret, '');
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::withoutVerifying()
                ->timeout(20)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                    'User-Agent'         => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                ])
                ->get($url);

            if (! $response->successful()) {
                Log::warning("TiktokSyncService fetchPackageShippingDocumentUrl HTTP {$response->status()} ({$packageId}, type={$docType}): " . $response->body());
                return null;
            }

            $json = $response->json();
            if (($json['code'] ?? -1) !== 0) {
                Log::info("TiktokSyncService fetchPackageShippingDocumentUrl API error ({$packageId}, type={$docType}): " . ($json['message'] ?? 'Error'));
                return null;
            }

            $docUrl = $json['data']['doc_url'] ?? null;
            Log::info("TiktokSyncService fetchPackageShippingDocumentUrl success ({$packageId}, type={$docType}): " . ($docUrl ? 'Found doc_url' : 'doc_url is empty'));
            return $docUrl;
        } catch (\Throwable $e) {
            Log::warning("TiktokSyncService fetchPackageShippingDocumentUrl exception ({$packageId}, type={$docType}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Synchronize TikTok Shop returns into cut_off_returns and update matching cut_off_orders.
     */
    public function syncReturnsToCutOff(TiktokAccount $account, ?int $timeFrom = null, ?int $timeTo = null): array
    {
        $timeTo = $timeTo ?: time();
        $timeFrom = $timeFrom ?: ($timeTo - (14 * 86400));

        $this->ensureValidAccessToken($account);

        if (empty($account->shop_cipher)) {
            $this->fetchAuthorizedShops($account);
        }

        $shopCipher = $account->shop_cipher;
        if (empty($shopCipher)) {
            throw new RuntimeException('Shop Cipher TikTok tidak ditemukan. Pastikan toko sudah terhubung dengan benar.');
        }

        $allReturns = [];

        // Pass 1: Cari berdasarkan waktu update agar retur lama yang baru berubah status/dikirim balik ikut tertangkap
        try {
            $updatedReturns = $this->fetchReturnsRawByFilter($account, $shopCipher, [
                'update_time_ge' => $timeFrom,
                'update_time_lt' => $timeTo,
            ]);
            foreach ($updatedReturns as $retId => $ret) {
                $allReturns[$retId] = $ret;
            }
        } catch (\Throwable $e) {
            $account->update([
                'last_sync_status' => 'failed',
                'last_sync_error'  => $e->getMessage(),
            ]);
            throw $e;
        }

        // Pass 2: Jaring pengaman berdasarkan waktu buat (create_time) pada rentang yang sama
        try {
            $createdReturns = $this->fetchReturnsRawByFilter($account, $shopCipher, [
                'create_time_ge' => $timeFrom,
                'create_time_lt' => $timeTo,
            ]);
            foreach ($createdReturns as $retId => $ret) {
                if (! isset($allReturns[$retId])) {
                    $allReturns[$retId] = $ret;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('TikTok Returns API create_time pass notice: ' . $e->getMessage());
        }

        // Pass 3: Tarik pesanan CANCELLED terbaru berdasarkan update_time + cek tracking kurir
        // agar paket lama (mis. 10-30 hari lalu) yang baru gagal terkirim & dikembalikan langsung tertangkap.
        $this->refreshRecentCancelledOrdersForLogistics($account, $shopCipher, $timeFrom, $timeTo);

        CutOffReturn::ensureReturnStageSchema();

        $createdCount = 0;
        $updatedCount = 0;
        $ordersLinkedCount = 0;

        DB::transaction(function () use (
            $account, $allReturns, $timeFrom, $timeTo,
            &$createdCount, &$updatedCount, &$ordersLinkedCount
        ) {
            $lastNoUrut = (int) (CutOffReturn::max('no_urut') ?? 0);

            // 1. Proses retur resmi dari endpoint TikTok Return & Refund API (/return_refund/202309/returns/search)
            foreach ($allReturns as $returnId => $ret) {
                $orderId    = trim((string) ($ret['order_id'] ?? ''));
                $createTime = ! empty($ret['create_time']) ? (int) $ret['create_time'] : time();
                $returnDate = Carbon::createFromTimestamp($createTime, 'Asia/Jakarta')->format('Y-m-d');

                $items = $ret['return_line_items']
                    ?? $ret['return_items']
                    ?? $ret['items']
                    ?? $ret['line_items']
                    ?? [];
                $firstItem = $items[0] ?? [];

                $totalQty = 0;
                foreach ($items as $it) {
                    $totalQty += max(1, (int) ($it['quantity'] ?? $it['amount'] ?? 1));
                }
                if ($totalQty <= 0) {
                    $totalQty = 1;
                }

                $orderCourier = null;
                $orderSku     = null;
                if (! empty($orderId)) {
                    $matchedOrder = CutOffOrder::where('order_number', $orderId)
                        ->select(['shipping_courier', 'sku_utama'])
                        ->first();
                    $orderCourier = $matchedOrder?->shipping_courier;
                    $orderSku     = $matchedOrder?->sku_utama;
                }

                $itemSku = ! empty($firstItem['seller_sku'])
                    ? trim((string) $firstItem['seller_sku'])
                    : (! empty($orderSku) ? trim((string) $orderSku) : null);

                $itemName = $itemSku
                    ?: (string) ($firstItem['sku_name'] ?? $firstItem['product_name'] ?? 'Produk TikTok Shop');
                if (count($items) > 1) {
                    $itemName .= ' (+' . (count($items) - 1) . ' item lainnya)';
                }

                $reason = trim((string) ($ret['return_reason_text'] ?? $ret['return_reason'] ?? $ret['reason'] ?? ''));
                $rawStatus = trim((string) ($ret['return_status'] ?? $ret['status'] ?? ''));
                $arbitrationStatus = strtoupper(trim((string) ($ret['arbitration_status'] ?? '')));

                // Jika masuk arbitrase/mediasi TikTok yang aktif dan belum selesai, tandai status agar masuk antrean Banding
                $effectiveReturnStatus = $rawStatus;
                if (
                    $arbitrationStatus === 'IN_PROGRESS'
                    && ! in_array(strtoupper($rawStatus), CutOffReturn::CLOSED_STATUSES, true)
                ) {
                    $effectiveReturnStatus = 'ARBITRATION_IN_PROGRESS';
                }

                $dueDateEpoch = $this->extractTiktokReturnDueDateEpoch($ret);
                $dueDate      = $dueDateEpoch ? Carbon::createFromTimestamp($dueDateEpoch, 'Asia/Jakarta') : null;
                $refundAmount = $this->extractTiktokRefundAmount($ret, $items);

                $keteranganParts = [];
                if (! empty($rawStatus)) {
                    $keteranganParts[] = "[{$rawStatus}]";
                }
                if ($arbitrationStatus !== '' && $arbitrationStatus !== 'NONE') {
                    $keteranganParts[] = "[Arbitrase: {$arbitrationStatus}]";
                }
                if (! empty($reason)) {
                    $keteranganParts[] = $reason;
                }
                $keterangan = implode(' ', $keteranganParts);

                $trackingNumber = trim((string) ($ret['return_tracking_number'] ?? $ret['tracking_number'] ?? '')) ?: null;

                $existing = $this->findExistingTiktokReturn((string) $returnId, $orderId);

                $stagePayload = CutOffReturn::resolveSyncStagePayload([
                    'return_status'           => $effectiveReturnStatus,
                    'return_logistics_status' => $ret['reverse_logistics_status'] ?? $ret['logistics_status'] ?? $ret['shipment_status'] ?? null,
                    'due_date_epoch'          => $dueDateEpoch,
                    'shipped_epoch'           => $ret['handover_time'] ?? $ret['ship_time'] ?? $ret['update_time'] ?? $createTime,
                    'api_eta_epoch'           => $ret['estimated_delivery_time'] ?? $ret['delivery_due_date'] ?? null,
                    'courier'                 => $ret['return_provider_name'] ?? $ret['shipping_provider_name'] ?? $orderCourier ?? '',
                    'existing'                => $existing,
                ]);

                if ($existing) {
                    $existing->update(array_merge([
                        'nama_barang_mp' => $itemName ?: $existing->nama_barang_mp,
                        'jml_produk_mp'  => $totalQty ?: $existing->jml_produk_mp,
                        'keterangan'     => $keterangan ?: $existing->keterangan,
                        'barcode'        => $trackingNumber ?: $existing->barcode,
                        'no_retur'       => (string) $returnId ?: $existing->no_retur,
                        'no_invoice_mp'  => $orderId ?: $existing->no_invoice_mp,
                        'due_date'       => $dueDate ?: $existing->due_date,
                        'return_status'  => $effectiveReturnStatus ?: $existing->return_status,
                        'refund_amount'  => $refundAmount ?: $existing->refund_amount,
                    ], $stagePayload));
                    $updatedCount++;
                } else {
                    $lastNoUrut++;
                    CutOffReturn::create(array_merge([
                        'no_urut'        => $lastNoUrut,
                        'marketplace'    => 'TT',
                        'tgl_input_mp'   => $returnDate,
                        'nama_barang_mp' => $itemName,
                        'jml_produk_mp'  => $totalQty,
                        'no_invoice_mp'  => $orderId,
                        'no_retur'       => (string) $returnId,
                        'tgl_rj'         => $returnDate,
                        'keterangan'     => $keterangan,
                        'barcode'        => $trackingNumber,
                        'due_date'       => $dueDate,
                        'return_status'  => $effectiveReturnStatus ?: null,
                        'refund_amount'  => $refundAmount,
                    ], $stagePayload));
                    $createdCount++;
                }

                if (! empty($orderId)) {
                    $cutOffOrder = CutOffOrder::where('order_number', $orderId)
                        ->where('channel', 'TT')
                        ->first();

                    if ($cutOffOrder) {
                        $cutOffOrder->update([
                            'order_status'  => 'RJ (Retur)',
                            'cancel_by'     => 'buyer',
                            'cancel_reason' => $reason ?: "Retur TikTok ({$rawStatus})",
                        ]);
                        $ordersLinkedCount++;
                    }
                }
            }

            // 2. Proteksi Tambahan: Sinkronkan pesanan TikTok di cut_off_orders yang sudah berstatus retur (bukan batal sebelum kirim)
            $startDateStr = Carbon::createFromTimestamp($timeFrom, 'Asia/Jakarta')->startOfDay()->toDateTimeString();
            $endDateStr   = Carbon::createFromTimestamp($timeTo, 'Asia/Jakarta')->endOfDay()->toDateTimeString();

            $returnedOrders = CutOffOrder::where('channel', 'TT')
                ->where(function ($q) {
                    $q->where('order_status', 'like', '%RJ%')
                      ->orWhere('order_status', 'like', '%Retur%')
                      ->orWhere('order_status', 'like', '%REFUND%');
                })
                ->whereBetween('order_date', [$startDateStr, $endDateStr])
                ->get();

            foreach ($returnedOrders as $order) {
                $orderNum = $order->order_number;
                $existing = CutOffReturn::where('marketplace', 'TT')
                    ->where('no_invoice_mp', $orderNum)
                    ->first();

                if (! $existing) {
                    $lastNoUrut++;
                    $orderDate = $order->order_date ? $order->order_date->format('Y-m-d') : now()->format('Y-m-d');
                    $fallbackStatus = stripos((string) $order->order_status, 'Selesai') !== false
                        ? 'RETURN_OR_REFUND_REQUEST_COMPLETE'
                        : 'RETURN_OR_REFUND_REQUEST_PENDING';

                    $stagePayload = CutOffReturn::resolveSyncStagePayload([
                        'return_status' => $fallbackStatus,
                        'shipped_epoch' => $order->order_date?->timestamp ?? time(),
                        'courier'       => $order->shipping_courier ?? '',
                    ]);

                    CutOffReturn::create(array_merge([
                        'no_urut'        => $lastNoUrut,
                        'marketplace'    => 'TT',
                        'tgl_input_mp'   => $orderDate,
                        'nama_barang_mp' => $order->sku_utama ?: ($order->product_name ?? 'Produk TikTok Shop'),
                        'jml_produk_mp'  => $order->qty ?: 1,
                        'no_invoice_mp'  => $orderNum,
                        'no_retur'       => 'RET-TT-' . $orderNum,
                        'tgl_rj'         => $orderDate,
                        'keterangan'     => "[{$order->order_status}] " . ($order->cancel_reason ?? 'Pengajuan retur TikTok'),
                        'barcode'        => $order->shipping_courier,
                        'return_status'  => $fallbackStatus,
                    ], $stagePayload));
                    $createdCount++;
                }
            }

            // 3. Masalah Pengiriman & Logistik (gagal kirim / dikembalikan kepada penjual setelah sempat pickup)
            $logisticsSince = Carbon::createFromTimestamp($timeFrom, 'Asia/Jakarta')->startOfDay();
            $activeLogisticsOrderSns = CutOffReturn::query()
                ->forStage('logistics_issue')
                ->where('marketplace', 'TT')
                ->where(function ($q) {
                    $q->whereNull('return_logistics_status')
                      ->orWhere('return_logistics_status', '!=', 'LOGISTICS_RETURNED_TO_SELLER');
                })
                ->pluck('no_invoice_mp')
                ->filter()
                ->values()
                ->all();

            $logisticsCandidates = TiktokOrder::where('tiktok_account_id', $account->id)
                ->where(function ($q) use ($logisticsSince, $activeLogisticsOrderSns) {
                    $q->where('order_created_at', '>=', $logisticsSince)
                      ->orWhere('last_synced_at', '>=', $logisticsSince);
                    if (! empty($activeLogisticsOrderSns)) {
                        $q->orWhereIn('order_sn', $activeLogisticsOrderSns);
                    }
                })
                ->where(function ($q) {
                    $q->whereIn('order_status', ['CANCELLED', 'IN_CANCEL'])
                      ->orWhereIn('logistics_status', CutOffReturn::LOGISTICS_ISSUE_LOGISTICS_STATUSES);
                })
                ->get();

            foreach ($logisticsCandidates as $candidateOrder) {
                $syncResult = CutOffReturn::syncLogisticsIssueOrder('TT', $candidateOrder, $lastNoUrut);
                if ($syncResult === 'created') {
                    $createdCount++;
                } elseif ($syncResult === 'updated') {
                    $updatedCount++;
                }
            }

            CutOffReturn::pruneFalseLogisticsIssues();
        });

        $account->update([
            'last_synced_at'   => now(),
            'last_sync_status' => 'success',
            'last_sync_error'  => null,
        ]);

        return [
            'total_fetched' => count($allReturns),
            'created'       => $createdCount,
            'updated'       => $updatedCount,
            'orders_linked' => $ordersLinkedCount,
            'message'       => "Sinkronisasi Retur TikTok sukses! {$createdCount} retur baru ditambahkan, {$updatedCount} diperbarui, dan {$ordersLinkedCount} pesanan di Pesanan Cut Off otomatis disinkronkan ke status 'RJ (Retur)'.",
        ];
    }

    /**
     * Tarik pesanan CANCELLED terbaru dari TikTok Orders Search API berdasarkan update_time
     * dan perkaya riwayat tracking kurir agar kasus pengantaran gagal/dikembalikan langsung terdeteksi.
     */
    private function refreshRecentCancelledOrdersForLogistics(
        TiktokAccount $account,
        string $shopCipher,
        int $timeFrom,
        int $timeTo
    ): void {
        if (! class_exists(TiktokOrder::class) || ! Schema::hasTable('tiktok_orders')) {
            return;
        }

        $lookbackFrom = $timeFrom;

        try {
            $path = '/order/202309/orders/search';
            $pageToken = null;
            $pageCount = 0;
            $maxPages = 4;

            do {
                $pageCount++;
                $queryParams = [
                    'app_key'     => $account->app_key,
                    'timestamp'   => (string) time(),
                    'shop_cipher' => $shopCipher,
                    'page_size'   => '50',
                ];
                $bodyPayload = [
                    'order_status'   => 'CANCELLED',
                    'update_time_ge' => $lookbackFrom,
                    'update_time_lt' => $timeTo,
                    'page_size'      => 50,
                ];
                if (! empty($pageToken)) {
                    $bodyPayload['page_token'] = $pageToken;
                }
                $bodyJson = json_encode($bodyPayload) ?: '{}';
                $queryParams['sign'] = $this->generateSignature($path, $queryParams, $account->app_secret, $bodyJson);

                $response = Http::timeout(20)
                    ->withHeaders([
                        'x-tts-access-token' => $account->access_token,
                        'Content-Type'       => 'application/json',
                    ])
                    ->withBody($bodyJson, 'application/json')
                    ->send('POST', $this->openHost . $path . '?' . http_build_query($queryParams));

                if (! $response->successful()) {
                    break;
                }
                $res = $response->json();
                if (($res['code'] ?? -1) !== 0) {
                    break;
                }

                $orders = $res['data']['orders'] ?? [];
                foreach ($orders as $order) {
                    $orderId = (string) ($order['id'] ?? '');
                    if ($orderId === '') {
                        continue;
                    }

                    $lineItems = $order['line_items'] ?? [];
                    $pkgList   = ! empty($order['package_list']) ? $order['package_list'] : ($order['packages'] ?? []);
                    $firstPkg  = $pkgList[0] ?? [];
                    $packageId = $firstPkg['package_id'] ?? $firstPkg['id'] ?? ($lineItems[0]['package_id'] ?? null);
                    $packageId = (! empty($packageId) && ! str_starts_with((string) $packageId, 'PKG-'))
                        ? (string) $packageId
                        : ('PKG-' . $orderId);

                    $shippingCarrier = $order['shipping_provider']
                        ?? $order['delivery_option_name']
                        ?? ($firstPkg['shipping_provider_name'] ?? 'J&T Express');
                    $trackingNumber = $order['tracking_number']
                        ?? ($firstPkg['tracking_number'] ?? null)
                        ?? ($firstPkg['tracking_id'] ?? null);

                    $payment = $order['payment'] ?? [];
                    $orderAmount = (float) ($payment['total_amount'] ?? $payment['original_total_product_price'] ?? 0);
                    $createTime = $order['create_time'] ?? null;
                    $orderDate = $createTime
                        ? Carbon::createFromTimestamp((int) $createTime, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                        : now('Asia/Jakarta')->toDateTimeString();

                    $recip = $order['recipient_address'] ?? [];
                    $paymentMethod = $order['payment_method_name'] ?? $payment['payment_method_name'] ?? null;
                    if (! empty($order['is_cod']) || stripos((string) $paymentMethod, 'cod') !== false) {
                        $paymentMethod = 'COD (Bayar di Tempat)';
                    }

                    $existingOrder = TiktokOrder::where('tiktok_account_id', $account->id)
                        ->where('order_sn', $orderId)
                        ->first();
                    $existingRaw = $existingOrder?->raw_payload;
                    if (is_string($existingRaw)) {
                        $existingRaw = json_decode($existingRaw, true);
                    }
                    if (is_array($existingRaw) && ! empty($existingRaw['_tracking_events'])) {
                        $order['_tracking_events'] = $existingRaw['_tracking_events'];
                        if (! empty($existingRaw['_transit_status'])) {
                            $order['_transit_status'] = $existingRaw['_transit_status'];
                        }
                    }

                    $arrangedEpoch = ! empty($order['collection_time'])
                        ? (int) $order['collection_time']
                        : (! empty($order['rts_time']) ? (int) $order['rts_time'] : null);

                    TiktokOrder::updateOrCreate(
                        [
                            'tiktok_account_id' => $account->id,
                            'order_sn'          => $orderId,
                        ],
                        [
                            'package_number'       => $packageId,
                            'order_status'         => strtoupper((string) ($order['order_status'] ?? $order['status'] ?? 'CANCELLED')),
                            'logistics_status'     => $order['fulfillment_type'] ?? ($existingOrder?->logistics_status),
                            'shipping_carrier'     => $shippingCarrier,
                            'tracking_number'      => $trackingNumber,
                            'buyer_user_id'        => $order['buyer_uid'] ?? null,
                            'buyer_username'       => $order['buyer_email'] ?? $recip['name'] ?? $order['buyer_uid'] ?? null,
                            'items_json'           => $this->buildOrderItemsJson($lineItems),
                            'package_list_json'    => $pkgList,
                            'payment_method'       => $paymentMethod,
                            'is_cod'               => ! empty($order['is_cod']),
                            'total_amount'         => $orderAmount,
                            'cancel_by'            => ! empty($order['cancel_user']) ? ucfirst(strtolower((string) $order['cancel_user'])) : null,
                            'cancel_reason'        => $order['cancel_reason'] ?? $order['cancellation']['cancel_reason'] ?? null,
                            'buyer_cancel_reason'  => $order['buyer_cancel_reason'] ?? null,
                            'order_created_at'     => $orderDate,
                            'shipping_arranged_at' => $arrangedEpoch
                                ? Carbon::createFromTimestamp($arrangedEpoch, 'Asia/Jakarta')
                                : $existingOrder?->shipping_arranged_at,
                            'raw_payload'          => json_encode($order),
                            'last_synced_at'       => now(),
                        ]
                    );
                }

                $pageToken = $res['data']['next_page_token'] ?? null;
            } while (! empty($pageToken) && $pageCount < $maxPages);
        } catch (\Throwable $e) {
            Log::warning('TikTok cancelled orders search notice: ' . $e->getMessage());
        }

        // Perkaya tracking kurir secara paralel untuk order CANCELLED ber-resi agar status kembali ke penjual akurat
        try {
            $sinceDate = Carbon::createFromTimestamp($lookbackFrom, 'Asia/Jakarta')->startOfDay();
            $activeLogisticsOrderSns = CutOffReturn::query()
                ->forStage('logistics_issue')
                ->where('marketplace', 'TT')
                ->where(function ($q) {
                    $q->whereNull('return_logistics_status')
                      ->orWhere('return_logistics_status', '!=', 'LOGISTICS_RETURNED_TO_SELLER');
                })
                ->pluck('no_invoice_mp')
                ->filter()
                ->values()
                ->all();

            $needsTracking = TiktokOrder::where('tiktok_account_id', $account->id)
                ->whereIn('order_status', ['CANCELLED', 'IN_CANCEL'])
                ->whereNotNull('tracking_number')
                ->where('tracking_number', '!=', '')
                ->where(function ($q) use ($sinceDate, $activeLogisticsOrderSns) {
                    $q->where('order_created_at', '>=', $sinceDate)
                      ->orWhere('last_synced_at', '>=', $sinceDate);
                    if (! empty($activeLogisticsOrderSns)) {
                        $q->orWhereIn('order_sn', $activeLogisticsOrderSns);
                    }
                })
                ->orderByDesc('id')
                ->take(100)
                ->get();

            /** @var array<int, array{candidate: TiktokOrder, raw: array<string, mixed>}> $toFetch */
            $toFetch = [];
            foreach ($needsTracking as $candidate) {
                $raw = $candidate->raw_payload;
                if (is_string($raw)) {
                    $raw = json_decode($raw, true);
                }
                $raw = is_array($raw) ? $raw : [];

                if (! empty($raw['_tracking_events'])) {
                    $detectedExisting = CutOffReturn::detectLogisticsIssueFromOrder($candidate);
                    if (($detectedExisting['logistics_status'] ?? '') === 'LOGISTICS_RETURNED_TO_SELLER') {
                        continue;
                    }
                }

                $reasonLower = strtolower((string) ($candidate->cancel_reason ?? $raw['cancel_reason'] ?? ''));
                $noPickup = empty($raw['collection_time']) && empty($raw['rts_time']) && empty($candidate->shipping_arranged_at);
                if ($noPickup && (
                    str_contains($reasonLower, 'unpaid')
                    || str_contains($reasonLower, 'payment')
                    || str_contains($reasonLower, 'belum bayar')
                    || str_contains($reasonLower, 'pembayaran')
                )) {
                    continue;
                }

                $toFetch[] = ['candidate' => $candidate, 'raw' => $raw];
                if (count($toFetch) >= 75) {
                    break;
                }
            }

            foreach (array_chunk($toFetch, 15) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $account, $shopCipher) {
                    foreach ($chunk as $idx => $entry) {
                        $orderSn = (string) $entry['candidate']->order_sn;
                        $path = "/fulfillment/202309/orders/{$orderSn}/tracking";
                        $queryParams = [
                            'app_key'     => (string) $account->app_key,
                            'timestamp'   => (string) time(),
                            'shop_cipher' => $shopCipher,
                        ];
                        $queryParams['sign'] = $this->generateSignature($path, $queryParams, (string) $account->app_secret, '');
                        $url = $this->openHost . $path . '?' . http_build_query($queryParams);

                        $pool->as((string) $idx)
                            ->timeout(12)
                            ->withHeaders([
                                'x-tts-access-token' => (string) $account->access_token,
                                'Content-Type'       => 'application/json',
                            ])
                            ->get($url);
                    }
                });

                foreach ($chunk as $idx => $entry) {
                    $resp = $responses[(string) $idx] ?? null;
                    if (! ($resp instanceof \Illuminate\Http\Client\Response) || ! $resp->successful()) {
                        continue;
                    }
                    $json = $resp->json();
                    if (($json['code'] ?? -1) !== 0) {
                        continue;
                    }
                    $trackData = $json['data'] ?? [];
                    $trackList = $trackData['track_list'] ?? [];
                    if (! empty($trackList) || ! empty($trackData['transit_status'])) {
                        $raw = $entry['raw'];
                        $raw['_tracking_events'] = $trackList;
                        if (! empty($trackData['transit_status'])) {
                            $raw['_transit_status'] = $trackData['transit_status'];
                        }
                        $entry['candidate']->update([
                            'raw_payload' => json_encode($raw),
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('TikTok cancelled order tracking enrich notice: ' . $e->getMessage());
        }
    }

    /**
     * Panggil POST /return_refund/202309/returns/search dengan paginasi query parameter page_token.
     *
     * @param  array<string, int>  $timeFilter
     * @return array<string, array<string, mixed>>
     */
    private function fetchReturnsRawByFilter(
        TiktokAccount $account,
        string $shopCipher,
        array $timeFilter,
        int $maxPages = 10
    ): array {
        $results   = [];
        $path      = '/return_refund/202309/returns/search';
        $pageToken = null;
        $pageCount = 0;

        do {
            $pageCount++;
            $timestamp = time();

            $queryParams = [
                'app_key'     => $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
                'page_size'   => '50',
            ];
            if (! empty($pageToken)) {
                $queryParams['page_token'] = $pageToken;
            }

            $bodyJson = json_encode($timeFilter);
            $sign     = $this->generateSignature($path, $queryParams, $account->app_secret, $bodyJson);
            $queryParams['sign'] = $sign;

            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(25)
                ->withHeaders([
                    'x-tts-access-token' => $account->access_token,
                    'Content-Type'       => 'application/json',
                ])
                ->withBody($bodyJson, 'application/json')
                ->send('POST', $url);

            if (! $response->successful()) {
                $errData = $response->json();
                $detail  = is_array($errData) ? ($errData['message'] ?? $response->body()) : $response->body();
                throw new RuntimeException($this->formatTiktokReturnApiError((string) $response->status(), (string) $detail));
            }

            $res = $response->json();
            if (($res['code'] ?? -1) !== 0) {
                $code = (string) ($res['code'] ?? -1);
                $msg  = (string) ($res['message'] ?? 'Unknown error');
                throw new RuntimeException($this->formatTiktokReturnApiError($code, $msg));
            }

            $pageReturns = $res['data']['return_orders'] ?? $res['data']['returns'] ?? [];
            foreach ($pageReturns as $ret) {
                $retId = trim((string) ($ret['return_id'] ?? $ret['id'] ?? ''));
                if ($retId !== '') {
                    $results[$retId] = $ret;
                }
            }

            $pageToken = $res['data']['next_page_token'] ?? null;
        } while (! empty($pageToken) && $pageCount < $maxPages);

        return $results;
    }

    /**
     * Format pesan error TikTok Return API agar admin tahu jika API scope belum aktif / perlu otorisasi ulang.
     */
    private function formatTiktokReturnApiError(string $code, string $message): string
    {
        $combined = strtolower($code . ' ' . $message);
        $isPermissionIssue = str_contains($combined, 'permission')
            || str_contains($combined, 'scope')
            || str_contains($combined, 'auth')
            || str_contains($combined, 'forbidden')
            || str_contains($combined, '401')
            || str_contains($combined, '403')
            || str_contains($combined, '10500')
            || str_contains($combined, '36009');

        $hint = $isPermissionIssue
            ? " Pastikan API Scope 'Return & Refund Basic' (seller.return_refund.basic) sudah diaktifkan di TikTok Shop Partner Center lalu klik Hubungkan Ulang Toko di menu Pengaturan > Integrasi TikTok."
            : '';

        return "TikTok Return API error ({$code}): {$message}.{$hint}";
    }

    /**
     * Ekstrak deadline aksi seller terdekat dari payload TikTok Return API v202309.
     */
    private function extractTiktokReturnDueDateEpoch(array $ret): ?int
    {
        $normalize = static function ($raw): ?int {
            if (empty($raw) || ! is_numeric($raw)) {
                return null;
            }
            $val = (int) $raw;
            return $val > 9999999999 ? (int) ($val / 1000) : $val;
        };

        $nextActions = $ret['seller_next_action_response'] ?? null;
        if (is_array($nextActions)) {
            $deadlines = [];
            if (isset($nextActions['deadline'])) {
                $ts = $normalize($nextActions['deadline']);
                if ($ts) {
                    $deadlines[] = $ts;
                }
            } else {
                foreach ($nextActions as $actionItem) {
                    if (is_array($actionItem) && ! empty($actionItem['deadline'])) {
                        $ts = $normalize($actionItem['deadline']);
                        if ($ts) {
                            $deadlines[] = $ts;
                        }
                    }
                }
            }
            if (! empty($deadlines)) {
                return min($deadlines);
            }
        }

        return $normalize($ret['deadline'] ?? $ret['due_date'] ?? null);
    }

    /**
     * Ekstrak total nominal refund dari object atau scalar refund_amount TikTok API.
     *
     * @param  array<string, mixed>  $ret
     * @param  array<int, array<string, mixed>>  $items
     */
    private function extractTiktokRefundAmount(array $ret, array $items): ?float
    {
        $parseAmountObj = static function ($val): float {
            if (is_numeric($val)) {
                return (float) $val;
            }
            if (is_array($val)) {
                foreach (['refund_total', 'refund_subtotal', 'total_amount', 'amount'] as $key) {
                    if (isset($val[$key]) && is_numeric($val[$key])) {
                        return (float) $val[$key];
                    }
                }
            }
            return 0.0;
        };

        $orderLevel = $parseAmountObj($ret['refund_amount'] ?? $ret['return_amount'] ?? null);
        if ($orderLevel > 0) {
            return $orderLevel;
        }

        $sum = 0.0;
        foreach ($items as $item) {
            $sum += $parseAmountObj($item['refund_amount'] ?? $item['return_amount'] ?? null);
        }

        return $sum > 0 ? $sum : null;
    }

    /**
     * Cari record retur TikTok yang sudah ada berdasarkan no_retur resmi atau fallback order ID tanpa menimpa return_id lain.
     */
    private function findExistingTiktokReturn(string $returnId, string $orderId): ?CutOffReturn
    {
        if ($returnId !== '') {
            $byReturnId = CutOffReturn::where('marketplace', 'TT')
                ->where('no_retur', $returnId)
                ->first();
            if ($byReturnId) {
                return $byReturnId;
            }
        }

        if ($orderId !== '') {
            return CutOffReturn::where('marketplace', 'TT')
                ->where('no_invoice_mp', $orderId)
                ->where(function ($q) use ($returnId) {
                    $q->whereNull('no_retur')
                      ->orWhere('no_retur', '')
                      ->orWhere('no_retur', 'like', 'RET-TT-%')
                      ->orWhere('no_retur', 'like', 'RJ/%');
                    if ($returnId !== '') {
                        $q->orWhere('no_retur', $returnId);
                    }
                })
                ->first();
        }

        return null;
    }

    /**
     * Map TikTok Shop status to clean user-friendly text.
     */
    private function mapOrderStatus(string $raw): string
    {
        return match (strtoupper($raw)) {
            'UNPAID'             => 'Belum Bayar',
            'ON_HOLD'            => 'Tertahan',
            'AWAITING_SHIPMENT'  => 'Perlu Dikirim',
            'AWAITING_COLLECTION'=> 'Menunggu Pickup',
            'IN_TRANSIT'         => 'Dikirim',
            'DELIVERED'          => 'Tiba di Tujuan',
            'COMPLETED'          => 'Selesai',
            'CANCELLED'          => 'Batal',
            'REFUND_REQUESTED'   => 'RJ (Pengajuan Retur)',
            'REFUNDED'           => 'RJ (Retur Selesai)',
            default              => ! empty($raw) ? ucfirst(strtolower(str_replace('_', ' ', $raw))) : 'Diproses',
        };
    }

    /**
     * Pastikan skema tabel tiktok_products dan history zero out tersedia.
     */
    public function ensureProductSchema(): void
    {
        try {
            if (! Schema::hasTable('tiktok_products')) {
                Schema::create('tiktok_products', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('tiktok_account_id')->nullable()->index();
                    $table->string('item_id', 64)->index();
                    $table->string('model_id', 64)->default('0')->index();
                    $table->string('item_name', 255);
                    $table->string('model_name', 255)->nullable();
                    $table->string('sku', 100)->nullable()->index();
                    $table->string('manual_item_code', 50)->nullable()->index();
                    $table->integer('stock')->default(0)->index();
                    $table->integer('reserved_stock')->default(0);
                    $table->integer('locked_campaign_qty')->default(0);
                    $table->boolean('was_campaign_locked')->default(false)->index();
                    $table->decimal('price', 15, 2)->default(0);
                    $table->integer('sales')->default(0)->index();
                    $table->string('item_status', 50)->default('ACTIVATE');
                    $table->boolean('has_model')->default(false);
                    $table->dateTime('last_synced_at')->nullable()->index();
                    $table->json('raw_data')->nullable();
                    $table->timestamps();

                    $table->unique(['tiktok_account_id', 'item_id', 'model_id'], 'tiktok_prod_unique_variant');
                });
            }

            if (! Schema::hasTable('tiktok_stock_zero_batches')) {
                Schema::create('tiktok_stock_zero_batches', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('tiktok_account_id')->nullable()->index();
                    $table->string('batch_code', 40)->unique();
                    $table->string('source', 40)->default('bulk')->index();
                    $table->string('note', 255)->nullable();
                    $table->integer('total_requested')->default(0);
                    $table->integer('zeroed_count')->default(0);
                    $table->integer('failed_count')->default(0);
                    $table->integer('restored_count')->default(0);
                    $table->string('status', 30)->default('zeroed')->index();
                    $table->unsignedBigInteger('zeroed_by')->nullable()->index();
                    $table->string('zeroed_by_name', 120)->nullable();
                    $table->timestamp('zeroed_at')->nullable()->index();
                    $table->unsignedBigInteger('restored_by')->nullable()->index();
                    $table->string('restored_by_name', 120)->nullable();
                    $table->timestamp('restored_at')->nullable()->index();
                    $table->timestamps();
                });
            }

            if (! Schema::hasTable('tiktok_stock_zero_items')) {
                Schema::create('tiktok_stock_zero_items', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('batch_id')->index();
                    $table->unsignedBigInteger('tiktok_account_id')->nullable()->index();
                    $table->unsignedBigInteger('tiktok_product_id')->nullable()->index();
                    $table->string('item_id', 64)->index();
                    $table->string('model_id', 64)->default('0')->index();
                    $table->string('item_name', 255);
                    $table->string('model_name', 255)->nullable();
                    $table->string('sku', 100)->nullable()->index();
                    $table->integer('previous_stock')->default(0);
                    $table->integer('previous_reserved_stock')->default(0);
                    $table->integer('previous_locked_campaign_qty')->default(0);
                    $table->boolean('previous_was_campaign_locked')->default(false);
                    $table->integer('zeroed_stock')->default(0);
                    $table->string('status', 30)->default('zeroed')->index();
                    $table->text('error_message')->nullable();
                    $table->unsignedBigInteger('restored_by')->nullable();
                    $table->string('restored_by_name', 120)->nullable();
                    $table->timestamp('restored_at')->nullable()->index();
                    $table->timestamps();
                });
            }

            $account = TiktokAccount::firstOrCreate(
                ['id' => 1],
                [
                    'account_name'      => 'RecordShoesOfficial',
                    'shop_id'           => '7494083438199277309',
                    'connection_status' => 'connected',
                    'status'            => 'active',
                ]
            );

            // Inisialisasi katalog demo hanya jika toko belum terhubung ke TikTok API aktif
            if (! ($account->isConnected() && ! empty($account->access_token))
                && \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->count() === 0) {
                $this->seedInitialProducts($account);
            }
        } catch (\Throwable $e) {
            Log::warning('TiktokSyncService ensureProductSchema notice: ' . $e->getMessage());
        }
    }

    /**
     * Seed katalog produk TikTok awal (Record Shoes Official) agar staf langsung dapat mengelola stok.
     */
    public function seedInitialProducts(TiktokAccount $account): int
    {
        $now = now();
        $catalog = [
            [
                'item_id'   => '172948291028301',
                'item_name' => 'RECORD KYLIE SEPATU SNEAKERS SEKOLAH ANAK SMP SMA CEWE BLACK HITAM/PUTIH 12 TH KEATAS TALI 33-40',
                'price'     => 189999,
                'has_model' => true,
                'variants'  => [
                    ['model_id' => '201', 'name' => 'Hitam, 33 (21.5cm)', 'sku' => 'RECORD-KYLIE-H-33_01224633', 'stock' => 18, 'sales' => 5],
                    ['model_id' => '202', 'name' => 'Hitam, 34 (22.0cm)', 'sku' => 'RECORD-KYLIE-H-34_01224634', 'stock' => 24, 'sales' => 8],
                    ['model_id' => '203', 'name' => 'Hitam, 35 (22.5cm)', 'sku' => 'RECORD-KYLIE-H-35_01224635', 'stock' => 30, 'sales' => 12],
                    ['model_id' => '204', 'name' => 'Hitam, 36 (23.0cm)', 'sku' => 'RECORD-KYLIE-H-36_01224636', 'stock' => 15, 'sales' => 9],
                    ['model_id' => '205', 'name' => 'Hitam, 37 (23.5cm)', 'sku' => 'RECORD-KYLIE-H-37_01224637', 'stock' => 22, 'sales' => 14],
                    ['model_id' => '206', 'name' => 'Hitam, 38 (24.0cm)', 'sku' => 'RECORD-KYLIE-H-38_01224638', 'stock' => 28, 'sales' => 11],
                    ['model_id' => '207', 'name' => 'Hitam, 39 (24.5cm)', 'sku' => 'RECORD-KYLIE-H-39_01224639', 'stock' => 12, 'sales' => 7],
                    ['model_id' => '208', 'name' => 'Hitam, 40 (25.0cm)', 'sku' => 'RECORD-KYLIE-H-40_01224640', 'stock' => 0,  'sales' => 16, 'locked_campaign_qty' => 5, 'was_campaign_locked' => true],
                    ['model_id' => '209', 'name' => 'Putih, 34 (22.0cm)', 'sku' => 'RECORD-KYLIE-P-34_01224734', 'stock' => 20, 'sales' => 6],
                    ['model_id' => '210', 'name' => 'Putih, 35 (22.5cm)', 'sku' => 'RECORD-KYLIE-P-35_01224735', 'stock' => 25, 'sales' => 10],
                    ['model_id' => '211', 'name' => 'Putih, 36 (23.0cm)', 'sku' => 'RECORD-KYLIE-P-36_01224736', 'stock' => 18, 'sales' => 7],
                    ['model_id' => '212', 'name' => 'Putih, 37 (23.5cm)', 'sku' => 'RECORD-KYLIE-P-37_01224737', 'stock' => 14, 'sales' => 8],
                    ['model_id' => '213', 'name' => 'Putih, 38 (24.0cm)', 'sku' => 'RECORD-KYLIE-P-38_01224738', 'stock' => 32, 'sales' => 15],
                    ['model_id' => '214', 'name' => 'Hitam Putih, 36 (23.0cm)', 'sku' => 'RECORD-DONNA-HP-36_01219836', 'stock' => 26, 'sales' => 11],
                    ['model_id' => '215', 'name' => 'Hitam Putih, 37 (23.5cm)', 'sku' => 'RECORD-DONNA-HP-37_01219837', 'stock' => 19, 'sales' => 9],
                    ['model_id' => '216', 'name' => 'Hitam Putih, 38 (24.0cm)', 'sku' => 'RECORD-DONNA-HP-38_01219838', 'stock' => 35, 'sales' => 13],
                ],
            ],
            [
                'item_id'   => '172948291028302',
                'item_name' => 'RECORD NOVA KIDS FASHION Sepatu Lampu Anak LAKI LED PAUD VELKRO 1-7 THN Model Robot 26-31',
                'price'     => 189999,
                'has_model' => true,
                'variants'  => [
                    ['model_id' => '301', 'name' => 'NO LED SPIDER ABU, 26 (16.0cm)', 'sku' => 'RECORD-SPK17B-AB-26_01226126', 'stock' => 15, 'sales' => 4],
                    ['model_id' => '302', 'name' => 'NO LED SPIDER ABU, 27 (16.5cm)', 'sku' => 'RECORD-SPK17B-AB-27_01226127', 'stock' => 18, 'sales' => 6],
                    ['model_id' => '303', 'name' => 'NO LED SPIDER ABU, 28 (17.0cm)', 'sku' => 'RECORD-SPK17B-AB-28_01226128', 'stock' => 22, 'sales' => 9],
                    ['model_id' => '304', 'name' => 'NO LED SPIDER ABU, 29 (17.5cm)', 'sku' => 'RECORD-SPK17B-AB-29_01226129', 'stock' => 16, 'sales' => 5],
                    ['model_id' => '305', 'name' => 'NO LED SPIDER ABU, 30 (18.0cm)', 'sku' => 'RECORD-SPK17B-AB-30_01226130', 'stock' => 24, 'sales' => 8],
                    ['model_id' => '306', 'name' => 'NO LED SPIDER ABU, 31 (18.5cm)', 'sku' => 'RECORD-SPK17B-AB-31_01226131', 'stock' => 12, 'sales' => 3],
                    ['model_id' => '307', 'name' => 'MOTOBIKE SITRUN, 26 (16.0cm)', 'sku' => 'RECORD-SPK19-SB-26_01225426', 'stock' => 14, 'sales' => 4],
                    ['model_id' => '308', 'name' => 'MOTOBIKE SITRUN, 27 (16.5cm)', 'sku' => 'RECORD-SPK19-SB-27_01225427', 'stock' => 19, 'sales' => 7],
                    ['model_id' => '309', 'name' => 'MOTOBIKE SITRUN, 28 (17.0cm)', 'sku' => 'RECORD-SPK19-SB-28_01225428', 'stock' => 25, 'sales' => 11],
                    ['model_id' => '310', 'name' => 'MOTOBIKE SITRUN, 29 (17.5cm)', 'sku' => 'RECORD-SPK19-SB-29_01225429', 'stock' => 20, 'sales' => 6],
                    ['model_id' => '311', 'name' => 'MOTOBIKE SITRUN, 30 (18.0cm)', 'sku' => 'RECORD-SPK19-SB-30_01225430', 'stock' => 17, 'sales' => 8],
                    ['model_id' => '312', 'name' => 'MOTOBIKE SITRUN, 31 (18.5cm)', 'sku' => 'RECORD-SPK19-SB-31_01225431', 'stock' => 11, 'sales' => 5],
                ],
            ],
            [
                'item_id'   => '172948291028303',
                'item_name' => 'RECORD IONIQ SEPATU SNEAKER SEKOLAH ANAK TK SD SMP UNISEX BLACK HITAM PUTIH PEREKAT 30-37',
                'price'     => 189999,
                'has_model' => true,
                'variants'  => [
                    ['model_id' => '401', 'name' => 'CONFERO-TUCSON P/H, 32 (20.5CM)', 'sku' => 'RECORD-TUCSON-PH-32_01240232', 'stock' => 16, 'sales' => 4],
                    ['model_id' => '402', 'name' => 'CONFERO-TUCSON P/H, 33 (21.0CM)', 'sku' => 'RECORD-TUCSON-PH-33_01240233', 'stock' => 21, 'sales' => 6],
                    ['model_id' => '403', 'name' => 'CONFERO-TUCSON P/H, 34 (21.5CM)', 'sku' => 'RECORD-TUCSON-PH-34_01240234', 'stock' => 28, 'sales' => 9],
                    ['model_id' => '404', 'name' => 'CONFERO-TUCSON P/H, 35 (22.0CM)', 'sku' => 'RECORD-TUCSON-PH-35_01240235', 'stock' => 25, 'sales' => 8],
                    ['model_id' => '405', 'name' => 'CONFERO-TUCSON P/H, 36 (22.5CM)', 'sku' => 'RECORD-TUCSON-PH-36_01240236', 'stock' => 30, 'sales' => 14],
                    ['model_id' => '406', 'name' => 'CONFERO-TUCSON P/H, 37 (23.0CM)', 'sku' => 'RECORD-TUCSON-PH-37_01240237', 'stock' => 18, 'sales' => 7],
                ],
            ],
            [
                'item_id'   => '172948291028304',
                'item_name' => 'RECORD CONFERO-TUCSON SEPATU SNEAKERS CASUAL PRIA WANITA HITAM PUTIH 36-43',
                'price'     => 199000,
                'has_model' => true,
                'variants'  => [
                    ['model_id' => '501', 'name' => 'Hitam Putih, 38 (24.0cm)', 'sku' => 'RECORD-CONFERO-HP-38_01239838', 'stock' => 24, 'sales' => 9],
                    ['model_id' => '502', 'name' => 'Hitam Putih, 39 (24.5cm)', 'sku' => 'RECORD-CONFERO-HP-39_01239839', 'stock' => 31, 'sales' => 12],
                    ['model_id' => '503', 'name' => 'Hitam Putih, 40 (25.0cm)', 'sku' => 'RECORD-CONFERO-HP-40_01239840', 'stock' => 36, 'sales' => 15],
                    ['model_id' => '504', 'name' => 'Hitam Putih, 41 (25.5cm)', 'sku' => 'RECORD-CONFERO-HP-41_01239841', 'stock' => 29, 'sales' => 11],
                    ['model_id' => '505', 'name' => 'Hitam Putih, 42 (26.0cm)', 'sku' => 'RECORD-CONFERO-HP-42_01239842', 'stock' => 22, 'sales' => 8],
                    ['model_id' => '506', 'name' => 'Hitam Putih, 43 (26.5cm)', 'sku' => 'RECORD-CONFERO-HP-43_01239843', 'stock' => 17, 'sales' => 5],
                ],
            ],
            [
                'item_id'   => '172948291028305',
                'item_name' => 'RECORD SPARK SEPATU OLAHRAGA RUNNING JOGGING GYM PRIA WANITA HITAM ABU 38-44',
                'price'     => 219000,
                'has_model' => true,
                'variants'  => [
                    ['model_id' => '601', 'name' => 'Hitam Abu, 38 (24.0cm)', 'sku' => 'RECORD-SPARK-HA-38_01248838', 'stock' => 19, 'sales' => 7],
                    ['model_id' => '602', 'name' => 'Hitam Abu, 39 (24.5cm)', 'sku' => 'RECORD-SPARK-HA-39_01248839', 'stock' => 27, 'sales' => 10],
                    ['model_id' => '603', 'name' => 'Hitam Abu, 40 (25.0cm)', 'sku' => 'RECORD-SPARK-HA-40_01248840', 'stock' => 33, 'sales' => 14],
                    ['model_id' => '604', 'name' => 'Hitam Abu, 41 (25.5cm)', 'sku' => 'RECORD-SPARK-HA-41_01248841', 'stock' => 25, 'sales' => 9],
                    ['model_id' => '605', 'name' => 'Hitam Abu, 42 (26.0cm)', 'sku' => 'RECORD-SPARK-HA-42_01248842', 'stock' => 20, 'sales' => 8],
                    ['model_id' => '606', 'name' => 'Hitam Abu, 43 (26.5cm)', 'sku' => 'RECORD-SPARK-HA-43_01248843', 'stock' => 14, 'sales' => 4],
                ],
            ],
        ];

        $insertedCount = 0;
        foreach ($catalog as $prod) {
            foreach ($prod['variants'] as $var) {
                \App\Models\TiktokProduct::updateOrCreate(
                    [
                        'tiktok_account_id' => $account->id,
                        'item_id'           => $prod['item_id'],
                        'model_id'          => $var['model_id'],
                    ],
                    [
                        'item_name'           => $prod['item_name'],
                        'model_name'          => $var['name'],
                        'sku'                 => $var['sku'],
                        'stock'               => (int) $var['stock'],
                        'reserved_stock'      => 0,
                        'locked_campaign_qty' => (int) ($var['locked_campaign_qty'] ?? 0),
                        'was_campaign_locked' => ! empty($var['was_campaign_locked']),
                        'price'               => $prod['price'],
                        'sales'               => (int) ($var['sales'] ?? 0),
                        'item_status'         => 'ACTIVATE',
                        'has_model'           => true,
                        'last_synced_at'      => $now,
                        'raw_data'            => ['source' => 'tiktok_initial_catalog'],
                    ]
                );
                $insertedCount++;
            }
        }

        return $insertedCount;
    }

    /**
     * Sinkronkan produk dari TikTok Shop API (atau refresh katalog lokal jika belum terhubung API).
     */
    public function syncProductsFromTiktok(TiktokAccount $account, ?callable $progressCallback = null): array
    {
        $this->ensureProductSchema();

        $token = trim((string) ($account->access_token ?? ''));
        $now = now();

        // 1. Jika terhubung via token TikTok Shop Open API aktif, tarik real seluruh halaman & varian dari API
        if ($token !== '' && $account->isConnected()) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(180);
            }

            if ($progressCallback) {
                $progressCallback('Memvalidasi token dan mengambil katalog produk TikTok Shop Open Platform API...');
            }

            $this->ensureValidAccessToken($account);
            $account->refresh();
            $token = trim((string) ($account->access_token ?? ''));

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
                $account->refresh();
            }

            $shopCipher = trim((string) ($account->shop_cipher ?? ''));
            if ($shopCipher === '') {
                throw new RuntimeException('Shop Cipher TikTok tidak ditemukan. Silakan hubungkan ulang akun TikTok di menu Integrasi TikTok.');
            }

            $path = '/product/202309/products/search';
            $pageToken = null;
            $pageCount = 0;
            $maxPages = 50; // Hingga 5.000 produk (100 per halaman)
            $syncedCount = 0;
            $totalProducts = 0;
            $totalStockSum = 0;
            $prunedVariantsCount = 0;
            $prunedItemsCount = 0;
            $syncedProductIds = [];
            $completedFullScan = false;

            do {
                $pageCount++;
                $timestamp = time();
                $queryParams = [
                    'app_key'     => (string) $account->app_key,
                    'timestamp'   => (string) $timestamp,
                    'shop_cipher' => $shopCipher,
                    'page_size'   => '100',
                ];
                if (! empty($pageToken)) {
                    $queryParams['page_token'] = $pageToken;
                }

                // Body JSON kosong '{}' menyertakan seluruh status produk (default ALL) dan harus ditandatangani di signature
                $bodyJson = '{}';
                $sign = $this->generateSignature($path, $queryParams, (string) $account->app_secret, $bodyJson);
                $queryParams['sign'] = $sign;

                $url = $this->openHost . $path . '?' . http_build_query($queryParams);

                $res = Http::timeout(25)
                    ->withHeaders([
                        'x-tts-access-token' => $token,
                        'Content-Type'       => 'application/json',
                    ])
                    ->withBody($bodyJson, 'application/json')
                    ->send('POST', $url);

                if (! $res->successful()) {
                    $errJson = $res->json();
                    $detail = is_array($errJson) ? ($errJson['message'] ?? $res->body()) : $res->body();
                    Log::error("TikTok Shop live product sync HTTP {$res->status()}: {$detail}");
                    throw new RuntimeException("Gagal menarik produk TikTok (HTTP {$res->status()}): {$detail}");
                }

                $json = $res->json();
                if (($json['code'] ?? -1) !== 0) {
                    $code = $json['code'] ?? -1;
                    $msg = $json['message'] ?? 'TikTok API error';
                    Log::error("TikTok Shop live product sync API error ({$code}): {$msg}");
                    throw new RuntimeException("TikTok Product API error ({$code}): {$msg}");
                }

                $products = $json['data']['products'] ?? [];
                $pageToken = $json['data']['next_page_token'] ?? null;

                foreach ($products as $p) {
                    $pId = (string) ($p['id'] ?? $p['product_id'] ?? '');
                    if ($pId === '') {
                        continue;
                    }
                    $totalProducts++;
                    $syncedProductIds[] = $pId;
                    $pName = (string) ($p['title'] ?? $p['product_name'] ?? 'Produk TikTok');
                    $pStatus = (string) ($p['status'] ?? $p['product_status'] ?? 'ACTIVATE');
                    $skus = is_array($p['skus'] ?? null) ? $p['skus'] : [];

                    // Tarik detail lengkap bila search belum memuat skus, sales_attributes (multi-varian), atau data inventory/warehouse_id
                    $needsDetail = empty($skus);
                    if (! $needsDetail) {
                        $hasAnyAttr = count($skus) <= 1;
                        $hasMissingInventory = false;
                        foreach ($skus as $checkSku) {
                            if (count($skus) > 1 && ! empty($checkSku['sales_attributes'])) {
                                $hasAnyAttr = true;
                            }
                            if (empty($checkSku['inventory']) && empty($checkSku['stock_infos']) && ! isset($checkSku['available_stock'])) {
                                $hasMissingInventory = true;
                            }
                        }
                        if (! $hasAnyAttr || $hasMissingInventory) {
                            $needsDetail = true;
                        }
                    }

                    $detailFailed = false;
                    if ($needsDetail) {
                        $detail = $this->fetchProductDetailRaw($account, $pId, $shopCipher);
                        if ($detail === null) {
                            usleep(300000);
                            $detail = $this->fetchProductDetailRaw($account, $pId, $shopCipher);
                        }
                        if (is_array($detail)) {
                            $pName = (string) ($detail['title'] ?? $detail['product_name'] ?? $pName);
                            $pStatus = (string) ($detail['status'] ?? $detail['product_status'] ?? $pStatus);
                            if (! empty($detail['skus']) && is_array($detail['skus'])) {
                                $skus = $detail['skus'];
                            }
                        } elseif (empty($skus)) {
                            $detailFailed = true;
                        }
                    }

                    if ($detailFailed) {
                        continue;
                    }

                    if (empty($skus)) {
                        $skus = [[
                            'id'         => '0',
                            'seller_sku' => (string) ($p['seller_sku'] ?? ''),
                            'inventory'  => [],
                            'price'      => [],
                        ]];
                    }

                    $syncedSkuIds = [];
                    foreach ($skus as $sku) {
                        $sId = (string) ($sku['id'] ?? $sku['sku_id'] ?? '0');
                        $syncedSkuIds[] = $sId;
                        $sSku = trim((string) ($sku['seller_sku'] ?? ''));

                        $sStock = 0;
                        if (! empty($sku['inventory']) && is_array($sku['inventory'])) {
                            foreach ($sku['inventory'] as $inv) {
                                $sStock += (int) ($inv['quantity'] ?? 0);
                            }
                        } elseif (! empty($sku['stock_infos']) && is_array($sku['stock_infos'])) {
                            foreach ($sku['stock_infos'] as $stInfo) {
                                $sStock += (int) ($stInfo['available_stock'] ?? 0);
                            }
                        } elseif (isset($sku['available_stock'])) {
                            $sStock = (int) $sku['available_stock'];
                        }

                        $sPrice = (float) (
                            $sku['price']['sale_price']
                            ?? $sku['price']['tax_exclusive_price']
                            ?? $sku['price']['original_price']
                            ?? 0
                        );

                        $attrNames = [];
                        if (! empty($sku['sales_attributes']) && is_array($sku['sales_attributes'])) {
                            foreach ($sku['sales_attributes'] as $attr) {
                                $val = trim((string) ($attr['value_name'] ?? $attr['custom_value'] ?? ''));
                                if ($val !== '') {
                                    $attrNames[] = $val;
                                }
                            }
                        }
                        $modelName = ! empty($attrNames)
                            ? implode(', ', $attrNames)
                            : (trim((string) ($sku['sku_name'] ?? '')) ?: null);

                        $existing = \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)
                            ->where('item_id', $pId)
                            ->where('model_id', $sId)
                            ->first();

                        $attrs = [
                            'item_name'      => $pName,
                            'model_name'     => $modelName,
                            'stock'          => $sStock,
                            'reserved_stock' => 0,
                            'price'          => $sPrice,
                            'item_status'    => $pStatus,
                            'has_model'      => count($skus) > 1,
                            'last_synced_at' => $now,
                            'raw_data'       => $sku,
                        ];

                        if ($sSku !== '') {
                            $attrs['sku'] = $sSku;
                        } elseif (! $existing) {
                            $attrs['sku'] = null;
                        }

                        \App\Models\TiktokProduct::updateOrCreate(
                            [
                                'tiktok_account_id' => $account->id,
                                'item_id'           => $pId,
                                'model_id'          => $sId,
                            ],
                            $attrs
                        );
                        $syncedCount++;
                        $totalStockSum += $sStock;
                    }

                    // Hapus varian usang di lokal jika sudah dihapus di TikTok Seller Center
                    if (! empty($syncedSkuIds)) {
                        $prunedVariantsCount += (int) \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)
                            ->where('item_id', $pId)
                            ->whereNotIn('model_id', $syncedSkuIds)
                            ->delete();
                    }
                }
            } while (! empty($pageToken) && $pageCount < $maxPages);

            $completedFullScan = empty($pageToken);

            // Bersihkan produk contoh bawaan (seedInitialProducts) setelah katalog asli TikTok berhasil tersinkron
            if ($syncedCount > 0) {
                \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)
                    ->whereIn('item_id', [
                        '172948291028301',
                        '172948291028302',
                        '172948291028303',
                        '172948291028304',
                        '172948291028305',
                    ])
                    ->delete();
            }

            // Hapus produk lokal yang sudah dihapus dari TikTok Seller Center (hanya jika full scan selesai bersih)
            if ($completedFullScan) {
                if (! empty($syncedProductIds)) {
                    $prunedItemsCount = (int) \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)
                        ->whereNotIn('item_id', $syncedProductIds)
                        ->delete();
                } else {
                    $prunedItemsCount = (int) \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->delete();
                }
            }

            $this->refreshSalesFromCutOffOrders($account->id);
            \App\Http\Controllers\TiktokProductController::clearAuditCache($account->id);

            $account->update([
                'last_synced_at'   => $now,
                'last_sync_status' => 'success',
                'last_sync_error'  => null,
            ]);

            $pruneNotes = [];
            if ($prunedItemsCount > 0) {
                $pruneNotes[] = "{$prunedItemsCount} varian dari produk yang dihapus ikut dibersihkan";
            }
            if ($prunedVariantsCount > 0) {
                $pruneNotes[] = "{$prunedVariantsCount} varian lama dibersihkan";
            }
            $extraNote = ! empty($pruneNotes) ? ' (' . implode(', ', $pruneNotes) . ')' : '';

            return [
                'status'          => 'success',
                'total_items'     => $totalProducts,
                'total_variants'  => $syncedCount,
                'total_stock'     => $totalStockSum,
                'pruned_items'    => $prunedItemsCount,
                'pruned_variants' => $prunedVariantsCount,
                'message'         => "Sinkronisasi live TikTok Shop API berhasil! {$syncedCount} SKU dari {$totalProducts} produk tersinkron{$extraNote}.",
            ];
        }

        // 2. Fallback / Mode Offline: perbarui atau seed katalog produk TikTok lokal Record Shoes
        if (\App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->count() === 0) {
            $syncedCount = $this->seedInitialProducts($account);
        } else {
            \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->update(['last_synced_at' => $now]);
            $syncedCount = \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->count();
        }

        $this->refreshSalesFromCutOffOrders($account->id);
        \App\Http\Controllers\TiktokProductController::clearAuditCache($account->id);

        $totalItems = \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->distinct('item_id')->count('item_id');
        $totalStockSum = (int) \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)->sum('stock');

        $account->update([
            'last_synced_at'   => $now,
            'last_sync_status' => 'success',
            'last_sync_error'  => null,
        ]);

        return [
            'status'         => 'success',
            'total_items'    => $totalItems,
            'total_variants' => $syncedCount,
            'total_stock'    => $totalStockSum,
            'message'        => "Sinkronisasi produk TikTok berhasil! {$syncedCount} SKU tersinkron dari {$totalItems} produk dengan total {$totalStockSum} pcs stok tersedia.",
        ];
    }

    /**
     * Sinkronkan kolom `sales` di `tiktok_products` langsung dari data penjualan real `cut_off_orders` channel `TT`.
     * Dibuat DB-agnostic (tanpa JOIN UPDATE) agar bekerja mulus di MySQL maupun SQLite.
     */
    public function refreshSalesFromCutOffOrders(?int $tiktokAccountId = null): int
    {
        $periodData = \App\Models\CutOffOrder::computeChannelPeriodSales('TT');
        $bySkuLower = $periodData['by_sku_lower'] ?? [];

        $query = \App\Models\TiktokProduct::query()
            ->when($tiktokAccountId !== null, fn ($q) => $q->where('tiktok_account_id', $tiktokAccountId))
            ->select(['id', 'sku', 'sales']);

        $updatedCount = 0;

        $query->chunkById(500, function ($products) use ($bySkuLower, &$updatedCount) {
            foreach ($products as $product) {
                $skuLower = strtolower(trim((string) $product->sku));
                $targetSales = $skuLower !== '' ? (int) ($bySkuLower[$skuLower] ?? 0) : 0;

                if ((int) $product->sales !== $targetSales) {
                    \App\Models\TiktokProduct::where('id', $product->id)->update(['sales' => $targetSales]);
                    $updatedCount++;
                }
            }
        });

        return $updatedCount;
    }

    /**
     * Kirim perubahan seller_sku ke TikTok Shop (Partial Edit Product v202309).
     *
     * Partial edit memperlakukan array `skus` sebagai kondisi final produk, jadi SEMUA SKU produk
     * dikirim ulang (diambil segar dari Get Product Detail) dengan harga & stok apa adanya;
     * hanya seller_sku varian target yang diganti. Bila data detail tidak lengkap, produk dilewati
     * agar tidak ada varian/harga yang terhapus.
     *
     * @param  array<int, array{item_id: string|int, model_id: string|int|null, sku: string}>  $items
     * @return array{status: string, synced: int, failures: array<int, string>}
     */
    public function updateSellerSkuBatch(TiktokAccount $account, array $items): array
    {
        $token = trim((string) ($account->access_token ?? ''));
        if ($token === '' || ! $account->isConnected()) {
            return ['status' => 'skipped', 'synced' => 0, 'failures' => ['Akun TikTok belum terhubung API, SKU hanya diubah di web.']];
        }

        $this->ensureValidAccessToken($account);
        $account->refresh();
        if (empty($account->shop_cipher)) {
            $this->fetchAuthorizedShops($account);
            $account->refresh();
        }
        $token = trim((string) ($account->access_token ?? ''));
        $shopCipher = trim((string) ($account->shop_cipher ?? ''));
        if ($shopCipher === '') {
            return ['status' => 'error', 'synced' => 0, 'failures' => ['Shop Cipher TikTok kosong. Hubungkan ulang akun di Integrasi TikTok.']];
        }

        $byItem = [];
        foreach ($items as $entry) {
            $itemId = trim((string) ($entry['item_id'] ?? ''));
            $skuId = trim((string) ($entry['model_id'] ?? ''));
            $sku = trim((string) ($entry['sku'] ?? ''));
            if ($itemId !== '' && $sku !== '') {
                $byItem[$itemId][($skuId === '' || $skuId === '0') ? $itemId : $skuId] = $sku;
            }
        }

        $synced = 0;
        $failures = [];
        foreach ($byItem as $itemId => $newSkuById) {
            $detail = $this->fetchProductDetailRaw($account, (string) $itemId, $shopCipher);
            $detailSkus = is_array($detail['skus'] ?? null) ? $detail['skus'] : [];
            if (empty($detailSkus)) {
                $failures[] = "Produk {$itemId}: detail produk TikTok tidak bisa diambil.";
                continue;
            }
            if (count($detailSkus) === 1 && ! isset($newSkuById[(string) ($detailSkus[0]['id'] ?? '')]) && isset($newSkuById[$itemId])) {
                $newSkuById[(string) ($detailSkus[0]['id'] ?? '')] = $newSkuById[$itemId];
            }

            $payloadSkus = [];
            $changed = 0;
            $incomplete = false;
            foreach ($detailSkus as $dSku) {
                $dId = trim((string) ($dSku['id'] ?? ''));
                $amount = $dSku['price']['tax_exclusive_price'] ?? $dSku['price']['sale_price'] ?? $dSku['price']['amount'] ?? null;
                $currency = $dSku['price']['currency'] ?? null;
                if ($dId === '' || $amount === null || $amount === '' || empty($currency)) {
                    $incomplete = true;
                    break;
                }

                $sellerSku = (string) ($dSku['seller_sku'] ?? '');
                if (isset($newSkuById[$dId]) && $newSkuById[$dId] !== $sellerSku) {
                    $sellerSku = $newSkuById[$dId];
                    $changed++;
                }

                $skuPayload = [
                    'id'         => $dId,
                    'seller_sku' => $sellerSku,
                    'price'      => ['amount' => (string) $amount, 'currency' => (string) $currency],
                ];

                $inventory = [];
                foreach ((array) ($dSku['inventory'] ?? []) as $inv) {
                    if (! empty($inv['warehouse_id'])) {
                        $inventory[] = ['warehouse_id' => (string) $inv['warehouse_id'], 'quantity' => (int) ($inv['quantity'] ?? 0)];
                    }
                }
                if (! empty($inventory)) {
                    $skuPayload['inventory'] = $inventory;
                }

                $salesAttrs = [];
                foreach ((array) ($dSku['sales_attributes'] ?? []) as $attr) {
                    $a = array_filter([
                        'id'         => isset($attr['id']) ? (string) $attr['id'] : null,
                        'name'       => $attr['name'] ?? null,
                        'value_id'   => isset($attr['value_id']) ? (string) $attr['value_id'] : null,
                        'value_name' => $attr['value_name'] ?? null,
                    ], fn ($v) => $v !== null && $v !== '');
                    if (! empty($attr['sku_img']['uri'])) {
                        $a['sku_img'] = ['uri' => (string) $attr['sku_img']['uri']];
                    }
                    $salesAttrs[] = $a;
                }
                if (! empty($salesAttrs)) {
                    $skuPayload['sales_attributes'] = $salesAttrs;
                }

                $payloadSkus[] = $skuPayload;
            }

            if ($incomplete) {
                $failures[] = "Produk {$itemId}: data harga/ID SKU dari TikTok tidak lengkap, dibatalkan agar listing aman.";
                continue;
            }
            if ($changed === 0) {
                $synced++;
                continue;
            }

            try {
                $path = sprintf('/product/202309/products/%s/partial_edit', $itemId);
                $queryParams = [
                    'app_key'     => (string) $account->app_key,
                    'timestamp'   => (string) time(),
                    'shop_cipher' => $shopCipher,
                ];
                $bodyJson = (string) json_encode(['skus' => $payloadSkus], JSON_UNESCAPED_UNICODE);
                $queryParams['sign'] = $this->generateSignature($path, $queryParams, (string) $account->app_secret, $bodyJson);
                $url = $this->openHost . $path . '?' . http_build_query($queryParams);

                $res = Http::timeout(25)
                    ->withHeaders(['x-tts-access-token' => $token, 'Content-Type' => 'application/json'])
                    ->withBody($bodyJson, 'application/json')
                    ->send('POST', $url);

                $json = $res->json();
                if (! $res->successful() || ($json['code'] ?? -1) !== 0) {
                    $errMsg = is_array($json) ? ($json['message'] ?? "HTTP {$res->status()}") : "HTTP {$res->status()}";
                    throw new RuntimeException($errMsg);
                }
                $synced++;
            } catch (\Throwable $e) {
                Log::warning("[TikTokUpdateSellerSku] Produk {$itemId} gagal: " . $e->getMessage());
                $failures[] = "Produk {$itemId}: " . $e->getMessage();
            }
        }

        return [
            'status'   => empty($failures) ? 'success' : ($synced > 0 ? 'partial' : 'error'),
            'synced'   => $synced,
            'failures' => $failures,
        ];
    }

    /**
     * Ambil detail lengkap 1 produk dari TikTok Shop Open API (fallback bila products/search belum memuat skus/sales_attributes).
     */
    private function fetchProductDetailRaw(TiktokAccount $account, string $productId, string $shopCipher): ?array
    {
        try {
            $path = "/product/202309/products/{$productId}";
            $timestamp = time();
            $queryParams = [
                'app_key'     => (string) $account->app_key,
                'timestamp'   => (string) $timestamp,
                'shop_cipher' => $shopCipher,
            ];
            $queryParams['sign'] = $this->generateSignature($path, $queryParams, (string) $account->app_secret, '');
            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $res = Http::timeout(15)->withHeaders([
                'x-tts-access-token' => (string) $account->access_token,
                'Content-Type'       => 'application/json',
            ])->get($url);

            if (! $res->successful()) {
                return null;
            }
            $json = $res->json();
            if (($json['code'] ?? -1) !== 0 || ! is_array($json['data'] ?? null)) {
                return null;
            }

            return $json['data'];
        } catch (\Throwable $e) {
            Log::warning("TikTok fetchProductDetailRaw error ({$productId}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Update stok produk TikTok secara massal maupun satuan melalui TikTok Shop Open API v202309.
     * Menggunakan shop_cipher, warehouse_id, serta signature payload JSON yang valid.
     *
     * @param  array<int, array{product_id: int|string, stock: int}>  $updates
     * @return array{success: bool, status: string, updated_count: int, failures: array<int, array<string, mixed>>, succeeded_ids: array<int, int>, message: string}
     */
    public function updateTiktokProductsStock(TiktokAccount $account, array $updates): array
    {
        $this->ensureProductSchema();

        $productIds = array_column($updates, 'product_id');
        $stocksByProdId = [];
        foreach ($updates as $u) {
            $stocksByProdId[(int) $u['product_id']] = max(0, (int) $u['stock']);
        }

        $products = \App\Models\TiktokProduct::where('tiktok_account_id', $account->id)
            ->whereIn('id', $productIds)
            ->get();

        if ($products->isEmpty()) {
            return [
                'success'       => false,
                'status'        => 'error',
                'updated_count' => 0,
                'failures'      => [],
                'succeeded_ids' => [],
                'message'       => 'Tidak ada produk TikTok yang ditemukan untuk diubah stoknya.',
            ];
        }

        $token = trim((string) ($account->access_token ?? ''));
        $isConnectedApi = $token !== '' && $account->isConnected();

        if ($isConnectedApi) {
            $this->ensureValidAccessToken($account);
            $account->refresh();
            $token = trim((string) ($account->access_token ?? ''));

            if (empty($account->shop_cipher)) {
                $this->fetchAuthorizedShops($account);
                $account->refresh();
            }
        }

        $shopCipher = trim((string) ($account->shop_cipher ?? ''));
        $defaultWarehouseId = null;
        $now = now();
        $successCount = 0;
        $failures = [];
        $succeededIds = [];

        $grouped = $products->groupBy('item_id');

        foreach ($grouped as $itemId => $items) {
            if (! $isConnectedApi) {
                foreach ($items as $product) {
                    $targetStock = $stocksByProdId[$product->id] ?? 0;
                    $product->update([
                        'stock'          => $targetStock,
                        'last_synced_at' => $now,
                    ]);
                    $succeededIds[] = (int) $product->id;
                    $successCount++;
                }
                continue;
            }

            if ($shopCipher === '') {
                foreach ($items as $product) {
                    $failures[] = [
                        'item_id'  => $itemId,
                        'model_id' => $product->model_id,
                        'sku'      => $product->sku,
                        'reason'   => 'Shop Cipher TikTok kosong. Hubungkan ulang akun di Integrasi TikTok.',
                    ];
                }
                continue;
            }

            // Kumpulkan warehouse_id per SKU; tarik detail produk jika raw_data belum menyimpan warehouse_id
            $whBySkuId = [];
            $needsDetail = false;
            foreach ($items as $product) {
                $skuId = ($product->model_id !== null && $product->model_id !== '0' && $product->model_id !== '')
                    ? (string) $product->model_id
                    : (string) $product->item_id;

                $raw = is_array($product->raw_data) ? $product->raw_data : [];
                $whId = trim((string) (
                    $raw['inventory'][0]['warehouse_id']
                    ?? $raw['stock_infos'][0]['warehouse_id']
                    ?? ''
                ));
                if ($whId !== '') {
                    $whBySkuId[$skuId] = $whId;
                } else {
                    $needsDetail = true;
                }
            }

            if ($needsDetail) {
                $detail = $this->fetchProductDetailRaw($account, (string) $itemId, $shopCipher);
                if (is_array($detail) && ! empty($detail['skus']) && is_array($detail['skus'])) {
                    foreach ($detail['skus'] as $dSku) {
                        $dSkuId = (string) ($dSku['id'] ?? $dSku['sku_id'] ?? '');
                        $dWhId = trim((string) (
                            $dSku['inventory'][0]['warehouse_id']
                            ?? $dSku['stock_infos'][0]['warehouse_id']
                            ?? ''
                        ));
                        if ($dSkuId !== '' && $dWhId !== '') {
                            $whBySkuId[$dSkuId] = $dWhId;
                        }
                    }
                }
            }

            $skusPayload = [];
            $missingWhProducts = [];
            foreach ($items as $product) {
                $skuId = ($product->model_id !== null && $product->model_id !== '0' && $product->model_id !== '')
                    ? (string) $product->model_id
                    : (string) $product->item_id;
                $whId = $whBySkuId[$skuId] ?? null;

                if (! $whId) {
                    if ($defaultWarehouseId === null) {
                        $defaultWarehouseId = $this->fetchFirstWarehouseId($account, $shopCipher) ?? '';
                    }
                    $whId = $defaultWarehouseId !== '' ? $defaultWarehouseId : null;
                }

                if (! $whId) {
                    $missingWhProducts[(int) $product->id] = true;
                    $failures[] = [
                        'item_id'  => $itemId,
                        'model_id' => $product->model_id,
                        'sku'      => $product->sku,
                        'reason'   => 'Warehouse ID TikTok tidak ditemukan untuk produk ini.',
                    ];
                    continue;
                }

                $targetStock = $stocksByProdId[$product->id] ?? 0;
                $skusPayload[] = [
                    'id'        => $skuId,
                    'inventory' => [
                        [
                            'warehouse_id' => $whId,
                            'quantity'     => $targetStock,
                        ],
                    ],
                ];
            }

            if (empty($skusPayload)) {
                continue;
            }

            try {
                $path = sprintf('/product/202309/products/%s/inventory/update', $itemId);
                $timestamp = time();
                $queryParams = [
                    'app_key'     => (string) $account->app_key,
                    'timestamp'   => (string) $timestamp,
                    'shop_cipher' => $shopCipher,
                ];
                $bodyJson = json_encode(['skus' => $skusPayload], JSON_UNESCAPED_UNICODE);
                $queryParams['sign'] = $this->generateSignature($path, $queryParams, (string) $account->app_secret, (string) $bodyJson);
                $url = $this->openHost . $path . '?' . http_build_query($queryParams);

                $res = Http::timeout(20)
                    ->withHeaders([
                        'x-tts-access-token' => $token,
                        'Content-Type'       => 'application/json',
                    ])
                    ->withBody((string) $bodyJson, 'application/json')
                    ->send('POST', $url);

                $json = $res->json();
                if (! $res->successful() || ($json['code'] ?? -1) !== 0) {
                    $errMsg = is_array($json) ? ($json['message'] ?? "HTTP {$res->status()}") : "HTTP {$res->status()}";
                    throw new RuntimeException($errMsg);
                }

                $failedSkuMessages = [];
                foreach (($json['data']['failed_skus'] ?? $json['data']['errors'] ?? []) as $failEntry) {
                    if (! is_array($failEntry)) {
                        continue;
                    }
                    $fId = (string) ($failEntry['id'] ?? $failEntry['sku_id'] ?? '');
                    if ($fId !== '') {
                        $failedSkuMessages[$fId] = (string) ($failEntry['message'] ?? $failEntry['reason'] ?? 'Gagal update stok SKU TikTok');
                    }
                }

                foreach ($items as $product) {
                    if (isset($missingWhProducts[(int) $product->id])) {
                        continue;
                    }
                    $skuId = ($product->model_id !== null && $product->model_id !== '0' && $product->model_id !== '')
                        ? (string) $product->model_id
                        : (string) $product->item_id;

                    if (isset($failedSkuMessages[$skuId])) {
                        $failures[] = [
                            'item_id'  => $itemId,
                            'model_id' => $product->model_id,
                            'sku'      => $product->sku,
                            'reason'   => $failedSkuMessages[$skuId],
                        ];
                        continue;
                    }

                    $targetStock = $stocksByProdId[$product->id] ?? 0;
                    $raw = is_array($product->raw_data) ? $product->raw_data : [];
                    if (empty($raw['inventory']) && isset($whBySkuId[$skuId])) {
                        $raw['inventory'] = [['warehouse_id' => $whBySkuId[$skuId], 'quantity' => $targetStock]];
                    } elseif (! empty($raw['inventory'][0])) {
                        $raw['inventory'][0]['quantity'] = $targetStock;
                    }

                    $updateData = [
                        'stock'          => $targetStock,
                        'last_synced_at' => $now,
                        'raw_data'       => $raw,
                    ];
                    if ($targetStock > 0) {
                        $updateData['was_campaign_locked'] = false;
                    }
                    $product->update($updateData);
                    $succeededIds[] = (int) $product->id;
                    $successCount++;
                }
            } catch (\Throwable $e) {
                Log::warning("[TikTokUpdateStock] Gagal update stok product {$itemId}: " . $e->getMessage());
                foreach ($items as $product) {
                    if (isset($missingWhProducts[(int) $product->id])) {
                        continue;
                    }
                    $failures[] = [
                        'item_id'  => $itemId,
                        'model_id' => $product->model_id,
                        'sku'      => $product->sku,
                        'reason'   => $e->getMessage(),
                    ];
                }
            }
        }

        if ($successCount > 0) {
            \App\Http\Controllers\TiktokProductController::clearAuditCache($account->id);
        }

        return [
            'success'       => $successCount > 0,
            'status'        => $successCount > 0 ? 'success' : 'error',
            'updated_count' => $successCount,
            'failures'      => $failures,
            'succeeded_ids' => $succeededIds,
            'message'       => $successCount > 0
                ? "Berhasil memperbarui stok {$successCount} variasi di TikTok Shop!" . (! empty($failures) ? ' (' . count($failures) . ' variasi gagal)' : '')
                : 'Gagal memperbarui stok di TikTok Shop: ' . ($failures[0]['reason'] ?? 'Periksa koneksi API TikTok.'),
        ];
    }

    /**
     * Ambil warehouse_id utama milik toko dari TikTok Shop API sebagai fallback bila raw_data belum memuat warehouse_id.
     */
    private function fetchFirstWarehouseId(TiktokAccount $account, string $shopCipher): ?string
    {
        try {
            $path = '/logistics/202309/warehouses';
            $queryParams = [
                'app_key'     => (string) $account->app_key,
                'timestamp'   => (string) time(),
                'shop_cipher' => $shopCipher,
            ];
            $queryParams['sign'] = $this->generateSignature($path, $queryParams, (string) $account->app_secret, '');
            $url = $this->openHost . $path . '?' . http_build_query($queryParams);

            $res = Http::timeout(15)->withHeaders([
                'x-tts-access-token' => (string) $account->access_token,
                'Content-Type'       => 'application/json',
            ])->get($url);

            if (! $res->successful()) {
                return null;
            }
            $json = $res->json();
            $warehouses = $json['data']['warehouses'] ?? [];
            foreach ($warehouses as $wh) {
                $id = trim((string) ($wh['id'] ?? ''));
                if ($id !== '' && (! empty($wh['is_default']) || count($warehouses) === 1)) {
                    return $id;
                }
            }
            return isset($warehouses[0]['id']) ? trim((string) $warehouses[0]['id']) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Update stok 1 produk TikTok (kompatibel untuk pemanggil tunggal maupun zero-out/restore).
     */
    public function updateProductStock(TiktokAccount $account, \App\Models\TiktokProduct $product, int $newStock): array
    {
        $res = $this->updateTiktokProductsStock($account, [[
            'product_id' => $product->id,
            'stock'      => $newStock,
        ]]);

        return array_merge($res, [
            'api_updated' => $res['success'] && ! empty($account->access_token) && $account->isConnected(),
            'item_id'     => $product->item_id,
            'model_id'    => $product->model_id,
            'sku'         => $product->sku,
            'new_stock'   => $newStock,
        ]);
    }

    /**
     * Sesuaikan kembali seluruh pesanan TikTok di CutOffOrder
     * menggunakan rumus resmi khusus TikTok: Order Amount x 75%.
     */
    public function recalculateCutOffNetIncome(): array
    {
        $updatedCount = 0;
        $tiktokOrders = CutOffOrder::where('channel', 'TT')->get();

        foreach ($tiktokOrders as $order) {
            $isCancelled = (bool) preg_match('/batal|cancel/i', (string) $order->order_status);
            $breakdown = is_array($order->financial_breakdown) ? $order->financial_breakdown : [];
            $subtotalOrder = (float) ($breakdown['subtotal_order'] ?? 0);

            if ($subtotalOrder <= 0) {
                $localTiktok = TiktokOrder::where('order_sn', $order->order_number)->first();
                $subtotalOrder = $localTiktok ? (float) $localTiktok->total_amount : 0;
            }

            if ($subtotalOrder <= 0 && (float) $order->est_net_income > 0) {
                $subtotalOrder = round((float) $order->est_net_income / 0.79);
            }

            if ($subtotalOrder > 0) {
                $calcItems = [];
                if (! empty($breakdown['items']) && is_array($breakdown['items'])) {
                    $calcItems = $breakdown['items'];
                } else {
                    $calcItems = [[
                        'name'      => $order->product_name ?? 'Produk TikTok Shop',
                        'variation' => $order->variation_name,
                        'sku'       => $order->sku_utama,
                        'qty'       => (int) ($order->qty ?? 1),
                        'subtotal'  => $subtotalOrder,
                    ]];
                }

                $newBreakdown = CutOffOrder::buildFinancialBreakdown(
                    $calcItems,
                    0.0,
                    0.75, // Khusus TikTok: 75%
                    $subtotalOrder,
                    $isCancelled
                );

                $preserveManual = $order->hasManualEstNetOverride() && ! $isCancelled;
                $newNet = $preserveManual ? (float) $order->est_net_income : $newBreakdown['est_net_income'];
                $finalBreakdown = $preserveManual
                    ? CutOffOrder::mergeFormulaIntoManualBreakdown($breakdown, $newBreakdown, $newNet)
                    : $newBreakdown;

                $order->update([
                    'est_net_income'         => $newNet,
                    'marketplace_net_payout' => $newNet,
                    'financial_breakdown'    => $finalBreakdown,
                ]);

                $updatedCount++;
            }
        }

        return [
            'status'  => 'success',
            'message' => "Berhasil menyesuaikan {$updatedCount} pesanan TikTok sesuai rumus Order Amount × 75%!",
            'updated' => $updatedCount,
        ];
    }
}

