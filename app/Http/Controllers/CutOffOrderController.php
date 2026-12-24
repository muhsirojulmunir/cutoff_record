<?php

namespace App\Http\Controllers;

use App\Models\CutOffOrder;
use App\Models\ShopeeAccount;
use App\Models\ShopeeProduct;
use App\Services\ShopeeSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class CutOffOrderController extends Controller
{
    /**
     * Tampilkan data tabel Cut Off Orders dengan filter dan metrik.
     */
    public function index(Request $request): Response
    {
        $this->ensureProcessedAtColumnReady();
        $this->ensureManagementReviewReady();
        $this->ensureGiftColumnsReady();

        $canSeeReview = $this->canViewManagementReview($request->user());

        $filters = $request->only([
            'search',
            'channel',
            'info_gudang',
            'order_status',
            'dpp_status',
            'shipping_courier',
            'shipping_tier',
            'date_from',
            'date_to',
            'per_page',
            'management_review',
        ]);

        if (! $canSeeReview) {
            unset($filters['management_review']);
        }

        $perPage = (int) ($filters['per_page'] ?? 50);
        if (!in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 50;
        }

        $orders = CutOffOrder::query()
            ->onlyProcessed()
            ->filter($filters)
            ->orderByRaw('COALESCE(processed_at, order_date) desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage)
            ->withQueryString();

        // Lengkapi nomor resi kurir & status cetak label (untuk tampilan Resi & Batas Kirim)
        $pageItems = $orders->getCollection();
        $pageOrderNumbers = $pageItems->pluck('order_number')->filter()->unique()->values()->all();
        $trackingMetaMap = [];

        if (! empty($pageOrderNumbers)) {
            if (Schema::hasTable('shopee_orders')) {
                $shMeta = DB::table('shopee_orders')
                    ->whereIn('order_sn', $pageOrderNumbers)
                    ->get(['order_sn', 'tracking_number', 'label_print_count']);
                foreach ($shMeta as $row) {
                    $sn = trim((string) $row->order_sn);
                    if ($sn !== '') {
                        $trackingMetaMap[$sn] = [
                            'tracking_number'   => ! empty($row->tracking_number) ? trim((string) $row->tracking_number) : null,
                            'label_print_count' => (int) ($row->label_print_count ?? 0),
                        ];
                    }
                }
            }

            if (Schema::hasTable('tiktok_orders')) {
                $ttMeta = DB::table('tiktok_orders')
                    ->whereIn('order_sn', $pageOrderNumbers)
                    ->get(['order_sn', 'tracking_number', 'label_print_count']);
                foreach ($ttMeta as $row) {
                    $sn = trim((string) $row->order_sn);
                    if ($sn !== '' && ! isset($trackingMetaMap[$sn])) {
                        $trackingMetaMap[$sn] = [
                            'tracking_number'   => ! empty($row->tracking_number) ? trim((string) $row->tracking_number) : null,
                            'label_print_count' => (int) ($row->label_print_count ?? 0),
                        ];
                    }
                }
            }
        }

        $orders->getCollection()->transform(static function (CutOffOrder $order) use ($trackingMetaMap) {
            $meta = $trackingMetaMap[trim((string) $order->order_number)] ?? null;
            $order->setAttribute('tracking_number', $meta['tracking_number'] ?? null);
            $order->setAttribute('label_print_count', $meta['label_print_count'] ?? 0);

            return $order;
        });

        // Metrik Ringkasan Utama + Dropdown Filter (di-cache 30 detik & auto-invalidate saat ada perubahan data)
        $todayWib = \Carbon\Carbon::now('Asia/Jakarta');
        $todayStart = $todayWib->toDateString();
        $cacheVer = CutOffOrder::getCacheVersion();

        $computeOverview = static function () use ($todayStart, $todayWib): array {
            $rawSummary = CutOffOrder::query()
                ->onlyProcessed()
                ->selectRaw(
                    "COUNT(*) as total_orders,
                    COALESCE(SUM(qty), 0) as total_items_qty,
                    COUNT(CASE WHEN order_status LIKE '%RJ%' OR order_status LIKE '%Retur%' THEN 1 END) as total_rj,
                    COUNT(CASE WHEN dpp_number IS NOT NULL AND dpp_number != '' THEN 1 END) as total_has_dpp,
                    COUNT(CASE WHEN info_gudang LIKE '%READY%' THEN 1 END) as total_ready,
                    COUNT(CASE WHEN info_gudang LIKE '%OOS%' OR info_gudang LIKE '%KOSONG%' THEN 1 END) as total_oos,
                    COUNT(CASE WHEN info_gudang LIKE '%SUBSTITUSI%' THEN 1 END) as total_substitusi,
                    COUNT(CASE WHEN jl_number IS NOT NULL AND jl_number != '' THEN 1 END) as total_has_resi,
                    COUNT(CASE WHEN (jl_number IS NULL OR jl_number = '')
                        AND (order_status IS NULL OR (
                            order_status NOT LIKE '%Batal%'
                            AND order_status NOT LIKE '%Cancel%'
                            AND order_status NOT LIKE '%RJ%'
                            AND order_status NOT LIKE '%Retur%'
                        )) THEN 1 END) as total_missing_jl,
                    COALESCE(SUM(est_net_income), 0) as total_est_income,
                    COALESCE(SUM(marketplace_net_payout), 0) as total_net_payout"
                )
                ->first();

            // Pesanan Harian: murni mengacu ke pesanan Cut Off (CutOffOrder) yang telah diproses
            // Menghitung berapa produk yang laku (SUM qty produk non-batal) dan berapa pesanan (COUNT DISTINCT order_number)
            $hasTodayOrders = CutOffOrder::query()
                ->onlyProcessed()
                ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), $todayStart)
                ->exists();

            if ($hasTodayOrders) {
                $targetDailyDate = $todayStart;
                $dailyDateLabel  = $todayWib->copy()->locale('id')->translatedFormat('d M Y');
            } else {
                $latestDate = CutOffOrder::query()
                    ->onlyProcessed()
                    ->whereNotNull(DB::raw('COALESCE(processed_at, order_date)'))
                    ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), '<=', $todayStart)
                    ->max(DB::raw('DATE(COALESCE(processed_at, order_date))'));

                $targetDailyDate = $latestDate ?: $todayStart;
                $dailyDateLabel  = \Carbon\Carbon::parse($targetDailyDate)->locale('id')->translatedFormat('d M Y');
            }

            $dailyStats = CutOffOrder::query()
                ->onlyProcessed()
                ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), $targetDailyDate)
                ->where(function ($q) {
                    $q->whereNull('order_status')
                      ->orWhere(function ($s) {
                          $s->where('order_status', 'not like', '%Batal%')
                            ->where('order_status', 'not like', '%Cancel%')
                            ->where('order_status', 'not like', '%RJ%')
                            ->where('order_status', 'not like', '%Retur%');
                      });
                })
                ->selectRaw(
                    "COALESCE(SUM(qty), 0) as total_products,
                     COUNT(DISTINCT COALESCE(NULLIF(order_number, ''), CAST(id AS CHAR))) as total_orders,
                     COUNT(DISTINCT CASE WHEN UPPER(COALESCE(channel, '')) LIKE 'SH%' THEN COALESCE(NULLIF(order_number, ''), CAST(id AS CHAR)) END) as daily_shopee_orders,
                     COUNT(DISTINCT CASE WHEN UPPER(COALESCE(channel, '')) LIKE 'TT%' OR UPPER(COALESCE(channel, '')) LIKE 'TIK%' THEN COALESCE(NULLIF(order_number, ''), CAST(id AS CHAR)) END) as daily_tiktok_orders,
                     COUNT(DISTINCT CASE WHEN (jl_number IS NULL OR jl_number = '') THEN COALESCE(NULLIF(order_number, ''), CAST(id AS CHAR)) END) as daily_missing_jl,
                     COALESCE(SUM(est_net_income), 0) as total_est_income"
                )
                ->first();

            $dailyProducts     = (int) ($dailyStats->total_products ?? 0);
            $dailyOrders       = (int) ($dailyStats->total_orders ?? 0);
            $dailyShopeeOrders = (int) ($dailyStats->daily_shopee_orders ?? 0);
            $dailyTiktokOrders = (int) ($dailyStats->daily_tiktok_orders ?? 0);
            $dailyMissingJl    = (int) ($dailyStats->daily_missing_jl ?? 0);
            $dailyEstIncome    = (float) ($dailyStats->total_est_income ?? 0);

            // Hitung jumlah resi unik & status cetak resi harian (jika 1 nomor resi dipakai >1 pesanan berbeda, tetap dihitung 1 resi)
            $dailyOrderNos = CutOffOrder::query()
                ->onlyProcessed()
                ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), $targetDailyDate)
                ->where(function ($q) {
                    $q->whereNull('order_status')
                      ->orWhere(function ($s) {
                          $s->where('order_status', 'not like', '%Batal%')
                            ->where('order_status', 'not like', '%Cancel%')
                            ->where('order_status', 'not like', '%RJ%')
                            ->where('order_status', 'not like', '%Retur%');
                      });
                })
                ->pluck('order_number')
                ->map(static fn ($sn) => trim((string) $sn))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $dailyOrderMeta = [];
            if (! empty($dailyOrderNos)) {
                if (Schema::hasTable('shopee_orders')) {
                    $rows = DB::table('shopee_orders')
                        ->whereIn('order_sn', $dailyOrderNos)
                        ->get(['order_sn', 'tracking_number', 'label_print_count']);
                    foreach ($rows as $row) {
                        $sn = trim((string) $row->order_sn);
                        if ($sn !== '') {
                            $dailyOrderMeta[$sn] = [
                                'tracking' => ! empty($row->tracking_number) ? strtoupper(trim((string) $row->tracking_number)) : null,
                                'printed'  => ((int) ($row->label_print_count ?? 0)) > 0,
                            ];
                        }
                    }
                }
                if (Schema::hasTable('tiktok_orders')) {
                    $rows = DB::table('tiktok_orders')
                        ->whereIn('order_sn', $dailyOrderNos)
                        ->get(['order_sn', 'tracking_number', 'label_print_count']);
                    foreach ($rows as $row) {
                        $snKey = trim((string) $row->order_sn);
                        if ($snKey !== '' && ! isset($dailyOrderMeta[$snKey])) {
                            $dailyOrderMeta[$snKey] = [
                                'tracking' => ! empty($row->tracking_number) ? strtoupper(trim((string) $row->tracking_number)) : null,
                                'printed'  => ((int) ($row->label_print_count ?? 0)) > 0,
                            ];
                        }
                    }
                }
            }

            $uniqueResiKeys = [];
            $dailyPrintedOrders = 0;
            $dailyUnprintedOrders = 0;
            foreach ($dailyOrderNos as $sn) {
                $meta = $dailyOrderMeta[$sn] ?? null;
                $resiKey = ($meta && ! empty($meta['tracking'])) ? $meta['tracking'] : strtoupper($sn);
                $uniqueResiKeys[$resiKey] = true;
                if ($meta && ! empty($meta['printed'])) {
                    $dailyPrintedOrders++;
                } else {
                    $dailyUnprintedOrders++;
                }
            }
            $dailyUniqueResis = count($uniqueResiKeys);

            // Antrian Pickup Ekspedisi: pesanan aktif (hari ini & kemarin) yang masih menunggu kurir (belum dikirim/di-scan)
            $pickupWindowStart = \Carbon\Carbon::parse($targetDailyDate)->subDay()->toDateString();
            $candidatePickupRows = CutOffOrder::query()
                ->onlyProcessed()
                ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), '>=', $pickupWindowStart)
                ->whereDate(DB::raw('COALESCE(processed_at, order_date)'), '<=', $targetDailyDate)
                ->whereNotNull('shipping_courier')
                ->where('shipping_courier', '!=', '')
                ->get(['id', 'order_number', 'shipping_courier', 'order_status']);

            $pendingPickupRows = [];
            $candidateOrderNos = [];
            foreach ($candidatePickupRows as $row) {
                $statusLower = mb_strtolower(trim((string) ($row->order_status ?? '')));
                $isDoneOrShipped = str_contains($statusLower, 'batal')
                    || str_contains($statusLower, 'cancel')
                    || str_contains($statusLower, 'rj')
                    || str_contains($statusLower, 'retur')
                    || str_contains($statusLower, 'selesai')
                    || str_contains($statusLower, 'tiba')
                    || str_contains($statusLower, 'delivered')
                    || str_contains($statusLower, 'completed')
                    || str_contains($statusLower, 'shipped')
                    || str_contains($statusLower, 'sedang dikirim')
                    || str_contains($statusLower, 'dalam pengiriman')
                    || $statusLower === 'dikirim'
                    || (str_contains($statusLower, 'dikirim') && ! str_contains($statusLower, 'perlu') && ! str_contains($statusLower, 'siap') && ! str_contains($statusLower, 'belum'));

                if ($isDoneOrShipped) {
                    continue;
                }

                $pendingPickupRows[] = $row;
                $sn = trim((string) ($row->order_number ?? ''));
                if ($sn !== '') {
                    $candidateOrderNos[] = $sn;
                }
            }

            $shippedOrClosedMpOrders = [];
            $candidateOrderNos = array_values(array_unique($candidateOrderNos));
            if (! empty($candidateOrderNos)) {
                $closedOrderStatuses = [
                    'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED',
                    'IN_TRANSIT', 'DELIVERED', 'CANCELLED', 'TO_RETURN', 'REFUNDED', 'REFUND_REQUESTED',
                ];
                $handedOverLogisticsStatuses = [
                    'LOGISTICS_PICKUP_DONE', 'LOGISTICS_DELIVERY_DONE', 'IN_TRANSIT', 'DELIVERED',
                ];
                if (Schema::hasTable('shopee_orders')) {
                    $mpRows = DB::table('shopee_orders')
                        ->whereIn('order_sn', $candidateOrderNos)
                        ->get(['order_sn', 'order_status', 'logistics_status']);
                    foreach ($mpRows as $mp) {
                        $snKey = trim((string) $mp->order_sn);
                        $stUpper = strtoupper(trim((string) ($mp->order_status ?? '')));
                        $lgUpper = strtoupper(trim((string) ($mp->logistics_status ?? '')));
                        if (in_array($stUpper, $closedOrderStatuses, true) || in_array($lgUpper, $handedOverLogisticsStatuses, true)) {
                            $shippedOrClosedMpOrders[$snKey] = true;
                        }
                    }
                }
                if (Schema::hasTable('tiktok_orders')) {
                    $mpRows = DB::table('tiktok_orders')
                        ->whereIn('order_sn', $candidateOrderNos)
                        ->get(['order_sn', 'order_status', 'logistics_status']);
                    foreach ($mpRows as $mp) {
                        $snKey = trim((string) $mp->order_sn);
                        $stUpper = strtoupper(trim((string) ($mp->order_status ?? '')));
                        $lgUpper = strtoupper(trim((string) ($mp->logistics_status ?? '')));
                        if (in_array($stUpper, $closedOrderStatuses, true) || in_array($lgUpper, $handedOverLogisticsStatuses, true)) {
                            $shippedOrClosedMpOrders[$snKey] = true;
                        }
                    }
                }
            }

            $courierCounts = [];
            $seenPickupKeys = [];
            foreach ($pendingPickupRows as $row) {
                $sn = trim((string) ($row->order_number ?? ''));
                if ($sn !== '' && isset($shippedOrClosedMpOrders[$sn])) {
                    continue;
                }
                $dedupKey = $sn !== '' ? 'SN:' . strtoupper($sn) : 'ID:' . $row->id;
                if (isset($seenPickupKeys[$dedupKey])) {
                    continue;
                }
                $seenPickupKeys[$dedupKey] = true;

                $courierName = trim((string) ($row->shipping_courier ?? ''));
                if ($courierName === '') {
                    continue;
                }
                $courierCounts[$courierName] = ($courierCounts[$courierName] ?? 0) + 1;
            }

            $pickupQueue = [];
            foreach ($courierCounts as $courierName => $cnt) {
                $pickupQueue[] = [
                    'courier' => $courierName,
                    'count'   => $cnt,
                ];
            }
            usort($pickupQueue, static function (array $a, array $b): int {
                if ($a['count'] !== $b['count']) {
                    return $b['count'] <=> $a['count'];
                }

                return strcmp($a['courier'], $b['courier']);
            });

            $summary = [
                'total_orders'           => (int) ($rawSummary->total_orders ?? 0),
                'total_items_qty'        => (int) ($rawSummary->total_items_qty ?? 0),
                'daily_products'         => $dailyProducts,
                'daily_orders'           => $dailyOrders,
                'daily_shopee_orders'    => $dailyShopeeOrders,
                'daily_tiktok_orders'    => $dailyTiktokOrders,
                'daily_unique_resis'     => $dailyUniqueResis,
                'daily_printed_orders'   => $dailyPrintedOrders,
                'daily_unprinted_orders' => $dailyUnprintedOrders,
                'daily_missing_jl'       => $dailyMissingJl,
                'daily_est_income'       => $dailyEstIncome,
                'daily_date_label'       => $dailyDateLabel,
                'pickup_queue'           => $pickupQueue,
                'total_rj'               => (int) ($rawSummary->total_rj ?? 0),
                'total_has_dpp'          => (int) ($rawSummary->total_has_dpp ?? 0),
                'total_ready'            => (int) ($rawSummary->total_ready ?? 0),
                'total_oos'              => (int) ($rawSummary->total_oos ?? 0),
                'total_substitusi'       => (int) ($rawSummary->total_substitusi ?? 0),
                'total_has_resi'         => (int) ($rawSummary->total_has_resi ?? 0),
                'total_missing_jl'       => (int) ($rawSummary->total_missing_jl ?? 0),
                'total_est_income'       => (float) ($rawSummary->total_est_income ?? 0),
                'total_net_payout'       => (float) ($rawSummary->total_net_payout ?? 0),
            ];

            $channels = CutOffOrder::query()
                ->onlyProcessed()
                ->select('channel', DB::raw('count(*) as count'))
                ->groupBy('channel')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($item) => [
                    'name'  => (string) ($item->channel ?? ''),
                    'count' => (int) ($item->count ?? 0),
                ])
                ->values()
                ->all();

            $couriers = CutOffOrder::query()
                ->onlyProcessed()
                ->whereNotNull('shipping_courier')
                ->where('shipping_courier', '!=', '')
                ->select('shipping_courier', DB::raw('count(*) as count'))
                ->groupBy('shipping_courier')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($item) => [
                    'name'  => (string) ($item->shipping_courier ?? ''),
                    'count' => (int) ($item->count ?? 0),
                ])
                ->values()
                ->all();

            $rawReviewSummary = CutOffOrder::query()
                ->onlyProcessed()
                ->whereNotNull('management_flag')
                ->where('management_flag', '!=', '')
                ->selectRaw(
                    "COUNT(*) as total_flagged,
                    COUNT(CASE WHEN management_resolved_at IS NULL THEN 1 END) as total_unresolved,
                    COUNT(CASE WHEN management_resolved_at IS NOT NULL THEN 1 END) as total_resolved,
                    COUNT(CASE WHEN management_flag = 'harga_bermasalah' AND management_resolved_at IS NULL THEN 1 END) as harga_bermasalah,
                    COUNT(CASE WHEN management_flag = 'margin_tipis' AND management_resolved_at IS NULL THEN 1 END) as margin_tipis,
                    COUNT(CASE WHEN management_flag = 'ongkir_tidak_wajar' AND management_resolved_at IS NULL THEN 1 END) as ongkir_tidak_wajar"
                )
                ->first();

            return [
                'summary'        => $summary,
                'channels'       => $channels,
                'couriers'       => $couriers,
                'review_summary' => [
                    'total_flagged'      => (int) ($rawReviewSummary->total_flagged ?? 0),
                    'total_unresolved'   => (int) ($rawReviewSummary->total_unresolved ?? 0),
                    'total_resolved'     => (int) ($rawReviewSummary->total_resolved ?? 0),
                    'harga_bermasalah'   => (int) ($rawReviewSummary->harga_bermasalah ?? 0),
                    'margin_tipis'       => (int) ($rawReviewSummary->margin_tipis ?? 0),
                    'ongkir_tidak_wajar' => (int) ($rawReviewSummary->ongkir_tidak_wajar ?? 0),
                ],
            ];
        };

        if (app()->runningUnitTests()) {
            $overview = $computeOverview();
        } else {
            try {
                $overview = \Illuminate\Support\Facades\Cache::store('file')->remember(
                    "cut_off_overview_v8_{$cacheVer}_{$todayStart}",
                    30,
                    $computeOverview
                );
            } catch (\Throwable) {
                $overview = $computeOverview();
            }
        }

        if (! $canSeeReview) {
            $orders->getCollection()->transform(static function (CutOffOrder $order) {
                $order->setAttribute('management_flag', null);
                $order->setAttribute('management_note', null);
                $order->setAttribute('management_reviewed_by', null);
                $order->setAttribute('management_reviewed_by_name', null);
                $order->setAttribute('management_reviewed_at', null);
                $order->setAttribute('management_resolved_at', null);
                $order->setAttribute('management_resolved_by_name', null);
                $order->setAttribute('management_resolved_note', null);

                return $order;
            });
        }

        $sanitizeList = static function ($list): array {
            if ($list instanceof \Illuminate\Support\Collection) {
                return $list->values()->all();
            }
            if (is_array($list)) {
                return array_values($list);
            }
            return [];
        };

        return Inertia::render('CutOff/Index', [
            'orders'        => $orders,
            'filters'       => ! empty($filters) ? (object) $filters : (object) ['page' => (int) $request->input('page', 1)],
            'summary'       => (array) ($overview['summary'] ?? []),
            'channels'      => $sanitizeList($overview['channels'] ?? []),
            'couriers'      => $sanitizeList($overview['couriers'] ?? []),
            'reviewSummary' => $canSeeReview ? (array) ($overview['review_summary'] ?? []) : null,
        ]);
    }

    /**
     * Ambil data Pesanan Cut Off untuk di-export menjadi file Excel (.xlsx) di frontend.
     * Hanya mengembalikan kolom ringkas sesuai kebutuhan sheet tanpa mengubah perhitungan Est. Bersih.
     */
    public function exportData(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse|JsonResponse
    {
        $this->ensureProcessedAtColumnReady();

        $filters = $request->only([
            'search',
            'channel',
            'info_gudang',
            'order_status',
            'dpp_status',
            'shipping_courier',
            'shipping_tier',
            'date_from',
            'date_to',
        ]);

        $dateFrom = $this->normalizeExportDate($filters['date_from'] ?? null);
        $dateTo   = $this->normalizeExportDate($filters['date_to'] ?? null);
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $filters['date_from'] = $dateFrom;
        $filters['date_to']   = $dateTo;

        $user = $request->user();
        $roleName = $user?->role?->name;
        $canViewFinancial = $user && (
            (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) ||
            in_array($roleName, ['Super Admin', 'Admin', 'Direktur', 'Management', 'PIC'], true) ||
            (method_exists($user, 'roles') && $user->roles->contains(fn ($r) => in_array($r->name, ['Super Admin', 'Admin', 'Direktur', 'Management', 'PIC'], true)))
        );

        $orders = CutOffOrder::query()
            ->onlyProcessed()
            ->filter($filters)
            ->select([
                'id',
                'order_date',
                'processed_at',
                'channel',
                'order_number',
                'sku_utama',
                'product_name',
                'variation_name',
                'qty',
                'buyer_username',
                'est_net_income',
                'shipping_courier',
                'financial_breakdown',
                'order_status',
            ])
            ->orderByRaw('DATE(COALESCE(processed_at, order_date)) ASC')
            ->orderByRaw("CASE WHEN UPPER(channel) LIKE 'SH%' THEN 1 WHEN UPPER(channel) LIKE 'TT%' THEN 2 ELSE 3 END ASC")
            ->orderByRaw('COALESCE(processed_at, order_date) ASC')
            ->orderBy('id', 'asc')
            ->get();

        // Lookup nama penerima TikTok dari tiktok_orders (lebih akurat dari buyer_uid)
        $ttOrderNumbers = $orders
            ->filter(fn ($o) => str_starts_with(strtoupper(trim((string) ($o->channel ?? ''))), 'TT'))
            ->pluck('order_number')
            ->unique()
            ->values()
            ->toArray();

        $ttRecipientMap = [];
        if (!empty($ttOrderNumbers)) {
            \App\Models\TiktokOrder::whereIn('order_sn', $ttOrderNumbers)
                ->get(['order_sn', 'buyer_username', 'recipient_data'])
                ->each(function ($tto) use (&$ttRecipientMap) {
                    $recipName = '';
                    if (is_array($tto->recipient_data) && !empty($tto->recipient_data['name'])) {
                        $recipName = trim((string) $tto->recipient_data['name']);
                    }
                    if ($recipName === '' && !empty($tto->buyer_username)) {
                        $bUser = trim((string) $tto->buyer_username);
                        // Jangan tampilkan buyer_uid (string panjang tanpa spasi & karakter campuran)
                        $recipName = (strlen($bUser) < 50 && !preg_match('/^[A-Za-z0-9]{30,}$/', $bUser))
                            ? $bUser : '';
                    }
                    $ttRecipientMap[$tto->order_sn] = $recipName;
                });
        }

        $headers = ['Tanggal', 'Nomor Urut', 'Platform', 'No Pesanan', 'SKU', 'Varian', 'QTY', 'Username'];
        if ($canViewFinancial) {
            $headers[] = 'Est Bersih';
        }
        $headers[] = 'Ekspedisi';
        $headers[] = 'Status';

        $rows = [];
        $no   = 1;

        foreach ($orders as $order) {
            $rawDate = $order->processed_at ?? $order->order_date;
            $formattedDate = '';
            if ($rawDate) {
                try {
                    $formattedDate = \Carbon\Carbon::parse($rawDate)->timezone('Asia/Jakarta')->format('d-m-y');
                } catch (\Throwable) {
                    $formattedDate = (string) $rawDate;
                }
            }

            $channelRaw = strtoupper(trim((string) ($order->channel ?? '')));
            $platform = match (true) {
                $channelRaw === 'SH' || str_starts_with($channelRaw, 'SH') => 'Shopee',
                $channelRaw === 'TT' || str_starts_with($channelRaw, 'TT') => 'TikTok',
                default => trim((string) ($order->channel ?? '')),
            };

            // Username: TikTok → pakai recipient name dari tiktok_orders
            $orderNumber = (string) ($order->order_number ?? '');
            if ($platform === 'TikTok' && isset($ttRecipientMap[$orderNumber]) && $ttRecipientMap[$orderNumber] !== '') {
                $rawUsername = $ttRecipientMap[$orderNumber];
            } else {
                $rawUsername = (string) ($order->buyer_username ?? '');
                if ($platform === 'TikTok' && str_contains($rawUsername, '@')) {
                    $rawUsername = explode('@', $rawUsername)[0];
                }
                // Jika masih tampak seperti buyer_uid (panjang & tanpa spasi), tampilkan '-'
                if ($platform === 'TikTok' && strlen($rawUsername) >= 25 && preg_match('/^[A-Za-z0-9]{25,}$/', $rawUsername)) {
                    $rawUsername = '-';
                }
            }

            $courier     = (string) ($order->shipping_courier ?? '');
            $isCancelled = CutOffOrder::isCancelledStatus($order->order_status ?? null);
            $statusLabel = $isCancelled ? 'Batal' : '';

            $breakdownItems = is_array($order->financial_breakdown)
                ? ($order->financial_breakdown['items'] ?? null)
                : null;

            if (is_array($breakdownItems) && count($breakdownItems) > 1) {
                foreach ($breakdownItems as $item) {
                    $itemSku = trim((string) ($item['sku'] ?? ''));
                    if ($itemSku === '' || $itemSku === '-') {
                        $itemSku = trim((string) ($order->sku_utama ?? ''));
                    }
                    $itemVarian = $this->resolveExportVarian($order, is_array($item) ? $item : null, true);
                    $itemQty = max(1, (int) ($item['qty'] ?? 1));

                    $row = [$formattedDate, $no++, $platform, $orderNumber, $itemSku, $itemVarian, $itemQty, $rawUsername];
                    if ($canViewFinancial) {
                        $row[] = (float) ($item['est_net_income'] ?? 0);
                    }
                    $row[] = $courier;
                    $row[] = $statusLabel;
                    $rows[] = ['data' => $row, 'cancelled' => $isCancelled];
                }
            } else {
                $sku = $this->resolveExportSku($order);
                $singleItem = (is_array($breakdownItems) && count($breakdownItems) === 1) ? reset($breakdownItems) : null;
                $varian = $this->resolveExportVarian($order, is_array($singleItem) ? $singleItem : null);
                $row = [$formattedDate, $no++, $platform, $orderNumber, $sku, $varian, (int) ($order->qty ?? 0), $rawUsername];
                if ($canViewFinancial) {
                    $row[] = (float) ($order->est_net_income ?? 0);
                }
                $row[] = $courier;
                $row[] = $statusLabel;
                $rows[] = ['data' => $row, 'cancelled' => $isCancelled];
            }
        }

        $dateTag = match (true) {
            $dateFrom !== null && $dateTo !== null && $dateFrom === $dateTo => $dateFrom,
            $dateFrom !== null && $dateTo !== null                          => "{$dateFrom}_sd_{$dateTo}",
            $dateFrom !== null                                              => "mulai_{$dateFrom}",
            $dateTo !== null                                                => "sampai_{$dateTo}",
            default                                                         => now('Asia/Jakarta')->format('Y-m-d'),
        };
        $fileName = "Pesanan_Cut_Off_{$dateTag}.xlsx";

        // Jika request Accept JSON (fetch lama) → kembalikan JSON plain
        if ($request->wantsJson()) {
            return response()->json([
                'headers'        => $headers,
                'rows'           => array_map(fn ($r) => $r['data'], $rows),
                'total_orders'   => count($rows),
                'file_name'      => $fileName,
                'cancelled_rows' => array_keys(array_filter($rows, fn ($r) => $r['cancelled'])),
            ]);
        }

        // Stream binary .xlsx dengan styling warna merah di baris Batal
        $xlsxBinary = $this->buildXlsx($headers, $rows);

        return response()->streamDownload(function () use ($xlsxBinary) {
            echo $xlsxBinary;
        }, $fileName, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ]);
    }

    /**
     * Normalisasi input tanggal Y-m-d untuk filter export.
     */
    private function normalizeExportDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return $trimmed;
        }
        try {
            return \Carbon\Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ambil SKU untuk export Excel (mendukung pesanan multi-item via financial_breakdown).
     */
    private function resolveExportSku(CutOffOrder $order): string
    {
        $breakdownItems = is_array($order->financial_breakdown) ? ($order->financial_breakdown['items'] ?? null) : null;
        if (is_array($breakdownItems) && count($breakdownItems) > 1) {
            $skus = [];
            foreach ($breakdownItems as $item) {
                $candidate = trim((string) ($item['sku'] ?? ''));
                if ($candidate !== '' && $candidate !== '-' && ! in_array($candidate, $skus, true)) {
                    $skus[] = $candidate;
                }
            }
            if (! empty($skus)) {
                return implode(', ', $skus);
            }
        }

        $mainSku = trim((string) ($order->sku_utama ?? ''));
        return ($mainSku === '-' ? '' : $mainSku);
    }

    /**
     * Ambil nama varian untuk export Excel (prioritas: variation per item -> variation_name -> name/product_name).
     *
     * @param  array<string, mixed>|null  $item
     */
    private function resolveExportVarian(CutOffOrder $order, ?array $item = null, bool $isMultiItem = false): string
    {
        $candidates = [];
        if ($item !== null) {
            $candidates[] = $item['variation'] ?? null;
            if ($isMultiItem) {
                $candidates[] = $item['name'] ?? null;
            }
        }
        $candidates[] = $order->variation_name;
        if ($item !== null && ! $isMultiItem) {
            $candidates[] = $item['name'] ?? null;
        }
        $candidates[] = $order->product_name;

        foreach ($candidates as $candidate) {
            $val = trim((string) ($candidate ?? ''));
            if ($val !== '' && $val !== '-') {
                return $val;
            }
        }

        return '';
    }

    /**
     * Build native OOXML .xlsx binary dengan support styling sel merah untuk baris BATAL.
     * Tidak membutuhkan library tambahan — menggunakan ZipArchive + string XML.
     *
     * @param  string[]  $headers
     * @param  array<array{data: array, cancelled: bool}>  $rows
     */
    private function buildXlsx(array $headers, array $rows): string
    {
        // ---- Shared strings ----
        $strings = [];
        $strIndex = function (string $s) use (&$strings): int {
            if (!isset($strings[$s])) {
                $strings[$s] = count($strings);
            }
            return $strings[$s];
        };

        $xmlEsc = fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_COMPAT, 'UTF-8');

        // ---- Styles ----
        // styleId 0 = normal, 1 = header (bold), 2 = red text (batal),
        // 3 = number plain, 4 = number currency, 5 = text (force string)
        $stylesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="4">
    <font><sz val="10"/><name val="Calibri"/></font>
    <font><sz val="10"/><b/><name val="Calibri"/></font>
    <font><sz val="10"/><color rgb="FFCC0000"/><name val="Calibri"/></font>
    <font><sz val="10"/><b/><color rgb="FFCC0000"/><name val="Calibri"/></font>
  </fonts>
  <fills count="2">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
  </fills>
  <borders count="1">
    <border><left/><right/><top/><bottom/><diagonal/></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="6">
    <xf numFmtId="0"  fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0"  fontId="1" fillId="0" borderId="0" xfId="0"><alignment horizontal="center" wrapText="1"/></xf>
    <xf numFmtId="0"  fontId="2" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0"  fontId="2" fillId="0" borderId="0" xfId="0"><alignment horizontal="center"/></xf>
    <xf numFmtId="3"  fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0"/>
  </cellXfs>
</styleSheet>
XML;
        // styleId map: 0=normal, 1=header, 2=redNormal, 3=redCenter, 4=currency, 5=text(force)

        // ---- Build sheet rows ----
        $sheetRows = '';
        $rowNum    = 1;

        // Header row (styleId=1)
        $sheetRows .= "<row r=\"{$rowNum}\">";
        $col = 0;
        foreach ($headers as $h) {
            $addr  = $this->xlsxCellAddr($col++, $rowNum);
            $si    = $strIndex($h);
            $sheetRows .= "<c r=\"{$addr}\" t=\"s\" s=\"1\"><v>{$si}</v></c>";
        }
        $sheetRows .= '</row>';
        $rowNum++;

        foreach ($rows as $rowMeta) {
            $data      = $rowMeta['data'];
            $cancelled = $rowMeta['cancelled'];
            // base style: 0=normal, red base=2
            $baseStyle    = $cancelled ? 2 : 0;
            $centerStyle  = $cancelled ? 3 : 0;
            $numStyle     = $cancelled ? 2 : 4;   // Est Bersih: currency or red
            $textStyle    = $cancelled ? 2 : 5;   // force string

            $sheetRows .= "<row r=\"{$rowNum}\">";
            $col = 0;
            foreach ($data as $idx => $val) {
                $addr   = $this->xlsxCellAddr($col, $rowNum);
                $header = $headers[$col] ?? '';

                if ($header === 'Nomor Urut' || $header === 'QTY') {
                    $n = (int) $val;
                    $sheetRows .= "<c r=\"{$addr}\" t=\"n\" s=\"{$baseStyle}\"><v>{$n}</v></c>";
                } elseif ($header === 'Est Bersih') {
                    $n = (float) $val;
                    $sheetRows .= "<c r=\"{$addr}\" t=\"n\" s=\"{$numStyle}\"><v>{$n}</v></c>";
                } elseif ($header === 'No Pesanan') {
                    // force text agar tidak scientific notation
                    $si = $strIndex((string) $val);
                    $sheetRows .= "<c r=\"{$addr}\" t=\"s\" s=\"{$textStyle}\"><v>{$si}</v></c>";
                } elseif ($header === 'Status') {
                    $si = $strIndex((string) $val);
                    $sheetRows .= "<c r=\"{$addr}\" t=\"s\" s=\"{$baseStyle}\"><v>{$si}</v></c>";
                } else {
                    $si = $strIndex((string) $val);
                    $sheetRows .= "<c r=\"{$addr}\" t=\"s\" s=\"{$baseStyle}\"><v>{$si}</v></c>";
                }
                $col++;
            }
            $sheetRows .= '</row>';
            $rowNum++;
        }

        // ---- Column widths ----
        $colWidths = '';
        foreach ($headers as $i => $h) {
            $maxLen = strlen($h);
            foreach ($rows as $r) {
                $v = (string) ($r['data'][$i] ?? '');
                if (strlen($v) > $maxLen) $maxLen = strlen($v);
            }
            $w        = min(45, max(10, $maxLen + 3));
            $ci       = $i + 1;
            $colWidths .= "<col min=\"{$ci}\" max=\"{$ci}\" width=\"{$w}\" customWidth=\"1\"/>";
        }
        $totalRows  = $rowNum - 1;
        $lastColLtr = $this->xlsxColLetter(count($headers) - 1);
        $dimension  = "A1:{$lastColLtr}{$totalRows}";

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . "<dimension ref=\"{$dimension}\"/>"
            . "<cols>{$colWidths}</cols>"
            . "<sheetData>{$sheetRows}</sheetData>"
            . '</worksheet>';

        // ---- Shared strings XML ----
        $ssItems = '';
        foreach (array_keys($strings) as $s) {
            $ssItems .= '<si><t xml:space="preserve">' . $xmlEsc($s) . '</t></si>';
        }
        $ssCount  = count($strings);
        $ssXml    = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . "<sst xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" count=\"{$ssCount}\" uniqueCount=\"{$ssCount}\">"
            . $ssItems . '</sst>';

        // ---- Workbook & rels ----
        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Pesanan Cut Off" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';

        $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        // ---- Zip assembly ----
        $tmpFile = tempnam(sys_get_temp_dir(), 'cutoff_xlsx_');
        $zip     = new \ZipArchive();
        $zip->open($tmpFile, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml',              $contentTypes);
        $zip->addFromString('_rels/.rels',                      $rootRels);
        $zip->addFromString('xl/workbook.xml',                  $workbookXml);
        $zip->addFromString('xl/_rels/workbook.xml.rels',       $wbRels);
        $zip->addFromString('xl/worksheets/sheet1.xml',         $sheetXml);
        $zip->addFromString('xl/sharedStrings.xml',             $ssXml);
        $zip->addFromString('xl/styles.xml',                    $stylesXml);
        $zip->close();

        $binary = file_get_contents($tmpFile);
        unlink($tmpFile);

        return $binary;
    }

    /** Konversi indeks kolom (0-based) ke huruf Excel (A, B, ..., Z, AA, ...) */
    private function xlsxColLetter(int $col): string
    {
        $letter = '';
        $col++;
        while ($col > 0) {
            $rem    = ($col - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $col    = (int) (($col - $rem - 1) / 26);
        }
        return $letter;
    }

    /** Konversi (col 0-based, row 1-based) ke alamat sel Excel misal A1, B3 */
    private function xlsxCellAddr(int $col, int $row): string
    {
        return $this->xlsxColLetter($col) . $row;
    }

    /**
     * Tambah data pesanan Cut Off baru secara manual.
     */
    public function store(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $validated = $request->validate([
            'order_date'             => ['nullable', 'date'],
            'channel'                => ['required', 'string', 'max:50'],
            'order_number'           => ['required', 'string', 'max:100'],
            'jl_number'              => ['nullable', 'string', 'max:100'],
            'buyer_username'         => ['nullable', 'string', 'max:150'],
            'shipping_courier'       => ['nullable', 'string', 'max:100'],
            'sku_utama'              => ['nullable', 'string', 'max:150'],
            'sku_pengganti'          => ['nullable', 'string', 'max:150'],
            'product_name'           => ['nullable', 'string', 'max:255'],
            'variation_name'         => ['nullable', 'string', 'max:255'],
            'qty'                    => ['required', 'integer', 'min:1'],
            'recheck_qty'            => ['nullable', 'integer'],
            'package_count'          => ['nullable', 'string', 'max:50'],
            'info_gudang'            => ['nullable', 'string', 'max:100'],
            'order_status'           => ['nullable', 'string', 'max:100'],
            'keterangan_solutif'     => ['nullable', 'string'],
            'est_net_income'         => ['nullable', 'numeric'],
            'marketplace_net_payout' => ['nullable', 'numeric'],
            'sheet_dpp'              => ['nullable', 'string', 'max:100'],
            'dpp_number'             => ['nullable', 'string', 'max:100'],
        ]);

        if (empty($validated['order_date'])) {
            $validated['order_date'] = now('Asia/Jakarta')->toDateString();
        }

        if (
            ! CutOffOrder::isExcludedStatus($validated['order_status'] ?? null)
            && Schema::hasColumn('cut_off_orders', 'processed_at')
        ) {
            $validated['processed_at'] = now('Asia/Jakarta')->format('Y-m-d H:i:s');
        }

        $order = CutOffOrder::create($validated);

        return back()->with('success', "Pesanan #{$order->order_number} ({$order->channel}) berhasil ditambahkan.");
    }

    /**
     * Import batch data pesanan dari hasil pembacaan Spreadsheet Excel.
     */
    public function importBatch(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $request->validate([
            'rows'   => ['required', 'array', 'min:1'],
            'rows.*' => ['array'],
        ]);

        $rows = $request->input('rows');
        $shopeeService = app(ShopeeSyncService::class);
        $shopeeService->ensureSchema();
        $hasFinancialBreakdown = Schema::hasColumn('cut_off_orders', 'financial_breakdown');
        $hasProcessedAt        = Schema::hasColumn('cut_off_orders', 'processed_at');

        $inserted = 0;
        $updated = 0;
        $rejected = 0;
        $batch = [];
        $now = now();

        $incomingOrderNos = [];
        foreach ($rows as $r) {
            if (! empty($r['order_number'])) {
                $incomingOrderNos[] = strtoupper(trim((string) $r['order_number']));
            }
        }
        $existingByUpperOrder = [];
        if (! empty($incomingOrderNos)) {
            $existingRows = CutOffOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), array_values(array_unique($incomingOrderNos)))
                ->get()
                ->groupBy(fn ($item) => strtoupper(trim((string) $item->order_number)));
            foreach ($existingRows as $key => $group) {
                $existingByUpperOrder[$key] = $group;
            }
        }

        foreach ($rows as $r) {
            if (empty($r['order_number'])) {
                continue;
            }

            $orderNumber = trim((string) $r['order_number']);
            $channel = ! empty($r['channel']) ? trim((string) $r['channel']) : 'MANUAL';
            if (self::isCorruptedOrderRow($orderNumber, $channel)) {
                $rejected++;
                continue;
            }

            $orderKey = strtoupper($orderNumber);
            if (isset($existingByUpperOrder[$orderKey])) {
                $updateFields = [];
                foreach (['jl_number', 'dpp_number', 'sheet_dpp', 'info_gudang', 'sku_pengganti', 'keterangan_solutif', 'order_status', 'shipping_courier'] as $field) {
                    if (array_key_exists($field, $r) && trim((string) $r[$field]) !== '') {
                        $updateFields[$field] = trim((string) $r[$field]);
                    }
                }
                if (! empty($updateFields)) {
                    foreach ($existingByUpperOrder[$orderKey] as $existingRow) {
                        $existingRow->update($updateFields);
                        $updated++;
                    }
                }
                continue;
            }

            $rowPayload = [
                'order_date'             => !empty($r['order_date']) ? $r['order_date'] : $now->toDateString(),
                'channel'                => $channel,
                'order_number'           => $orderNumber,
                'jl_number'              => ! empty($r['jl_number']) ? trim((string) $r['jl_number']) : null,
                'buyer_username'         => $r['buyer_username'] ?? null,
                'shipping_courier'       => $r['shipping_courier'] ?? null,
                'sku_utama'              => $r['sku_utama'] ?? null,
                'sku_pengganti'          => $r['sku_pengganti'] ?? null,
                'product_name'           => $r['product_name'] ?? null,
                'variation_name'         => $r['variation_name'] ?? null,
                'qty'                    => (int) ($r['qty'] ?? 1),
                'recheck_qty'            => isset($r['recheck_qty']) && $r['recheck_qty'] !== '' ? (int) $r['recheck_qty'] : null,
                'package_count'          => $r['package_count'] ?? null,
                'info_gudang'            => $r['info_gudang'] ?? null,
                'order_status'           => $r['order_status'] ?? null,
                'keterangan_solutif'     => $r['keterangan_solutif'] ?? null,
                'est_net_income'         => self::parseCleanNumber($r['est_net_income'] ?? $r['est_bersih'] ?? null),
                'marketplace_net_payout' => self::parseCleanNumber($r['marketplace_net_payout'] ?? $r['est_net_income'] ?? $r['est_bersih'] ?? null),
                'sheet_dpp'              => $r['sheet_dpp'] ?? null,
                'dpp_number'             => $r['dpp_number'] ?? null,
                'created_at'             => $now,
                'updated_at'             => $now,
            ];

            if ($hasFinancialBreakdown) {
                $rowPayload['financial_breakdown'] = !empty($r['financial_breakdown'])
                    ? json_encode($r['financial_breakdown'], JSON_UNESCAPED_UNICODE)
                    : null;
            }
            if ($hasProcessedAt) {
                $rowPayload['processed_at'] = !empty($r['processed_at'])
                    ? $r['processed_at']
                    : $now->format('Y-m-d H:i:s');
            }

            $batch[] = $rowPayload;

            if (count($batch) >= 500) {
                CutOffOrder::insert($batch);
                $inserted += count($batch);
                $batch = [];
            }
        }

        if (!empty($batch)) {
            CutOffOrder::insert($batch);
            $inserted += count($batch);
        }

        if ($inserted > 0 || $updated > 0) {
            CutOffOrder::bumpCacheVersion();
        }

        if ($inserted === 0 && $updated === 0 && $rejected > 0) {
            return back()->with('error', 'Upload Excel ditolak karena kolom/nomor pesanan tidak sesuai format Cut Off (terdeteksi nomor JL/RJ atau tanggal di kolom Toko). Gunakan tombol "Import No. JL" untuk update nomor JL.');
        }

        $msgParts = [];
        if ($inserted > 0) {
            $msgParts[] = "{$inserted} pesanan baru";
        }
        if ($updated > 0) {
            $msgParts[] = "{$updated} pesanan diperbarui";
        }
        $msg = empty($msgParts)
            ? 'Tidak ada perubahan data baru.'
            : 'Berhasil memproses ' . implode(' & ', $msgParts) . '.';

        return back()->with('success', $msg);
    }

    /**
     * Preview import nomor JL dari Excel.
     * Mencocokkan nomor pesanan dari Excel dengan pesanan yang sudah ada di database ERP.
     */
    public function previewImportJl(Request $request): JsonResponse
    {
        $this->ensureGiftColumnsReady();

        $validated = $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.order_number'   => ['required', 'string'],
            'items.*.jl_number'      => ['required', 'string'],
            'items.*.debet'          => ['nullable', 'numeric'],
            'items.*.gift_jl_number' => ['nullable', 'string', 'max:100'],
            'items.*.gift_debet'     => ['nullable', 'numeric'],
        ]);

        $items = $validated['items'];
        $orderNumbersUpper = array_values(array_unique(array_filter(array_map(
            fn ($i) => strtoupper(trim((string) $i['order_number'])),
            $items
        ))));

        // Ambil data pesanan yang cocok dari DB CutOffOrder maupun ShopeeSettlement (pencocokan trim + case-insensitive)
        $dbOrders = collect();
        $settlementOrders = collect();
        if (! empty($orderNumbersUpper)) {
            $dbOrders = CutOffOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNumbersUpper)
                ->get(['id', 'order_number', 'channel', 'buyer_username', 'sku_utama', 'jl_number', 'gift_jl_number', 'piutang_debet', 'gift_enabled', 'order_status'])
                ->keyBy(fn ($o) => strtoupper(trim((string) $o->order_number)));

            \App\Models\ShopeeSettlement::ensureSchema();
            $settlementOrders = \App\Models\ShopeeSettlement::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNumbersUpper)
                ->get(['id', 'order_number', 'jl_number', 'bruto'])
                ->keyBy(fn ($s) => strtoupper(trim((string) $s->order_number)));
        }

        $matched = [];
        $unmatched = [];
        $totalChanged = 0;

        foreach ($items as $item) {
            $orderNo   = trim((string) $item['order_number']);
            $orderKey  = strtoupper($orderNo);
            $newJl     = trim((string) $item['jl_number']);
            $newGiftJl = isset($item['gift_jl_number']) && trim((string) $item['gift_jl_number']) !== ''
                ? trim((string) $item['gift_jl_number'])
                : null;
            $debetVal = isset($item['debet']) && $item['debet'] !== null ? (float) $item['debet'] : null;

            $st = $settlementOrders[$orderKey] ?? null;
            $stNeedsUpdate = false;
            if ($st) {
                $stJl = $st->jl_number !== null ? trim((string) $st->jl_number) : null;
                $stBruto = $st->bruto !== null ? (float) $st->bruto : null;
                $stNeedsUpdate = ($stJl !== $newJl) || ($debetVal !== null && $stBruto !== $debetVal);
            }

            if (isset($dbOrders[$orderKey])) {
                $db = $dbOrders[$orderKey];
                $currentJl = $db->jl_number !== null ? trim((string) $db->jl_number) : null;
                $currentGiftJl = $db->gift_jl_number !== null ? trim((string) $db->gift_jl_number) : null;
                $currentDebet = $db->piutang_debet !== null ? (float) $db->piutang_debet : null;
                $isChanged = ($currentJl !== $newJl)
                    || ($newGiftJl !== null && $currentGiftJl !== $newGiftJl)
                    || ($debetVal !== null && $currentDebet !== $debetVal)
                    || $stNeedsUpdate;
                if ($isChanged) {
                    $totalChanged++;
                }

                $matched[] = [
                    'id'              => $db->id,
                    'order_number'    => $db->order_number,
                    'channel'         => $db->channel,
                    'buyer_username'  => $db->buyer_username,
                    'sku_utama'       => $db->sku_utama,
                    'current_jl'      => $currentJl,
                    'new_jl'          => $newJl,
                    'current_gift_jl' => $currentGiftJl,
                    'new_gift_jl'     => $newGiftJl,
                    'debet'           => $debetVal,
                    'gift_debet'      => isset($item['gift_debet']) && $item['gift_debet'] !== null ? (float) $item['gift_debet'] : null,
                    'gift_enabled'    => (bool) ($db->gift_enabled ?? false),
                    'order_status'    => $db->order_status,
                    'is_changed'      => $isChanged,
                ];
            } elseif (isset($settlementOrders[$orderKey])) {
                $st = $settlementOrders[$orderKey];
                $currentJl = $st->jl_number !== null ? trim((string) $st->jl_number) : null;
                $currentBruto = $st->bruto !== null ? (float) $st->bruto : null;
                $isChanged = ($currentJl !== $newJl) || ($debetVal !== null && $currentBruto !== $debetVal);
                if ($isChanged) {
                    $totalChanged++;
                }

                $matched[] = [
                    'id'              => $st->id,
                    'order_number'    => $st->order_number,
                    'channel'         => 'SH',
                    'buyer_username'  => null,
                    'sku_utama'       => null,
                    'current_jl'      => $currentJl,
                    'new_jl'          => $newJl,
                    'current_gift_jl' => null,
                    'new_gift_jl'     => $newGiftJl,
                    'debet'           => $debetVal,
                    'gift_debet'      => isset($item['gift_debet']) && $item['gift_debet'] !== null ? (float) $item['gift_debet'] : null,
                    'gift_enabled'    => false,
                    'order_status'    => null,
                    'is_changed'      => $isChanged,
                ];
            } else {
                $unmatched[] = [
                    'order_number' => $orderNo,
                    'jl_number'    => $newJl,
                    'debet'        => $debetVal,
                    'reason'       => 'Nomor pesanan belum ada di Pesanan Cut Off maupun Pelunasan SH',
                ];
            }
        }

        return response()->json([
            'success'         => true,
            'total_excel'     => count($items),
            'total_matched'   => count($matched),
            'total_unmatched' => count($unmatched),
            'total_changed'   => $totalChanged,
            'matched'         => $matched,
            'unmatched'       => $unmatched,
        ]);
    }

    /**
     * Terapkan dan simpan pembaruan nomor JL dari Excel ke database.
     */
    public function importJl(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $this->ensureGiftColumnsReady();

        $validated = $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.order_number'   => ['required', 'string'],
            'items.*.jl_number'      => ['required', 'string'],
            'items.*.debet'          => ['nullable', 'numeric'],
            'items.*.gift_jl_number' => ['nullable', 'string', 'max:100'],
        ]);

        \App\Models\ShopeeSettlement::ensureSchema();

        $items = $validated['items'];
        $updatedCount = 0;

        DB::transaction(function () use ($items, &$updatedCount) {
            foreach ($items as $item) {
                $orderNumber  = strtoupper(trim((string) $item['order_number']));
                $jlNumber     = trim((string) $item['jl_number']);
                $debet        = isset($item['debet']) && $item['debet'] !== null ? (float) $item['debet'] : null;
                $giftJlNumber = isset($item['gift_jl_number']) && trim((string) $item['gift_jl_number']) !== ''
                    ? trim((string) $item['gift_jl_number'])
                    : null;

                $updateCols = ['jl_number' => $jlNumber];
                if ($debet !== null) {
                    $updateCols['piutang_debet'] = $debet;
                }
                if ($giftJlNumber !== null) {
                    $updateCols['gift_jl_number'] = $giftJlNumber;
                }

                $affected = CutOffOrder::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                    ->update($updateCols);

                $settlementCols = ['jl_number' => $jlNumber];
                if ($debet !== null) {
                    $settlementCols['bruto'] = $debet;
                }
                $settlementAffected = \App\Models\ShopeeSettlement::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                    ->update($settlementCols);

                $updatedCount += max($affected, $settlementAffected);
            }
        });

        if ($updatedCount > 0) {
            CutOffOrder::bumpCacheVersion();

            return back()->with('success', "Berhasil memperbarui Nomor JL untuk {$updatedCount} pesanan.");
        }

        return back()->with('error', 'Tidak ada pesanan yang diperbarui karena nomor pesanan tidak ditemukan di database.');
    }

    /**
     * Pastikan kolom gift_enabled, gift_name, gift_sku, gift_variant tersedia di cut_off_orders.
     */
    private function ensureGiftColumnsReady(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        if (! Schema::hasTable('cut_off_orders')) {
            return;
        }

        if (
            Schema::hasColumn('cut_off_orders', 'gift_enabled')
            && Schema::hasColumn('cut_off_orders', 'gift_jl_number')
            && Schema::hasColumn('cut_off_orders', 'gift_items')
        ) {
            return;
        }

        try {
            Schema::table('cut_off_orders', function (\Illuminate\Database\Schema\Blueprint $table) {
                if (! Schema::hasColumn('cut_off_orders', 'gift_enabled')) {
                    $table->boolean('gift_enabled')->default(false)->index();
                }
                if (! Schema::hasColumn('cut_off_orders', 'gift_name')) {
                    $table->string('gift_name', 120)->nullable();
                }
                if (! Schema::hasColumn('cut_off_orders', 'gift_sku')) {
                    $table->string('gift_sku', 150)->nullable();
                }
                if (! Schema::hasColumn('cut_off_orders', 'gift_variant')) {
                    $table->string('gift_variant', 200)->nullable();
                }
                if (! Schema::hasColumn('cut_off_orders', 'gift_items')) {
                    $table->json('gift_items')->nullable();
                }
                if (! Schema::hasColumn('cut_off_orders', 'gift_jl_number')) {
                    $table->string('gift_jl_number', 100)->nullable()->index();
                }
            });
        } catch (\Throwable) {
            // Abaikan jika sudah dibuat oleh request paralel
        }
    }

    /**
     * Tandai atau batalkan Gift secara massal pada pesanan yang dipilih admin di Pesanan Cut Off.
     */
    public function bulkSetGift(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $this->ensureGiftColumnsReady();

        $validated = $request->validate([
            'order_ids'   => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer'],
            'enabled'     => ['required', 'boolean'],
            'gift_name'   => ['nullable', 'string', 'max:120'],
        ]);

        $enabled = (bool) $validated['enabled'];
        $giftName = trim((string) ($validated['gift_name'] ?? 'VIRGO'));
        if ($giftName === '') {
            $giftName = 'VIRGO';
        }

        $orders = CutOffOrder::query()->whereIn('id', $validated['order_ids'])->get();
        if ($orders->isEmpty()) {
            return back()->with('error', 'Pesanan terpilih tidak ditemukan.');
        }

        $updated = 0;
        DB::transaction(function () use ($orders, $enabled, $giftName, &$updated) {
            foreach ($orders as $order) {
                if ($enabled) {
                    if (CutOffOrder::isCancelledStatus($order->order_status ?? null)) {
                        continue;
                    }
                    $updateData = [
                        'gift_enabled' => true,
                        'gift_name'    => $giftName,
                    ];
                    // Jika pesanan layak > 1 gift (misal beli 2 pcs sepatu sekolah >= 290rb) dan gift_items belum diisi,
                    // otomatis siapkan slot sebanyak jumlah gift yang layak agar langsung turun 2 baris saat Export Gift.
                    $existingGiftItems = is_array($order->gift_items) ? $order->gift_items : [];
                    if (count($existingGiftItems) === 0) {
                        $eligibleCount = max(1, $order->eligibleGiftCount());
                        if ($eligibleCount > 1) {
                            $slots = [];
                            for ($s = 0; $s < $eligibleCount; $s++) {
                                $slots[] = [
                                    'name'    => $giftName,
                                    'sku'     => '',
                                    'variant' => $giftName,
                                    'qty'     => 1,
                                ];
                            }
                            $updateData['gift_items'] = $slots;
                        }
                    }
                    $order->update($updateData);
                } else {
                    $order->update([
                        'gift_enabled'   => false,
                        'gift_name'      => null,
                        'gift_sku'       => null,
                        'gift_variant'   => null,
                        'gift_items'     => null,
                        'gift_jl_number' => null,
                    ]);
                }
                $updated++;
            }
        });

        if ($updated > 0) {
            CutOffOrder::bumpCacheVersion();
        }

        $msg = $enabled
            ? "Berhasil menandai {$updated} pesanan mendapat Gift ({$giftName})."
            : "Berhasil membatalkan Gift pada {$updated} pesanan.";

        return back()->with('success', $msg);
    }

    /**
     * Export Excel Gift dengan format kolom identik Pesanan Shopee atau Pesanan TikTok,
     * menambahkan baris Gift (nominal 0, QTY 1) tepat di bawah pesanan yang gift_enabled = true.
     */
    public function exportGiftData(Request $request): JsonResponse
    {
        $this->ensureGiftColumnsReady();

        $platform = strtolower(trim((string) $request->query('platform', 'shopee')));
        if (! in_array($platform, ['shopee', 'tiktok'], true)) {
            $platform = 'shopee';
        }

        $dateFrom = $this->normalizeExportDate($request->query('date_from')) ?: now('Asia/Jakarta')->toDateString();
        $dateTo = $this->normalizeExportDate($request->query('date_to')) ?: $dateFrom;
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $onlyGift = filter_var($request->query('only_gift', false), FILTER_VALIDATE_BOOLEAN);

        $cutOffQuery = CutOffOrder::query()
            ->onlyProcessed()
            ->whereRaw('DATE(COALESCE(processed_at, order_date)) >= ?', [$dateFrom])
            ->whereRaw('DATE(COALESCE(processed_at, order_date)) <= ?', [$dateTo])
            ->where(function ($q) use ($platform) {
                if ($platform === 'shopee') {
                    $q->where('channel', 'like', 'SH%')->orWhere('channel', 'Shopee');
                } else {
                    $q->where('channel', 'like', 'TT%')->orWhere('channel', 'TikTok');
                }
            });

        if ($onlyGift) {
            $cutOffQuery->where('gift_enabled', true);
        }

        $cutOffOrders = $cutOffQuery->get();
        if ($cutOffOrders->isEmpty()) {
            return response()->json([
                'error' => 'Tidak ada pesanan ' . strtoupper($platform) . " pada rentang {$dateFrom} s/d {$dateTo}.",
            ], 404);
        }

        $cutOffByOrderNo = $cutOffOrders->keyBy(fn (CutOffOrder $o) => strtoupper(trim((string) $o->order_number)));

        // Panggil exportData bawaan Shopee / TikTok agar 100% identik kolom & alamatnya
        $wideFrom = \Carbon\Carbon::parse($dateFrom, 'Asia/Jakarta')->subDays(7)->toDateString();
        $subRequest = Request::create('/export-gift-internal', 'GET', [
            'tab'       => 'all',
            'date_type' => 'created',
            'date_from' => $wideFrom,
            'date_to'   => $dateTo,
        ]);
        $subRequest->setUserResolver($request->getUserResolver());

        $baseResponse = $platform === 'shopee'
            ? app(ShopeeOrderController::class)->exportData($subRequest)
            : app(TiktokOrderController::class)->exportData($subRequest);

        $basePayload = $baseResponse->getData(true);
        if (! is_array($basePayload) || empty($basePayload['headers']) || ! is_array($basePayload['rows'] ?? null)) {
            return response()->json([
                'error' => $basePayload['error'] ?? 'Gagal mengambil format export ' . strtoupper($platform) . '.',
            ], 422);
        }

        $headers = $basePayload['headers'];
        $sourceRows = $basePayload['rows'];

        // Kelompokkan baris sumber per No. Pesanan (hanya yang masuk Cut Off rentang tanggal ini)
        $groupedRows = [];
        foreach ($sourceRows as $row) {
            if (! is_array($row) || empty($row[0])) {
                continue;
            }
            $ordKey = strtoupper(trim((string) $row[0]));
            if (! $cutOffByOrderNo->has($ordKey)) {
                continue;
            }
            $groupedRows[$ordKey][] = $row;
        }

        $finalRows = [];
        $giftRowCount = 0;

        foreach ($groupedRows as $ordKey => $orderRows) {
            foreach ($orderRows as $r) {
                $finalRows[] = $r;
            }

            /** @var CutOffOrder|null $co */
            $co = $cutOffByOrderNo->get($ordKey);
            if ($co && $co->gift_enabled && ! CutOffOrder::isCancelledStatus($co->order_status ?? null)) {
                $templateRow = $orderRows[count($orderRows) - 1];
                foreach ($co->resolvedGiftItems() as $gItem) {
                    $giftName = $gItem['name'];
                    $giftSku = $gItem['sku'] !== '' ? $gItem['sku'] : $giftName;
                    $giftVariant = $gItem['variant'] !== '' ? $gItem['variant'] : $giftName;
                    $giftQty = max(1, (int) ($gItem['qty'] ?? 1));

                    $giftRow = $templateRow;
                    if ($platform === 'shopee') {
                        // Kolom Shopee (49 kolom): samakan persis tipe string & format ribuan seperti ShopeeOrderController::exportData
                        // agar sistem SO/DO internal (Delphi) tidak error "'' is not a valid floating point value"
                        $giftRow[12] = '';                 // SKU Induk
                        $giftRow[13] = $giftName;          // Nama Produk
                        $giftRow[14] = $giftSku;           // Nomor Referensi SKU
                        $giftRow[15] = $giftVariant;       // Nama Variasi
                        $giftRow[18] = (string) $giftQty;  // Jumlah
                        $giftRow[19] = '0';                // Returned quantity
                        foreach ([16, 17, 20, 21, 22, 23, 27, 28, 29, 31, 32, 33, 34, 35, 36, 37, 38, 39] as $moneyCol) {
                            if (array_key_exists($moneyCol, $giftRow)) {
                                $giftRow[$moneyCol] = '0';
                            }
                        }
                        // Khusus baris Gift: Total Harga Produk = '50.000' dan Voucher Ditanggung Penjual = '50.000'
                        if (array_key_exists(20, $giftRow)) {
                            $giftRow[20] = '50.000';
                        }
                        if (array_key_exists(27, $giftRow)) {
                            $giftRow[27] = '50.000';
                        }
                        if (array_key_exists(24, $giftRow) && trim((string) $giftRow[24]) === '') {
                            $giftRow[24] = '0 gr';
                        }
                        if (array_key_exists(25, $giftRow) && trim((string) $giftRow[25]) === '') {
                            $giftRow[25] = '1';
                        }
                        if (array_key_exists(26, $giftRow) && trim((string) $giftRow[26]) === '') {
                            $giftRow[26] = '0 gr';
                        }
                        if (array_key_exists(30, $giftRow) && trim((string) $giftRow[30]) === '') {
                            $giftRow[30] = 'N';
                        }
                    } else {
                        // Kolom TikTok (65 kolom): ubah produk/SKU/variasi/qty & nolkan semua kolom nominal
                        $giftRow[5] = '';            // SKU ID
                        $giftRow[6] = $giftSku;      // Seller SKU
                        $giftRow[7] = $giftName;     // Product Name
                        $giftRow[8] = $giftVariant;  // Variation
                        $giftRow[9] = $giftQty;      // Quantity
                        $giftRow[10] = 0;            // Sku Quantity of return
                        for ($moneyCol = 11; $moneyCol <= 28; $moneyCol++) {
                            if (array_key_exists($moneyCol, $giftRow)) {
                                $giftRow[$moneyCol] = 0;
                            }
                        }
                        // Khusus baris Gift: SKU Seller Discount (14) & SKU Subtotal After Discount (15) diisi 50.000
                        if (array_key_exists(14, $giftRow)) {
                            $giftRow[14] = 50000;
                        }
                        if (array_key_exists(15, $giftRow)) {
                            $giftRow[15] = 50000;
                        }
                    }

                    $finalRows[] = $giftRow;
                    $giftRowCount++;
                }
            }
        }

        // Pengaman tambahan: pastikan tidak ada sel angka kosong ('') pada baris Shopee agar parser float tidak error
        if ($platform === 'shopee') {
            $shopeeNumericCols = [16, 17, 18, 19, 20, 21, 22, 23, 25, 27, 28, 29, 31, 32, 33, 34, 35, 36, 37, 38, 39];
            foreach ($finalRows as &$r) {
                foreach ($shopeeNumericCols as $colIdx) {
                    if (array_key_exists($colIdx, $r) && ($r[$colIdx] === null || trim((string) $r[$colIdx]) === '')) {
                        $r[$colIdx] = '0';
                    }
                }
            }
            unset($r);
        }

        $dateTag = $dateFrom === $dateTo ? $dateFrom : "{$dateFrom}_sd_{$dateTo}";
        $fileName = 'Export_Gift_' . strtoupper($platform) . "_{$dateTag}.xlsx";

        return response()->json([
            'headers'                    => $headers,
            'advance_fulfilment_headers' => $basePayload['advance_fulfilment_headers'] ?? [],
            'rows'                       => $finalRows,
            'file_name'                  => $fileName,
            'total_orders'               => count($groupedRows),
            'gift_count'                 => $giftRowCount,
        ]);
    }

    /**
     * Preview Import Gift dari Excel yang sudah dilengkapi kode barang/SKU & variasi oleh admin.
     */
    public function previewImportGift(Request $request): JsonResponse
    {
        $this->ensureGiftColumnsReady();

        $validated = $request->validate([
            'items'                       => ['required', 'array', 'min:1'],
            'items.*.order_number'        => ['required', 'string'],
            'items.*.gift_name'           => ['nullable', 'string', 'max:255'],
            'items.*.gift_sku'            => ['nullable', 'string', 'max:200'],
            'items.*.gift_variant'        => ['nullable', 'string', 'max:255'],
            'items.*.gift_items'          => ['nullable', 'array'],
            'items.*.gift_items.*.name'   => ['nullable', 'string', 'max:255'],
            'items.*.gift_items.*.sku'    => ['nullable', 'string', 'max:200'],
            'items.*.gift_items.*.variant'=> ['nullable', 'string', 'max:255'],
            'items.*.gift_items.*.qty'    => ['nullable', 'integer', 'min:1'],
        ]);

        $items = $validated['items'];
        $orderNumbersUpper = array_values(array_unique(array_filter(array_map(
            fn ($i) => strtoupper(trim((string) $i['order_number'])),
            $items
        ))));

        $dbOrders = ! empty($orderNumbersUpper)
            ? CutOffOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNumbersUpper)
                ->get(['id', 'order_number', 'channel', 'buyer_username', 'sku_utama', 'gift_enabled', 'gift_name', 'gift_sku', 'gift_variant', 'gift_items'])
                ->keyBy(fn ($o) => strtoupper(trim((string) $o->order_number)))
            : collect();

        $normalizeIncomingGifts = static function (array $item): array {
            $rawList = is_array($item['gift_items'] ?? null) && count($item['gift_items']) > 0
                ? $item['gift_items']
                : [[
                    'name'    => $item['gift_name'] ?? '',
                    'sku'     => $item['gift_sku'] ?? '',
                    'variant' => $item['gift_variant'] ?? '',
                    'qty'     => 1,
                ]];

            $normalized = [];
            foreach ($rawList as $g) {
                $gName = trim((string) ($g['name'] ?? ''));
                $gSku = trim((string) ($g['sku'] ?? ''));
                $gVariant = trim((string) ($g['variant'] ?? ''));
                if ($gName === '' && $gSku === '' && $gVariant === '') {
                    continue;
                }
                if ($gName === '') {
                    $gName = $gVariant !== '' ? $gVariant : 'VIRGO';
                }
                $normalized[] = [
                    'name'    => $gName,
                    'sku'     => $gSku,
                    'variant' => $gVariant !== '' ? $gVariant : $gName,
                    'qty'     => max(1, (int) ($g['qty'] ?? 1)),
                ];
            }

            return $normalized;
        };

        $matched = [];
        $unmatched = [];
        $totalChanged = 0;

        foreach ($items as $item) {
            $orderNo = trim((string) $item['order_number']);
            $orderKey = strtoupper($orderNo);
            $newGiftItems = $normalizeIncomingGifts($item);

            if (empty($newGiftItems)) {
                continue;
            }

            $first = $newGiftItems[0];

            if (isset($dbOrders[$orderKey])) {
                /** @var CutOffOrder $db */
                $db = $dbOrders[$orderKey];
                $currentGiftItems = $db->resolvedGiftItems();
                $isChanged = ! $db->gift_enabled || json_encode($currentGiftItems) !== json_encode($newGiftItems);
                if ($isChanged) {
                    $totalChanged++;
                }

                $currentSummary = ! empty($currentGiftItems)
                    ? implode(' | ', array_map(
                        fn ($g) => trim($g['variant'] . ($g['sku'] !== '' ? ' • ' . $g['sku'] : '') . ($g['qty'] > 1 ? ' (x' . $g['qty'] . ')' : '')),
                        $currentGiftItems
                    ))
                    : null;

                $matched[] = [
                    'id'              => $db->id,
                    'order_number'    => $db->order_number,
                    'channel'         => $db->channel,
                    'buyer_username'  => $db->buyer_username,
                    'sku_utama'       => $db->sku_utama,
                    'current_gift'    => $currentSummary,
                    'new_gift_name'   => $first['name'],
                    'new_gift_sku'    => $first['sku'],
                    'new_gift_variant'=> $first['variant'],
                    'new_gift_items'  => $newGiftItems,
                    'is_changed'      => $isChanged,
                ];
            } else {
                $unmatched[] = [
                    'order_number' => $orderNo,
                    'gift_sku'     => implode(', ', array_filter(array_map(fn ($g) => $g['sku'], $newGiftItems))),
                    'gift_variant' => implode(', ', array_map(fn ($g) => $g['variant'] . ($g['qty'] > 1 ? ' (x' . $g['qty'] . ')' : ''), $newGiftItems)),
                    'reason'       => 'Nomor pesanan belum ada di Pesanan Cut Off',
                ];
            }
        }

        return response()->json([
            'success'         => true,
            'total_excel'     => count($matched) + count($unmatched),
            'total_matched'   => count($matched),
            'total_unmatched' => count($unmatched),
            'total_changed'   => $totalChanged,
            'matched'         => $matched,
            'unmatched'       => $unmatched,
        ]);
    }

    /**
     * Terapkan hasil Import Gift dari Excel ke database Pesanan Cut Off.
     */
    public function importGift(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $this->ensureGiftColumnsReady();

        $validated = $request->validate([
            'items'                       => ['required', 'array', 'min:1'],
            'items.*.order_number'        => ['required', 'string'],
            'items.*.gift_name'           => ['nullable', 'string', 'max:255'],
            'items.*.gift_sku'            => ['nullable', 'string', 'max:200'],
            'items.*.gift_variant'        => ['nullable', 'string', 'max:255'],
            'items.*.gift_items'          => ['nullable', 'array'],
            'items.*.gift_items.*.name'   => ['nullable', 'string', 'max:255'],
            'items.*.gift_items.*.sku'    => ['nullable', 'string', 'max:200'],
            'items.*.gift_items.*.variant'=> ['nullable', 'string', 'max:255'],
            'items.*.gift_items.*.qty'    => ['nullable', 'integer', 'min:1'],
        ]);

        $updatedCount = 0;
        DB::transaction(function () use ($validated, &$updatedCount) {
            foreach ($validated['items'] as $item) {
                $orderNumber = strtoupper(trim((string) $item['order_number']));
                $rawGiftList = is_array($item['gift_items'] ?? null) && count($item['gift_items']) > 0
                    ? $item['gift_items']
                    : [[
                        'name'    => $item['gift_name'] ?? 'VIRGO',
                        'sku'     => $item['gift_sku'] ?? '',
                        'variant' => $item['gift_variant'] ?? '',
                        'qty'     => 1,
                    ]];

                $normalizedGifts = [];
                foreach ($rawGiftList as $g) {
                    $gName = trim((string) ($g['name'] ?? 'VIRGO')) ?: 'VIRGO';
                    $gSku = trim((string) ($g['sku'] ?? ''));
                    $gVariant = trim((string) ($g['variant'] ?? $gName)) ?: $gName;
                    $normalizedGifts[] = [
                        'name'    => $gName,
                        'sku'     => $gSku,
                        'variant' => $gVariant,
                        'qty'     => max(1, (int) ($g['qty'] ?? 1)),
                    ];
                }
                if (empty($normalizedGifts)) {
                    continue;
                }

                $first = $normalizedGifts[0];
                $updatePayload = [
                    'gift_enabled' => true,
                    'gift_name'    => mb_substr($first['name'], 0, 120),
                    'gift_sku'     => $first['sku'] !== '' ? mb_substr($first['sku'], 0, 150) : null,
                    'gift_variant' => mb_substr($first['variant'], 0, 200),
                ];
                if (Schema::hasColumn('cut_off_orders', 'gift_items')) {
                    $updatePayload['gift_items'] = json_encode($normalizedGifts);
                }

                $affected = CutOffOrder::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                    ->update($updatePayload);

                $updatedCount += $affected;
            }
        });

        if ($updatedCount > 0) {
            CutOffOrder::bumpCacheVersion();

            return back()->with('success', "Berhasil memperbarui detail Gift untuk {$updatedCount} pesanan.");
        }

        return back()->with('error', 'Tidak ada pesanan yang diperbarui.');
    }

    /**
     * Update data pesanan (solusi gudang, SKU pengganti, status, DPP).
     */
    public function update(Request $request, CutOffOrder $cutOffOrder): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $user = $request->user();
        $isSuperAdmin = $user && (
            $user->role?->name === 'Super Admin'
            || ($user->roles && $user->roles->contains('name', 'Super Admin'))
        );

        // Status Pesanan dan Ekspedisi dikunci (hanya sinkron dari marketplace / data awal, tidak bisa diubah lewat edit)
        $validated = $request->validate([
            'jl_number'                => ['nullable', 'string', 'max:100'],
            'info_gudang'              => ['nullable', 'string', 'max:100'],
            'sku_pengganti'            => ['nullable', 'string', 'max:150'],
            'variation_name'           => ['nullable', 'string', 'max:255'],
            'keterangan_solutif'       => ['nullable', 'string'],
            'dpp_number'               => ['nullable', 'string', 'max:100'],
            'marketplace_net_payout'   => ['nullable', 'numeric'],
            'recheck_qty'              => ['nullable', 'integer'],
            'est_net_income'           => ['nullable', 'numeric', 'min:0'],
            'est_net_override_reason'  => ['nullable', 'string', 'max:255'],
            'reset_est_net_to_formula' => ['nullable', 'boolean'],
        ]);

        $resetToFormula = ! empty($validated['reset_est_net_to_formula']);
        $overrideReason = $validated['est_net_override_reason'] ?? null;
        $incomingEstNet = array_key_exists('est_net_income', $validated) && $validated['est_net_income'] !== null && $validated['est_net_income'] !== ''
            ? round((float) $validated['est_net_income'], 2)
            : null;
        unset($validated['est_net_income'], $validated['est_net_override_reason'], $validated['reset_est_net_to_formula']);

        if (array_key_exists('jl_number', $validated)) {
            $jlTrimmed = trim((string) ($validated['jl_number'] ?? ''));
            $validated['jl_number'] = $jlTrimmed !== '' ? $jlTrimmed : null;
        }

        $isOrderCancelled = CutOffOrder::isCancelledStatus($cutOffOrder->order_status);

        if ($isSuperAdmin) {
            if ($resetToFormula) {
                $restored = CutOffOrder::restoreFormulaBreakdown(
                    is_array($cutOffOrder->financial_breakdown) ? $cutOffOrder->financial_breakdown : null,
                    (float) ($cutOffOrder->est_net_income ?? 0)
                );
                $validated['est_net_income'] = $isOrderCancelled ? 0.0 : $restored['est_net_income'];
                $validated['marketplace_net_payout'] = $validated['est_net_income'];
                if (Schema::hasColumn('cut_off_orders', 'financial_breakdown')) {
                    $validated['financial_breakdown'] = $restored['financial_breakdown'];
                }
            } elseif ($incomingEstNet !== null) {
                $currentEstNet = round((float) ($cutOffOrder->est_net_income ?? 0), 2);
                $existingReason = is_array($cutOffOrder->financial_breakdown)
                    ? (string) ($cutOffOrder->financial_breakdown['manual_override_reason'] ?? '')
                    : '';
                $reasonChanged = trim((string) ($overrideReason ?? '')) !== $existingReason;
                $valueChanged = abs($incomingEstNet - $currentEstNet) >= 0.01;

                if ($valueChanged || ($cutOffOrder->hasManualEstNetOverride() && $reasonChanged)) {
                    if ($isOrderCancelled) {
                        return back()->with('error', 'Pesanan yang dibatalkan tidak dapat diubah Est. Bersih-nya (tetap Rp 0).');
                    }
                    $validated['est_net_income'] = $incomingEstNet;
                    $validated['marketplace_net_payout'] = $incomingEstNet;
                    if (Schema::hasColumn('cut_off_orders', 'financial_breakdown')) {
                        $validated['financial_breakdown'] = CutOffOrder::buildManualEstNetBreakdown(
                            is_array($cutOffOrder->financial_breakdown) ? $cutOffOrder->financial_breakdown : null,
                            $currentEstNet,
                            $incomingEstNet,
                            $overrideReason
                        );
                    }
                }
            }
        }

        $cutOffOrder->update($validated);

        return back()->with('success', $resetToFormula && $isSuperAdmin
            ? "Est. Bersih pesanan #{$cutOffOrder->order_number} berhasil dikembalikan ke rumus."
            : "Pesanan #{$cutOffOrder->order_number} berhasil diperbarui.");
    }

    /**
     * Tandai atau perbarui review manajemen (Direktur) pada pesanan Cut Off.
     */
    public function review(Request $request, CutOffOrder $cutOffOrder): RedirectResponse
    {
        $this->ensureManagementReviewReady();

        $user = $request->user();
        if (! $this->canFlagManagementReview($user)) {
            abort(403, 'Hanya Direktur atau Super Admin yang dapat memberi tanda review manajemen.');
        }

        $allowedFlags = array_keys(CutOffOrder::MANAGEMENT_FLAGS);
        $validated = $request->validate([
            'management_flag' => ['nullable', 'string', \Illuminate\Validation\Rule::in($allowedFlags)],
            'management_note' => ['nullable', 'string', 'max:500'],
        ]);

        $flag = trim((string) ($validated['management_flag'] ?? ''));
        $note = trim((string) ($validated['management_note'] ?? ''));

        if ($flag === '') {
            $cutOffOrder->update([
                'management_flag'             => null,
                'management_note'             => null,
                'management_reviewed_by'      => null,
                'management_reviewed_by_name' => null,
                'management_reviewed_at'      => null,
                'management_resolved_at'      => null,
                'management_resolved_by_name' => null,
                'management_resolved_note'    => null,
            ]);

            return back()->with('success', "Tanda review pada pesanan #{$cutOffOrder->order_number} dihapus.");
        }

        $cutOffOrder->update([
            'management_flag'             => $flag,
            'management_note'             => $note !== '' ? $note : null,
            'management_reviewed_by'      => $user?->id,
            'management_reviewed_by_name' => $user?->name ?? 'Direktur',
            'management_reviewed_at'      => now('Asia/Jakarta'),
            'management_resolved_at'      => null,
            'management_resolved_by_name' => null,
            'management_resolved_note'    => null,
        ]);

        $label = CutOffOrder::MANAGEMENT_FLAGS[$flag] ?? $flag;

        return back()->with('success', "Pesanan #{$cutOffOrder->order_number} ditandai: {$label}.");
    }

    /**
     * Tandai review manajemen sudah ditindaklanjuti beserta tanggapan PIC / Super Admin.
     */
    public function resolveReview(Request $request, CutOffOrder $cutOffOrder): RedirectResponse
    {
        $this->ensureManagementReviewReady();

        $user = $request->user();
        if (! $this->canResolveManagementReview($user)) {
            abort(403, 'Hanya PIC atau Super Admin yang dapat menandai tindak lanjut review.');
        }

        if (empty($cutOffOrder->management_flag)) {
            return back()->with('error', "Pesanan #{$cutOffOrder->order_number} tidak memiliki tanda review aktif.");
        }

        $validated = $request->validate([
            'resolved'        => ['nullable', 'boolean'],
            'resolution_note' => ['nullable', 'string', 'max:500'],
        ]);

        $resolved = array_key_exists('resolved', $validated) ? (bool) $validated['resolved'] : true;
        $resolutionNote = trim((string) ($validated['resolution_note'] ?? ''));

        $cutOffOrder->update([
            'management_resolved_at'      => $resolved ? now('Asia/Jakarta') : null,
            'management_resolved_by_name' => $resolved ? ($user?->name ?? 'PIC') : null,
            'management_resolved_note'    => $resolved && $resolutionNote !== '' ? $resolutionNote : null,
        ]);

        $msg = $resolved
            ? "Tanggapan review pesanan #{$cutOffOrder->order_number} tersimpan."
            : "Status tindak lanjut pesanan #{$cutOffOrder->order_number} dibuka kembali.";

        return back()->with('success', $msg);
    }

    /**
     * Hapus data pesanan (soft delete).
     */
    public function destroy(Request $request, CutOffOrder $cutOffOrder): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $cutOffOrder->delete();

        return back()->with('success', "Pesanan #{$cutOffOrder->order_number} berhasil dihapus.");
    }

    /**
     * Webhook penerima data dari Google Apps Script.
     * Otomatis Insert jika baru, atau Update kolom yang diedit di spreadsheet.
     */
    private function verifyExternalSyncToken(Request $request): bool
    {
        $expected = trim((string) config('services.cron.sync_token'));
        if ($expected === '') {
            return false;
        }

        $provided = trim((string) (
            $request->input('secret_token')
            ?? $request->input('token')
            ?? $request->query('token')
            ?? $request->header('X-Sync-Token')
            ?? $request->header('X-Cron-Token')
            ?? ''
        ));

        return $provided !== '' && hash_equals($expected, $provided);
    }

    public function syncFromSheet(Request $request): \Illuminate\Http\JsonResponse
    {
        if (! $this->verifyExternalSyncToken($request)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Token keamanan tidak valid atau belum disertakan.',
            ], 403);
        }

        $items = $request->input('rows');
        if (empty($items)) {
            // Jika dikirim satu baris langsung
            $single = $request->except(['secret_token', 'token']);
            if (!empty($single['order_number'])) {
                $items = [$single];
            }
        }

        if (empty($items)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Tidak ada data pesanan yang valid.',
            ], 422);
        }

        \App\Models\SheetChangeApproval::ensureTable();

        $colFieldMap = [
            'B' => ['field' => 'info_gudang', 'label' => 'Info Gudang (OOS)'],
            'C' => ['field' => 'order_date', 'label' => 'Tanggal'],
            'E' => ['field' => 'channel', 'label' => 'Toko'],
            'F' => ['field' => 'order_number', 'label' => 'No. Pesanan'],
            'G' => ['field' => 'jl_number', 'label' => 'No. JL'],
            'H' => ['field' => 'order_status', 'label' => 'Status Pesanan'],
            'I' => ['field' => 'sheet_dpp', 'label' => 'Sheet DPP'],
            'J' => ['field' => 'dpp_number', 'label' => 'No. DPP'],
            'L' => ['field' => 'product_name', 'label' => 'Nama Barang'],
            'M' => ['field' => 'sku_utama', 'label' => 'SKU Utama'],
            'N' => ['field' => 'sku_pengganti', 'label' => 'SKU Pengganti'],
            'O' => ['field' => 'qty', 'label' => 'Qty'],
            'P' => ['field' => 'recheck_qty', 'label' => 'Recheck Qty'],
            'Q' => ['field' => 'package_count', 'label' => 'Paket / Resi'],
            'R' => ['field' => 'buyer_username', 'label' => 'Username Pembeli'],
            'S' => ['field' => 'est_net_income', 'label' => 'Est Bersih'],
            'T' => ['field' => 'shipping_courier', 'label' => 'Pengiriman'],
        ];
        $fieldColMap = [];
        foreach ($colFieldMap as $colLetter => $meta) {
            $fieldColMap[$meta['field']] = ['col' => $colLetter, 'label' => $meta['label']];
        }

        $queued = 0;
        $todayWib = now('Asia/Jakarta')->toDateString();

        foreach ($items as $r) {
            if (empty($r['order_number'])) {
                continue;
            }

            $orderNumber = trim((string) $r['order_number']);
            $channel = trim((string) ($r['channel'] ?? ''));

            if (self::isCorruptedOrderRow($orderNumber, $channel)) {
                continue;
            }

            $editedCol = strtoupper(trim((string) ($r['edited_col'] ?? '')));
            if ($editedCol !== '' && ($editedCol < 'B' || $editedCol > 'T' || strlen($editedCol) > 1)) {
                continue;
            }

            $rawDateStr = !empty($r['order_date']) ? trim((string) $r['order_date']) : $todayWib;
            if (str_contains($rawDateStr, 'T')) {
                $rawDateStr = explode('T', $rawDateStr)[0];
            }

            $orderDate = $todayWib;
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDateStr)) {
                $orderDate = substr($rawDateStr, 0, 10);
            } elseif (preg_match('/^(\d{2})-(\d{2})-(\d{2})$/', $rawDateStr, $m)) {
                $orderDate = "20{$m[3]}-{$m[2]}-{$m[1]}";
            } elseif (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $rawDateStr, $m)) {
                $orderDate = "{$m[3]}-{$m[2]}-{$m[1]}";
            }

            $existing = CutOffOrder::query()
                ->whereRaw('UPPER(TRIM(order_number)) = ?', [strtoupper($orderNumber)])
                ->first();

            $incomingEstNet = array_key_exists('est_net_income', $r) || array_key_exists('est_bersih', $r)
                ? self::parseCleanNumber($r['est_net_income'] ?? $r['est_bersih'] ?? null)
                : null;
            $incomingNetPayout = array_key_exists('marketplace_net_payout', $r)
                ? self::parseCleanNumber($r['marketplace_net_payout'])
                : $incomingEstNet;

            $normalized = [
                'order_number'           => $orderNumber,
                'order_date'             => $orderDate,
                'channel'                => $channel !== '' ? $channel : 'MANUAL',
                'jl_number'              => isset($r['jl_number']) && trim((string) $r['jl_number']) !== '' ? trim((string) $r['jl_number']) : null,
                'buyer_username'         => isset($r['buyer_username']) && trim((string) $r['buyer_username']) !== '' ? trim((string) $r['buyer_username']) : null,
                'shipping_courier'       => isset($r['shipping_courier']) && trim((string) $r['shipping_courier']) !== '' ? trim((string) $r['shipping_courier']) : null,
                'sku_utama'              => isset($r['sku_utama']) && trim((string) $r['sku_utama']) !== '' ? trim((string) $r['sku_utama']) : null,
                'sku_pengganti'          => isset($r['sku_pengganti']) && trim((string) $r['sku_pengganti']) !== '' ? trim((string) $r['sku_pengganti']) : null,
                'product_name'           => isset($r['product_name']) && trim((string) $r['product_name']) !== '' ? trim((string) $r['product_name']) : null,
                'variation_name'         => isset($r['variation_name']) && trim((string) $r['variation_name']) !== '' ? trim((string) $r['variation_name']) : null,
                'qty'                    => isset($r['qty']) && (int) $r['qty'] > 0 ? (int) $r['qty'] : 1,
                'recheck_qty'            => isset($r['recheck_qty']) && $r['recheck_qty'] !== '' && $r['recheck_qty'] !== null ? (int) $r['recheck_qty'] : null,
                'package_count'          => isset($r['package_count']) && trim((string) $r['package_count']) !== '' ? trim((string) $r['package_count']) : null,
                'info_gudang'            => isset($r['info_gudang']) && trim((string) $r['info_gudang']) !== '' ? trim((string) $r['info_gudang']) : null,
                'order_status'           => isset($r['order_status']) && trim((string) $r['order_status']) !== '' ? trim((string) $r['order_status']) : null,
                'keterangan_solutif'     => isset($r['keterangan_solutif']) && trim((string) $r['keterangan_solutif']) !== '' ? trim((string) $r['keterangan_solutif']) : null,
                'est_net_income'         => $incomingEstNet ?? 0,
                'marketplace_net_payout' => $incomingNetPayout ?? 0,
                'sheet_dpp'              => isset($r['sheet_dpp']) && trim((string) $r['sheet_dpp']) !== '' ? trim((string) $r['sheet_dpp']) : null,
                'dpp_number'             => isset($r['dpp_number']) && trim((string) $r['dpp_number']) !== '' ? trim((string) $r['dpp_number']) : null,
            ];

            $actionType = $existing ? 'update' : 'create';
            $diffs = [];
            $updatePayload = [];

            if ($existing) {
                if ($editedCol !== '' && isset($colFieldMap[$editedCol])) {
                    $targetField = $colFieldMap[$editedCol]['field'];
                    if ($targetField === 'order_date' || $targetField === 'order_number') {
                        continue;
                    }
                    $newVal = $normalized[$targetField] ?? null;
                    $oldVal = $existing->{$targetField} ?? null;
                    $oldStr = is_numeric($oldVal) && $targetField === 'est_net_income' ? (string) ((float) $oldVal) : trim((string) ($oldVal ?? ''));
                    $newStr = is_numeric($newVal) && $targetField === 'est_net_income' ? (string) ((float) $newVal) : trim((string) ($newVal ?? ''));
                    if ($oldStr === $newStr) {
                        $existingPending = \App\Models\SheetChangeApproval::query()
                            ->whereRaw('UPPER(TRIM(order_number)) = ?', [strtoupper($orderNumber)])
                            ->where('status', 'pending')
                            ->where('action_type', 'update')
                            ->first();
                        if ($existingPending) {
                            $pPayload = is_array($existingPending->payload) ? $existingPending->payload : [];
                            $pDiff = is_array($existingPending->diff) ? $existingPending->diff : [];
                            unset($pPayload[$targetField], $pDiff[$targetField]);
                            if (empty($pDiff)) {
                                $existingPending->delete();
                            } else {
                                $cols = array_values(array_filter(
                                    explode(',', (string) ($existingPending->edited_column ?? '')),
                                    fn ($c) => $c !== '' && $c !== $editedCol
                                ));
                                $existingPending->update([
                                    'edited_column' => !empty($cols) ? implode(',', $cols) : 'B-T',
                                    'payload'       => $pPayload,
                                    'diff'          => $pDiff,
                                ]);
                            }
                        }
                        continue;
                    }
                    $updatePayload[$targetField] = $newVal;
                    $diffs[$targetField] = [
                        'field' => $targetField,
                        'label' => $colFieldMap[$editedCol]['label'],
                        'col'   => $editedCol,
                        'old'   => $oldVal,
                        'new'   => $newVal,
                    ];
                } else {
                    if ($editedCol !== '' && !isset($colFieldMap[$editedCol])) {
                        continue;
                    }
                    $checkFields = [
                        'info_gudang', 'sku_pengganti', 'jl_number', 'order_status',
                        'sheet_dpp', 'dpp_number', 'shipping_courier', 'buyer_username',
                    ];
                    foreach ($checkFields as $field) {
                        $newVal = $normalized[$field] ?? null;
                        if ($newVal === null || trim((string) $newVal) === '') {
                            continue;
                        }
                        $oldVal = $existing->{$field} ?? null;
                        if (trim((string) ($oldVal ?? '')) !== trim((string) $newVal)) {
                            $updatePayload[$field] = $newVal;
                            $meta = $fieldColMap[$field] ?? ['col' => '?', 'label' => $field];
                            $diffs[$field] = [
                                'field' => $field,
                                'label' => $meta['label'],
                                'col'   => $meta['col'],
                                'old'   => $oldVal,
                                'new'   => $newVal,
                            ];
                        }
                    }
                }

                if (empty($diffs)) {
                    continue;
                }
            } else {
                $updatePayload = $normalized;
                foreach (['channel', 'jl_number', 'info_gudang', 'sku_utama', 'sku_pengganti', 'product_name', 'qty', 'buyer_username', 'est_net_income', 'shipping_courier'] as $field) {
                    $val = $normalized[$field] ?? null;
                    if ($val !== null && $val !== '' && $val !== 0) {
                        $meta = $fieldColMap[$field] ?? ['col' => '?', 'label' => $field];
                        $diffs[$field] = [
                            'field' => $field,
                            'label' => $meta['label'],
                            'col'   => $meta['col'],
                            'old'   => null,
                            'new'   => $val,
                        ];
                    }
                }
            }

            $pending = \App\Models\SheetChangeApproval::query()
                ->whereRaw('UPPER(TRIM(order_number)) = ?', [strtoupper($orderNumber)])
                ->where('status', 'pending')
                ->where('action_type', $actionType)
                ->first();

            if ($pending) {
                $mergedPayload = array_merge($pending->payload ?? [], $updatePayload);
                $mergedDiff = array_merge($pending->diff ?? [], $diffs);
                $cols = array_values(array_unique(array_filter(array_merge(
                    explode(',', (string) ($pending->edited_column ?? '')),
                    $editedCol !== '' ? [$editedCol] : []
                ))));
                $pending->update([
                    'channel'       => $existing ? $existing->channel : ($normalized['channel'] ?? $pending->channel),
                    'edited_column' => !empty($cols) ? implode(',', $cols) : $pending->edited_column,
                    'payload'       => $mergedPayload,
                    'diff'          => $mergedDiff,
                ]);
            } else {
                \App\Models\SheetChangeApproval::create([
                    'cut_off_order_id' => $existing?->id,
                    'order_number'     => $orderNumber,
                    'channel'          => $existing ? $existing->channel : $normalized['channel'],
                    'order_date'       => $orderDate,
                    'action_type'      => $actionType,
                    'edited_column'    => $editedCol !== '' ? $editedCol : 'B-T',
                    'source'           => (string) ($r['source'] ?? 'manual_edit'),
                    'payload'          => $updatePayload,
                    'diff'             => $diffs,
                    'status'           => 'pending',
                ]);
            }

            $queued++;
        }

        return response()->json([
            'status'  => 'success',
            'message' => "Terdeteksi {$queued} perubahan dari Google Sheets dan masuk ke antrean Approval Super Admin.",
            'synced'  => $queued,
            'queued'  => $queued,
        ]);
    }

    /**
     * Sinkronisasi pesanan Sampel Gratis Shopee Affiliate (SH_KOL) dari Ekstensi Chrome Seller Center.
     * Menerima array item mentah dari /api/v3/affiliateplatform/free_sample/order_list.
     */
    public function syncShopeeAffiliateFromExtension(Request $request): JsonResponse
    {
        if (! $this->verifyExternalSyncToken($request)) {
            return response()->json(['status' => 'error', 'message' => 'Token keamanan tidak valid.'], 403);
        }

        $ordersInput = $request->input('orders');
        if (! is_array($ordersInput) || empty($ordersInput)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Tidak ada data sampel KOL yang dikirim.',
            ], 422);
        }

        // Preload SKU dari katalog shopee_products agar zero N+1 query
        $itemIds = [];
        foreach ($ordersInput as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $detail = is_array($entry['order_detail'] ?? null) ? $entry['order_detail'] : $entry;
            $itemDetails = is_array($detail['item_details'] ?? null) ? $detail['item_details'] : [];
            foreach ($itemDetails as $it) {
                if (! empty($it['item_id'])) {
                    $itemIds[] = (int) $it['item_id'];
                }
            }
        }
        $itemIds = array_values(array_unique($itemIds));

        $skuByVariant = [];
        $skuByItem = [];
        if (! empty($itemIds) && Schema::hasTable('shopee_products')) {
            $products = ShopeeProduct::query()
                ->whereIn('item_id', $itemIds)
                ->whereNotNull('sku')
                ->where('sku', '!=', '')
                ->get(['item_id', 'model_id', 'sku']);

            foreach ($products as $prod) {
                $skuVal = trim((string) $prod->sku);
                if ($skuVal === '') {
                    continue;
                }
                $skuByVariant[$prod->item_id . '_' . $prod->model_id] = $skuVal;
                if (! isset($skuByItem[$prod->item_id])) {
                    $skuByItem[$prod->item_id] = $skuVal;
                }
            }
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($ordersInput as $entry) {
            if (! is_array($entry)) {
                $skipped++;
                continue;
            }

            $detail = is_array($entry['order_detail'] ?? null) ? $entry['order_detail'] : $entry;
            $aff    = is_array($entry['affiliate_info'] ?? null) ? $entry['affiliate_info'] : [];
            $extra  = is_array($entry['order_extra_info'] ?? null) ? $entry['order_extra_info'] : [];
            $log    = is_array($detail['logistics_info'] ?? null) ? $detail['logistics_info'] : [];

            $logisticsOrderId = trim((string) ($log['logistics_order_id'] ?? $entry['logistics_order_id'] ?? ''));
            if ($logisticsOrderId === '' || ! str_starts_with($logisticsOrderId, '2-')) {
                $skipped++;
                continue;
            }

            $rawStatus = (int) ($detail['order_status'] ?? $entry['order_status'] ?? 0);
            $statusText = match ($rawStatus) {
                3       => 'Diproses',
                4       => 'Dikirim',
                5, 6    => 'Selesai',
                7, 8, 9 => 'Batal',
                default => null,
            };

            if ($statusText === null) {
                $skipped++;
                continue;
            }

            $itemDetails = is_array($detail['item_details'] ?? null) ? $detail['item_details'] : [];
            $firstItem   = is_array($itemDetails[0] ?? null) ? $itemDetails[0] : [];

            $totalQty = 0;
            foreach ($itemDetails as $it) {
                $totalQty += max(1, (int) ($it['quantity'] ?? 1));
            }
            if ($totalQty <= 0) {
                $totalQty = 1;
            }

            $itemId  = (int) ($firstItem['item_id'] ?? 0);
            $modelId = (int) ($firstItem['model_id'] ?? 0);
            $sku     = $skuByVariant[$itemId . '_' . $modelId] ?? $skuByItem[$itemId] ?? null;

            $variationName = ! empty($firstItem['model_name']) ? trim((string) $firstItem['model_name']) : null;
            if (count($itemDetails) > 1 && $variationName) {
                $variationName .= ' (+' . (count($itemDetails) - 1) . ' item)';
            }
            $productName = ! empty($firstItem['item_name']) ? trim((string) $firstItem['item_name']) : 'Produk Shopee KOL';
            $courier     = ! empty($log['shipping_provider_name']) ? trim((string) $log['shipping_provider_name']) : 'SPX Express';

            $username = trim((string) (
                $aff['shopee_username']
                ?? $aff['username']
                ?? $aff['display_name']
                ?? $entry['buyer_username']
                ?? ''
            ));
            if ($username === '') {
                $username = null;
            }

            $reqTs  = (int) ($extra['request_time'] ?? 0);
            $appTs  = (int) ($extra['approved_time'] ?? 0);
            $shipTs = (int) ($extra['shipped_time'] ?? 0);

            $orderDate = $reqTs > 0
                ? \Carbon\Carbon::createFromTimestamp($reqTs, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                : now('Asia/Jakarta')->format('Y-m-d H:i:s');

            $procTs = $appTs > 0 ? $appTs : ($shipTs > 0 ? $shipTs : $reqTs);
            $processedAt = $procTs > 0
                ? \Carbon\Carbon::createFromTimestamp($procTs, 'Asia/Jakarta')->format('Y-m-d H:i:s')
                : now('Asia/Jakarta')->format('Y-m-d H:i:s');

            $existing = CutOffOrder::withTrashed()
                ->where('order_number', $logisticsOrderId)
                ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('id', 'asc')
                ->first();

            if ($existing) {
                if ($existing->trashed()) {
                    if ($statusText === 'Batal' && $existing->processed_at === null) {
                        $skipped++;
                        continue;
                    }
                    $existing->restore();
                }

                $updates = [
                    'channel'                => 'SH_KOL',
                    'order_status'           => $statusText,
                    'shipping_courier'       => $courier,
                    'product_name'           => $productName,
                    'variation_name'         => $variationName ?? $existing->variation_name,
                    'qty'                    => $totalQty,
                    'package_count'          => '1',
                    'est_net_income'         => 0,
                    'marketplace_net_payout' => 0,
                ];

                if ($sku !== null) {
                    $updates['sku_utama'] = $sku;
                }
                if ($username !== null && empty($existing->buyer_username)) {
                    $updates['buyer_username'] = $username;
                }
                if ($existing->processed_at === null) {
                    $updates['processed_at'] = $processedAt;
                }

                $existing->update($updates);
                $updated++;
            } else {
                if ($statusText === 'Batal') {
                    $skipped++;
                    continue;
                }

                CutOffOrder::create([
                    'order_number'           => $logisticsOrderId,
                    'order_date'             => $orderDate,
                    'processed_at'           => $processedAt,
                    'channel'                => 'SH_KOL',
                    'buyer_username'         => $username,
                    'shipping_courier'       => $courier,
                    'sku_utama'              => $sku,
                    'product_name'           => $productName,
                    'variation_name'         => $variationName,
                    'qty'                    => $totalQty,
                    'package_count'          => '1',
                    'order_status'           => $statusText,
                    'est_net_income'         => 0,
                    'marketplace_net_payout' => 0,
                ]);
                $created++;
            }
        }

        if ($created > 0 || $updated > 0) {
            CutOffOrder::bumpCacheVersion();
        }

        return response()->json([
            'status'  => 'success',
            'message' => "Sinkronisasi Shopee KOL selesai: {$created} baru, {$updated} diperbarui.",
            'synced'  => $created + $updated,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Export data pesanan hari ini / tanggal tertentu dalam format terstruktur
     * khusus untuk Google Sheets (CUT OFF 2026).
     * Memuat 11 kolom: TGL, NO, TOKO, NO.PESANAN, NAMA BARANG, SKU UTAMA, QTY, PAKET/RESI, USERPEMBELI, EST BERSIH, PENGIRIMAN.
     * Mengelompokkan SH duluan, 1 baris kosong jeda, lalu TT.
     */
    public function exportForSheet(Request $request): JsonResponse
    {
        if (! $this->verifyExternalSyncToken($request)) {
            return response()->json(['status' => 'error', 'message' => 'Token keamanan tidak valid atau belum disertakan.'], 403);
        }

        $dateInput = $request->query('date', now('Asia/Jakarta')->toDateString());
        $sortOrder = strtolower($request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        // Ambil semua pesanan pada tanggal tersebut (berdasarkan tanggal diproses)
        $orders = CutOffOrder::query()
            ->onlyProcessed()
            ->whereDate(\Illuminate\Support\Facades\DB::raw('COALESCE(processed_at, order_date)'), $dateInput)
            ->whereNull('deleted_at')
            ->orderByRaw('COALESCE(processed_at, order_date) ' . $sortOrder)
            ->orderBy('id', $sortOrder)
            ->get();

        // Hanya ekspor pesanan Shopee (SH, SH_KOL) & TikTok (TT, TT_KOL) aktif (bukan retur/nyasar)
        $resolveExportChannel = static function (CutOffOrder $o): ?string {
            $ch = strtoupper(trim((string) $o->channel));
            if ($ch === 'SH_KAL') {
                $ch = 'SH_KOL';
            }
            if (! in_array($ch, ['SH', 'SH_KOL', 'TT', 'TT_KOL'], true)) {
                return null;
            }
            $orderNo = trim((string) $o->order_number);
            if ($orderNo === '' || preg_match('/^JL[\/\-_]/i', $orderNo) === 1) {
                return null;
            }
            $status = mb_strtolower(trim((string) ($o->order_status ?? '')));
            if ($status !== '' && (str_contains($status, 'retur') || str_contains($status, 'return'))) {
                return null;
            }

            return $ch;
        };

        $validSheetOrders = $orders->filter(static fn (CutOffOrder $o): bool => $resolveExportChannel($o) !== null)->values();
        $shOrders    = $validSheetOrders->filter(static fn (CutOffOrder $o): bool => $resolveExportChannel($o) === 'SH')->values();
        $shKolOrders = $validSheetOrders->filter(static fn (CutOffOrder $o): bool => $resolveExportChannel($o) === 'SH_KOL')->values();
        $ttOrders    = $validSheetOrders->filter(static fn (CutOffOrder $o): bool => $resolveExportChannel($o) === 'TT')->values();
        $ttKolOrders = $validSheetOrders->filter(static fn (CutOffOrder $o): bool => $resolveExportChannel($o) === 'TT_KOL')->values();

        $formattedDate = \Carbon\Carbon::parse($dateInput)->format('d-m-y');
        $rows = [];
        $no = 1;

        $resolveSheetPackageCount = static function (CutOffOrder $order): string {
            $rawPkg = trim((string) ($order->package_count ?? ''));
            if (preg_match('/^\d{1,2}$/', $rawPkg) === 1 && (int) $rawPkg >= 1) {
                return (string) (int) $rawPkg;
            }

            return '1';
        };

        $expandOrderRows = function (CutOffOrder $order, string $tokoLabel) use ($formattedDate, &$no, $resolveSheetPackageCount): array {
            $isCancelled = CutOffOrder::isCancelledStatus($order->order_status ?? null);
            $statusText = $isCancelled ? 'Batal' : trim((string) ($order->order_status ?? ''));

            $breakdownItems = is_array($order->financial_breakdown)
                ? ($order->financial_breakdown['items'] ?? null)
                : null;

            $hasGift = ! $isCancelled && (bool) ($order->gift_enabled ?? false);
            $resultRows = [];

            if (is_array($breakdownItems) && count($breakdownItems) > 1) {
                $itemTotal = count($breakdownItems) + ($hasGift ? 1 : 0);
                foreach (array_values($breakdownItems) as $idx => $item) {
                    $itemArr = is_array($item) ? $item : [];
                    $itemSku = trim((string) ($itemArr['sku'] ?? ''));
                    if ($itemSku === '' || $itemSku === '-') {
                        $itemSku = trim((string) ($order->sku_utama ?? ''));
                    }
                    $itemProductName = trim((string) ($itemArr['name'] ?? ''));
                    if ($itemProductName === '') {
                        $itemProductName = (string) ($order->product_name ?? '');
                    }

                    $resultRows[] = [
                        'tgl'                => $formattedDate,
                        'no'                 => $no++,
                        'toko'               => $tokoLabel,
                        'no_pesanan'         => (string) $order->order_number,
                        'jl_number'          => (string) ($order->jl_number ?? ''),
                        'nama_barang'        => $this->resolveExportVarian($order, $itemArr, true),
                        'raw_product_name'   => $itemProductName,
                        'sku_utama'          => $itemSku,
                        'sku_pengganti'      => trim((string) ($order->sku_pengganti ?? '')),
                        'info_gudang'        => trim((string) ($order->info_gudang ?? '')),
                        'keterangan_solutif' => trim((string) ($order->keterangan_solutif ?? '')),
                        'qty'                => max(1, (int) ($itemArr['qty'] ?? 1)),
                        'paket_resi'         => $idx === 0 ? '1' : '0',
                        'userpembeli'        => (string) ($order->buyer_username ?? ''),
                        'est_bersih'         => (float) ($itemArr['est_net_income'] ?? 0),
                        'pengiriman'         => (string) ($order->shipping_courier ?? ''),
                        'order_status'       => $statusText,
                        'is_cancelled'       => $isCancelled,
                        'is_gift'            => false,
                        'is_multi_item'      => true,
                        'item_index'         => $idx + 1,
                        'item_total'         => $itemTotal,
                        'is_separator'       => false,
                    ];
                }
            } else {
                $singleItem = (is_array($breakdownItems) && count($breakdownItems) === 1)
                    ? reset($breakdownItems)
                    : null;

                $resultRows[] = [
                    'tgl'                => $formattedDate,
                    'no'                 => $no++,
                    'toko'               => $tokoLabel,
                    'no_pesanan'         => (string) $order->order_number,
                    'jl_number'          => (string) ($order->jl_number ?? ''),
                    'nama_barang'        => $this->resolveExportVarian($order, is_array($singleItem) ? $singleItem : null),
                    'raw_product_name'   => (string) ($order->product_name ?? ''),
                    'sku_utama'          => $this->resolveExportSku($order),
                    'sku_pengganti'      => trim((string) ($order->sku_pengganti ?? '')),
                    'info_gudang'        => trim((string) ($order->info_gudang ?? '')),
                    'keterangan_solutif' => trim((string) ($order->keterangan_solutif ?? '')),
                    'qty'                => (int) ($order->qty ?? 1),
                    'paket_resi'         => $resolveSheetPackageCount($order),
                    'userpembeli'        => (string) ($order->buyer_username ?? ''),
                    'est_bersih'         => (float) ($order->est_net_income ?? 0),
                    'pengiriman'         => (string) ($order->shipping_courier ?? ''),
                    'order_status'       => $statusText,
                    'is_cancelled'       => $isCancelled,
                    'is_gift'            => false,
                    'is_multi_item'      => $hasGift,
                    'item_index'         => 1,
                    'item_total'         => $hasGift ? 2 : 1,
                    'is_separator'       => false,
                ];
            }

            if ($hasGift) {
                $giftList = $order->resolvedGiftItems();
                $totalWithGifts = count($resultRows) + count($giftList);
                foreach ($resultRows as &$mainRowRef) {
                    $mainRowRef['item_total'] = $totalWithGifts;
                }
                unset($mainRowRef);

                foreach ($giftList as $gItem) {
                    $giftName = trim((string) ($gItem['name'] ?: 'VIRGO'));
                    $giftVariant = trim((string) ($gItem['variant'] ?: $giftName));
                    $giftSku = trim((string) ($gItem['sku'] ?: $giftName));
                    $giftQty = max(1, (int) ($gItem['qty'] ?? 1));
                    if (
                        strcasecmp($giftVariant, $giftName) !== 0
                        && (preg_match('/_\d{5,}/', $giftVariant) || strcasecmp($giftSku, $giftName) === 0)
                        && ! preg_match('/_\d{5,}/', $giftSku)
                    ) {
                        $giftSku = $giftVariant;
                        $giftVariant = $giftName;
                    }
                    $resultRows[] = [
                        'tgl'                => $formattedDate,
                        'no'                 => $no++,
                        'toko'               => $tokoLabel,
                        'no_pesanan'         => (string) $order->order_number,
                        'jl_number'          => (string) ($order->gift_jl_number ?: ($order->jl_number ?? '')),
                        'nama_barang'        => $giftVariant,
                        'raw_product_name'   => $giftName,
                        'sku_utama'          => $giftSku,
                        'sku_pengganti'      => '',
                        'info_gudang'        => '',
                        'keterangan_solutif' => '',
                        'qty'                => $giftQty,
                        'paket_resi'         => '0',
                        'userpembeli'        => (string) ($order->buyer_username ?? ''),
                        'est_bersih'         => 0.0,
                        'pengiriman'         => (string) ($order->shipping_courier ?? ''),
                        'order_status'       => $statusText,
                        'is_cancelled'       => false,
                        'is_gift'            => true,
                        'is_multi_item'      => true,
                        'item_index'         => count($resultRows) + 1,
                        'item_total'         => $totalWithGifts,
                        'is_separator'       => false,
                    ];
                }
            }

            return $resultRows;
        };

        // 1. Blok Atas: SH lalu SH_KOL tepat di bawahnya
        foreach ($shOrders as $order) {
            foreach ($expandOrderRows($order, 'SH') as $r) {
                $rows[] = $r;
            }
        }
        foreach ($shKolOrders as $order) {
            foreach ($expandOrderRows($order, 'SH_KOL') as $r) {
                $rows[] = $r;
            }
        }

        $hasTopGroup = $shOrders->isNotEmpty() || $shKolOrders->isNotEmpty();
        $hasBottomGroup = $ttOrders->isNotEmpty() || $ttKolOrders->isNotEmpty();

        // 2. Baris Jeda Kosong antara blok Shopee (SH / SH_KOL) dan blok TikTok (TT / TT_KOL)
        if ($hasTopGroup && $hasBottomGroup) {
            $rows[] = [
                'tgl'              => '',
                'no'               => '',
                'toko'             => '',
                'no_pesanan'       => '',
                'jl_number'        => '',
                'nama_barang'      => '',
                'raw_product_name' => '',
                'sku_utama'        => '',
                'qty'              => '',
                'paket_resi'       => '',
                'userpembeli'      => '',
                'est_bersih'       => '',
                'pengiriman'       => '',
                'is_multi_item'    => false,
                'is_separator'     => true,
            ];
        }

        // 3. Blok Bawah: TT lalu TT_KOL tepat di bawahnya
        foreach ($ttOrders as $order) {
            foreach ($expandOrderRows($order, 'TT') as $r) {
                $rows[] = $r;
            }
        }
        foreach ($ttKolOrders as $order) {
            foreach ($expandOrderRows($order, 'TT_KOL') as $r) {
                $rows[] = $r;
            }
        }

        // Sertakan peta NO.PESANAN => NO JL untuk 25 hari terakhir agar koreksi JL historis ikut tersinkron ke Google Sheets
        $jlSince = \Carbon\Carbon::parse($dateInput, 'Asia/Jakarta')->subDays(25)->startOfDay()->format('Y-m-d H:i:s');
        $recentJlMap = CutOffOrder::query()
            ->whereNull('deleted_at')
            ->whereNotNull('jl_number')
            ->where('jl_number', '!=', '')
            ->where(function ($q) use ($jlSince) {
                $q->where('processed_at', '>=', $jlSince)
                  ->orWhere('order_date', '>=', $jlSince)
                  ->orWhere('updated_at', '>=', $jlSince);
            })
            ->pluck('jl_number', 'order_number')
            ->map(static fn ($v) => trim((string) $v))
            ->all();

        return response()->json([
            'status'         => 'success',
            'date'           => $dateInput,
            'date_formatted' => $formattedDate,
            'total_orders'   => $validSheetOrders->count(),
            'total_sh'       => $shOrders->count(),
            'total_sh_kol'   => $shKolOrders->count(),
            'total_tt'       => $ttOrders->count(),
            'total_tt_kol'   => $ttKolOrders->count(),
            'columns'        => [
                'TGL', 'NO', 'TOKO', 'NO.PESANAN', 'NAMA BARANG',
                'SKU UTAMA', 'QTY', 'PAKET/RESI', 'USERPEMBELI',
                'EST BERSIH', 'PENGIRIMAN'
            ],
            'rows'           => $rows,
            'recent_jl_map'  => $recentJlMap,
        ]);
    }

    /**
     * Pastikan kolom processed_at sudah ada, ter-backfill, dan bebas timestamp penyelesaian pesanan lama (deploy FTP tanpa shell).
     */
    private function ensureProcessedAtColumnReady(): void
    {
        CutOffOrder::ensurePerformanceIndexesOnce();

        $schemaCacheKey = 'cut_off_processed_at_schema_v2';
        $cleanupCacheKey = 'cut_off_processed_at_cleanup_v3';
        $corruptedCleanupKey = 'cut_off_corrupted_rj_jl_cleanup_v5';
        $hasSchemaCache = false;
        $hasCleanupCache = false;
        $hasCorruptedCleanupCache = false;
        $store = null;

        if (! app()->runningUnitTests()) {
            try {
                $store = \Illuminate\Support\Facades\Cache::store('file');
                $hasSchemaCache = $store->get($schemaCacheKey) === true;
                $hasCleanupCache = $store->get($cleanupCacheKey) === true;
                $hasCorruptedCleanupCache = $store->get($corruptedCleanupKey) === true;
            } catch (\Throwable) {
                $store = null;
            }
        }

        if ($hasSchemaCache && $hasCleanupCache && $hasCorruptedCleanupCache) {
            return;
        }

        // Hindari penumpukan lock DB jika beberapa request masuk bersamaan setelah deploy
        $acquiredLock = true;
        if ($store !== null) {
            try {
                $acquiredLock = $store->add('cut_off_init_running_v4', true, 45);
            } catch (\Throwable) {
                $acquiredLock = true;
            }
        }

        if (! $acquiredLock) {
            return;
        }

        try {
            if (! $hasSchemaCache && ! Schema::hasColumn('cut_off_orders', 'processed_at')) {
                app(ShopeeSyncService::class)->ensureSchema();
            }

            $hasProcessedAt = Schema::hasColumn('cut_off_orders', 'processed_at');
            if ($hasProcessedAt && ! $hasCleanupCache && ! app()->runningUnitTests()) {
                $migrationAlreadyRan = Schema::hasTable('migrations')
                    && \Illuminate\Support\Facades\DB::table('migrations')
                        ->where('migration', '2026_11_12_000004_fix_historical_processed_at_on_cut_off_orders')
                        ->exists();

                if (! $migrationAlreadyRan) {
                    CutOffOrder::cleanupHistoricalProcessedAt();
                }
            }

            if (! $hasCorruptedCleanupCache && ! app()->runningUnitTests()) {
                self::softDeleteCorruptedImportRows();
            }

            if (! app()->runningUnitTests() && $hasProcessedAt && $store !== null) {
                try {
                    $store->put($schemaCacheKey, true, 86400);
                    $store->forever($cleanupCacheKey, true);
                    $store->forever($corruptedCleanupKey, true);
                } catch (\Throwable) {
                    // Abaikan error tulis cache file
                }
            }
        } finally {
            if ($store !== null) {
                try {
                    $store->forget('cut_off_init_running_v3');
                } catch (\Throwable) {
                    // Abaikan
                }
            }
        }
    }

    /**
     * Sanitasi dan parsing angka format desimal / ribuan Indonesia (misal: "134.299", "134,299", "Rp 134.299").
     */
    public static function parseCleanNumber(mixed $val): ?float
    {
        if ($val === null || $val === '') {
            return null;
        }
        if (is_numeric($val)) {
            return (float) $val;
        }
        $str = trim((string) $val);
        $str = str_ireplace(['rp', 'idr', ' '], '', $str);

        if (str_contains($str, '.') && str_contains($str, ',')) {
            if (strpos($str, '.') < strpos($str, ',')) {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            } else {
                $str = str_replace(',', '', $str);
            }
        } elseif (str_contains($str, '.')) {
            $parts = explode('.', $str);
            if (count($parts) > 1 && strlen(end($parts)) === 3) {
                $str = str_replace('.', '', $str);
            }
        } elseif (str_contains($str, ',')) {
            $parts = explode(',', $str);
            if (count($parts) > 1 && strlen(end($parts)) === 3) {
                $str = str_replace(',', '', $str);
            } else {
                $str = str_replace(',', '.', $str);
            }
        }

        $filtered = preg_replace('/[^0-9.-]/', '', $str);
        return is_numeric($filtered) ? (float) $filtered : null;
    }

    /**
     * Sinkronisasi ulang pesanan Shopee 7 hari terakhir beserta rincian escrow/voucher penjual (Super Admin only).
     */
    public function syncShopeeRecent(Request $request, ShopeeSyncService $shopeeService): RedirectResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && (
            (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) ||
            $user->role?->name === 'Super Admin' ||
            $user->roles->contains('name', 'Super Admin')
        );

        if (! $isSuperAdmin) {
            abort(403, 'Hanya Super Admin yang diizinkan menyinkronkan ulang pesanan Shopee.');
        }

        $accounts = ShopeeAccount::where('status', 'active')
            ->whereNotNull('access_token')
            ->get();

        if ($accounts->isEmpty()) {
            return redirect()->route('cut-off-orders.index')->with('error', 'Tidak ada akun Shopee aktif yang terhubung.');
        }

        $days = max(1, min(14, (int) $request->input('days', 7)));
        $timeTo = time();
        $timeFrom = $timeTo - ($days * 86400);

        $totalCreated = 0;
        $totalUpdated = 0;
        $errors = [];

        foreach ($accounts as $account) {
            try {
                $res = $shopeeService->syncOrdersToCutOff($account, $timeFrom, $timeTo);
                $totalCreated += (int) ($res['created'] ?? 0);
                $totalUpdated += (int) ($res['updated'] ?? 0);
            } catch (\Throwable $e) {
                $errors[] = ($account->shop_name ?? ('Toko #' . $account->shop_id)) . ': ' . $e->getMessage();
            }
        }

        if (! empty($errors) && $totalCreated === 0 && $totalUpdated === 0) {
            return redirect()->route('cut-off-orders.index')->with('error', 'Gagal menyinkronkan Shopee: ' . implode(' | ', $errors));
        }

        $msg = "Sinkron & hitung ulang Shopee ({$days} hari terakhir) selesai: {$totalUpdated} diperbarui, {$totalCreated} baru.";
        if (! empty($errors)) {
            $msg .= ' Catatan: ' . implode(' | ', $errors);
        }

        return redirect()->route('cut-off-orders.index')->with('success', $msg);
    }

    /**
     * Kosongkan seluruh data tabel Cut Off Orders (Super Admin only).
     */
    public function truncate(Request $request): RedirectResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && (
            (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) ||
            $user->role?->name === 'Super Admin' ||
            $user->roles->contains('name', 'Super Admin')
        );

        if (! $isSuperAdmin) {
            abort(403, 'Hanya Super Admin yang diizinkan mengosongkan seluruh data pesanan.');
        }

        DB::table('cut_off_orders')->truncate();
        CutOffOrder::bumpCacheVersion();

        return redirect()->route('cut-off-orders.index')->with('success', 'Semua data Pesanan Cut Off berhasil dikosongkan. Tabel kini bersih dan siap diisi data murni dari API.');
    }

    private function canViewManagementReview(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }

        return in_array($user->role?->name, ['Super Admin', 'Direktur', 'PIC'], true);
    }

    private function canFlagManagementReview(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->role?->name === 'Direktur';
    }

    private function canResolveManagementReview(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }

        return in_array($user->role?->name, ['Super Admin', 'PIC'], true);
    }

    /**
     * Pastikan kolom review manajemen tersedia & akses orders Shopee/TikTok role Direktur dicabut (untuk deploy tanpa shell).
     */
    private function ensureManagementReviewReady(): void
    {
        $schemaKey = 'cut_off_management_review_schema_v2';
        $revokeKey = 'direktur_orders_marketplace_revoked_v3';
        $store = null;

        if (! app()->runningUnitTests()) {
            try {
                $store = \Illuminate\Support\Facades\Cache::store('file');
                if ($store->get($schemaKey) === true && $store->get($revokeKey) === true) {
                    return;
                }
            } catch (\Throwable) {
                $store = null;
            }
        }

        try {
            if (Schema::hasTable('cut_off_orders')) {
                if (! Schema::hasColumn('cut_off_orders', 'management_flag')) {
                    Schema::table('cut_off_orders', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->string('management_flag', 50)->nullable()->index()->after('dpp_number');
                        $table->text('management_note')->nullable()->after('management_flag');
                        $table->unsignedBigInteger('management_reviewed_by')->nullable()->after('management_note');
                        $table->string('management_reviewed_by_name', 120)->nullable()->after('management_reviewed_by');
                        $table->timestamp('management_reviewed_at')->nullable()->after('management_reviewed_by_name');
                        $table->timestamp('management_resolved_at')->nullable()->after('management_reviewed_at');
                        $table->string('management_resolved_by_name', 120)->nullable()->after('management_resolved_at');
                        $table->text('management_resolved_note')->nullable()->after('management_resolved_by_name');
                    });
                } elseif (! Schema::hasColumn('cut_off_orders', 'management_resolved_note')) {
                    Schema::table('cut_off_orders', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->text('management_resolved_note')->nullable()->after('management_resolved_by_name');
                    });
                }

                if ($store !== null && Schema::hasColumn('cut_off_orders', 'management_resolved_note')) {
                    $store->forever($schemaKey, true);
                }
            }
        } catch (\Throwable) {
            // Abaikan error sementara saat kolom dibuat bersamaan
        }

        try {
            if (Schema::hasTable('roles') && Schema::hasTable('permissions') && Schema::hasTable('role_permission')) {
                $direkturId = DB::table('roles')->where('name', 'Direktur')->value('id');
                if ($direkturId) {
                    $allowedIds = DB::table('permissions')
                        ->whereIn('name', [
                            'dashboard.view',
                            'orders.cutoff',
                            'returns.online',
                            'content_reports.view',
                            'content_reports.create',
                            'content_reports.review',
                        ])
                        ->pluck('id')
                        ->all();
                    DB::table('role_permission')->where('role_id', $direkturId)->delete();
                    $rows = array_map(static fn ($pid) => [
                        'role_id'       => $direkturId,
                        'permission_id' => $pid,
                    ], $allowedIds);
                    if (! empty($rows)) {
                        DB::table('role_permission')->insert($rows);
                    }
                }
                if ($store !== null) {
                    $store->forever($revokeKey, true);
                }
            }
        } catch (\Throwable) {
            // Abaikan error sinkronisasi permission sementara
        }
    }

    /**
     * Deteksi baris rusak / kolom tergeser / hasil error rumus sheet (misal #N/A, '-', No. JL/RJ di No. Pesanan).
     */
    private static function isCorruptedOrderRow(string $orderNumber, string $channel): bool
    {
        $ord = trim($orderNumber);
        $ch = trim($channel);

        if ($ord === '' || mb_strlen($ord) < 4 || str_starts_with($ord, '#')) {
            return true;
        }

        if (preg_match('/^(JL|RJ|DPP)[\/\-_]|^TEST\-/i', $ord) === 1) {
            return true;
        }

        if (in_array(strtolower($ord), [
            '-', '--', '---', 'n/a', 'na', 'null', 'none', 'undefined',
            'transaksi selesai', 'diproses', 'dikirim', 'selesai', 'batal',
            'nomor bukti', 'no. bukti', 'no bukti', 'nomor faktur', 'no. faktur', 'no faktur',
        ], true)) {
            return true;
        }

        if ($ch !== '' && (
            str_starts_with($ch, '#')
            || preg_match('/^(JL|RJ|DPP)[\/\-_]|^TEST\-/i', $ch) === 1
            || in_array(strtolower($ch), [
                'tanggal', 'tgl', 'date', 'n/a', 'na', '-', '--', 'null', 'manual',
                'transaksi masuk', 'transaksi keluar', 'transaksi selesai',
                'penghasilan dari pesanan', 'penarikan dana',
            ], true)
            || preg_match('/^\d+$/', $ch) === 1
            || preg_match('/^\d{1,4}[-\/]\d{1,2}[-\/]\d{1,4}$/', $ch) === 1
        )) {
            return true;
        }

        return false;
    }

    /**
     * Soft-delete baris rusak hasil salah upload/rumus (#N/A, '-', JL/RJ/tanggal di Toko)
     * serta pesanan TikTok batal yang belum pernah diatur pengiriman atau dicetak resinya.
     */
    public static function softDeleteCorruptedImportRows(): int
    {
        if (! Schema::hasTable('cut_off_orders')) {
            return 0;
        }

        $hasDeletedAt = Schema::hasColumn('cut_off_orders', 'deleted_at');
        $nowStr = now('Asia/Jakarta')->format('Y-m-d H:i:s');

        // Pulihkan channel pesanan valid yang terlanjur tertimpa 'Transaksi Masuk/Keluar/Selesai' dari tab lain
        try {
            $badChannelQuery = DB::table('cut_off_orders')
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(channel, '')))"), [
                    'transaksi masuk', 'transaksi keluar', 'transaksi selesai',
                    'penghasilan dari pesanan', 'penarikan dana',
                ]);
            if ($hasDeletedAt) {
                $badChannelQuery->whereNull('deleted_at');
            }
            $badChannelRows = $badChannelQuery->get(['id', 'order_number']);
            foreach ($badChannelRows as $bRow) {
                $ord = trim((string) ($bRow->order_number ?? ''));
                if ($ord === '' || self::isCorruptedOrderRow($ord, '')) {
                    continue;
                }
                $restoredChannel = preg_match('/^5\d{15,}$/', $ord) === 1
                    ? 'TT'
                    : (str_starts_with($ord, '2-') ? 'SH_KOL' : 'SH');
                DB::table('cut_off_orders')
                    ->where('id', $bRow->id)
                    ->update(['channel' => $restoredChannel, 'updated_at' => $nowStr]);
            }
            if ($badChannelRows->isNotEmpty()) {
                CutOffOrder::bumpCacheVersion();
            }
        } catch (\Throwable $e) {
            Log::warning('softDeleteCorruptedImportRows bad channel repair notice: ' . $e->getMessage());
        }
        $query = DB::table('cut_off_orders');
        if ($hasDeletedAt) {
            $query->whereNull('deleted_at');
        }

        $query->where(function ($q) {
            $q->where('order_number', 'like', 'JL/%')
                ->orWhere('order_number', 'like', 'JL-%')
                ->orWhere('order_number', 'like', 'RJ/%')
                ->orWhere('order_number', 'like', 'RJ-%')
                ->orWhere('order_number', 'like', 'DPP/%')
                ->orWhere('order_number', 'like', 'TEST-%')
                ->orWhere('order_number', 'like', '#%')
                ->orWhereRaw('CHAR_LENGTH(TRIM(order_number)) < 4')
                ->orWhereIn('order_number', [
                    '-', '--', '---', 'N/A', 'n/a', 'null', 'Transaksi Selesai',
                    'Nomor Bukti', 'No. Bukti', 'No Bukti', 'Nomor Faktur', 'No. Faktur', 'No Faktur',
                ])
                ->orWhere('channel', 'like', '#%')
                ->orWhere('channel', 'like', 'JL/%')
                ->orWhere('channel', 'like', 'JL-%')
                ->orWhere('channel', 'like', 'RJ/%')
                ->orWhere('channel', 'like', 'RJ-%')
                ->orWhere('channel', 'like', 'DPP/%')
                ->orWhere('channel', 'like', 'DPP-%')
                ->orWhere('channel', 'like', 'TEST-%')
                ->orWhereRaw("UPPER(TRIM(COALESCE(channel, ''))) = 'MANUAL'")
                ->orWhereIn('channel', ['0', '1', '-', '--', 'N/A', 'n/a', 'Tanggal', 'Tgl', 'Date'])
                ->orWhere('channel', 'like', '__-__-__')
                ->orWhere('channel', 'like', '__-__-____')
                ->orWhere('channel', 'like', '__/__/__')
                ->orWhere('channel', 'like', '__/__/____');
        });

        $affected = $hasDeletedAt
            ? $query->update(['deleted_at' => $nowStr])
            : $query->delete();

        if ($affected > 0) {
            CutOffOrder::bumpCacheVersion();
        }

        // Bersihkan juga pesanan TikTok yang dibatalkan sebelum atur pengiriman / cetak resi (efek bug tracking_number lama)
        try {
            $cancelledTtQuery = DB::table('cut_off_orders')
                ->whereIn('channel', ['TT', 'TT_KOL'])
                ->where(function ($q) {
                    $q->where('order_status', 'like', '%Batal%')
                        ->orWhere('order_status', 'like', '%Cancel%');
                })
                ->where(function ($q) {
                    $q->whereNull('jl_number')->orWhere('jl_number', '');
                });

            if ($hasDeletedAt) {
                $cancelledTtQuery->whereNull('deleted_at');
            }

            $cancelledRows = $cancelledTtQuery->get(['id', 'order_number', 'cancel_reason']);
            if ($cancelledRows->isNotEmpty()) {
                $tiktokBySn = Schema::hasTable('tiktok_orders')
                    ? DB::table('tiktok_orders')
                        ->whereIn('order_sn', $cancelledRows->pluck('order_number')->all())
                        ->get(['order_sn', 'shipping_arranged_at', 'label_printed_at', 'label_print_count', 'raw_payload'])
                        ->keyBy('order_sn')
                    : collect();

                $unprocessedCancelIds = [];
                foreach ($cancelledRows as $row) {
                    $tt = $tiktokBySn->get($row->order_number);
                    $reasonLower = mb_strtolower((string) ($row->cancel_reason ?? ''));
                    $isUnpaidReason = str_contains($reasonLower, 'metode pembayaran')
                        || str_contains($reasonLower, 'payment')
                        || str_contains($reasonLower, 'unpaid')
                        || str_contains($reasonLower, 'belum bayar');

                    $isProvenUnprocessed = false;
                    if ($isUnpaidReason) {
                        $isProvenUnprocessed = true;
                    } elseif ($tt) {
                        $rawPayload = is_string($tt->raw_payload) ? json_decode($tt->raw_payload, true) : null;
                        $hasRts = is_array($rawPayload) && (! empty($rawPayload['rts_time']) || ! empty($rawPayload['collection_time']));
                        $hasRealArrangeOrPrint = $tt->shipping_arranged_at !== null
                            || $tt->label_printed_at !== null
                            || (int) ($tt->label_print_count ?? 0) > 0
                            || $hasRts;
                        $isProvenUnprocessed = ! $hasRealArrangeOrPrint;
                    }

                    if ($isProvenUnprocessed) {
                        $unprocessedCancelIds[] = $row->id;
                    }
                }

                if (! empty($unprocessedCancelIds)) {
                    $delQ = DB::table('cut_off_orders')->whereIn('id', $unprocessedCancelIds);
                    $affected += $hasDeletedAt
                        ? $delQ->update(['deleted_at' => $nowStr])
                        : $delQ->delete();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('softDeleteCorruptedImportRows TT cancel cleanup notice: ' . $e->getMessage());
        }

        if ($affected > 0) {
            CutOffOrder::bumpCacheVersion();
        }

        return $affected;
    }
}
