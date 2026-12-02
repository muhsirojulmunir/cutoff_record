<?php

namespace App\Http\Controllers;

use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use App\Services\TiktokOrderService;
use App\Services\WaybillArchiveService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TiktokOrderController extends Controller
{
    private const VALID_TABS = [
        TiktokOrder::TAB_ALL,
        TiktokOrder::TAB_UNPAID,
        TiktokOrder::TAB_TO_SHIP,
        TiktokOrder::TAB_SHIPPED,
        TiktokOrder::TAB_COMPLETED,
        TiktokOrder::TAB_CANCELLED,
    ];

    private const VALID_SUBTABS = [
        TiktokOrder::SUBTAB_ALL,
        TiktokOrder::SUBTAB_UNPROCESSED,
        TiktokOrder::SUBTAB_PROCESSED,
    ];

    private const VALID_PRINT_STATUSES = ['all', 'unprinted', 'printed'];
    private const VALID_SORTS = ['ship_by_asc', 'newest', 'oldest'];

    public function __construct(
        private readonly TiktokOrderService $orderService,
    ) {}

    /**
     * Halaman utama "Pesanan Saya TikTok" (khusus Super Admin & User yang berhak).
     */
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeAccess($request);
        $this->orderService->ensureSchema();

        $account = $this->resolveTiktokAccount();

        $rawTab = strtolower(trim((string) $request->input('tab', TiktokOrder::TAB_TO_SHIP)));
        $tab = in_array($rawTab, self::VALID_TABS, true) ? $rawTab : TiktokOrder::TAB_TO_SHIP;

        $hasExplicitSubTab = $request->has('sub_tab') && trim((string) $request->input('sub_tab')) !== '';
        $rawSubTab = $hasExplicitSubTab
            ? strtolower(trim((string) $request->input('sub_tab')))
            : TiktokOrder::SUBTAB_UNPROCESSED;
        $subTab = ($tab === TiktokOrder::TAB_TO_SHIP && in_array($rawSubTab, self::VALID_SUBTABS, true))
            ? $rawSubTab
            : TiktokOrder::SUBTAB_ALL;

        $rawOrderType = strtolower(trim((string) $request->input('order_type', TiktokOrder::ORDERTYPE_ALL)));
        $orderType = in_array($rawOrderType, TiktokOrder::VALID_ORDER_TYPES, true)
            ? $rawOrderType
            : TiktokOrder::ORDERTYPE_ALL;

        $rawPrintStatus = strtolower(trim((string) $request->input('print_status', 'all')));
        $printStatus = in_array($rawPrintStatus, self::VALID_PRINT_STATUSES, true) ? $rawPrintStatus : 'all';

        $rawLogisticsStatus = strtolower(trim((string) $request->input('logistics_status', TiktokOrder::LOGISTICS_FILTER_ALL)));
        $logisticsStatus = in_array($rawLogisticsStatus, TiktokOrder::VALID_LOGISTICS_FILTERS, true)
            ? $rawLogisticsStatus
            : TiktokOrder::LOGISTICS_FILTER_ALL;

        $search = trim((string) $request->input('search', ''));
        $rawCourier = trim((string) $request->input('courier', ''));
        $courier = strtolower($rawCourier) === 'all' ? '' : $rawCourier;

        $dateFrom = $this->normalizeDateInput($request->input('date_from'));
        $dateTo = $this->normalizeDateInput($request->input('date_to'));
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $rawSort = strtolower(trim((string) $request->input('sort', 'ship_by_asc')));
        $sort = in_array($rawSort, self::VALID_SORTS, true) ? $rawSort : 'ship_by_asc';

        $tabCounts = $this->fetchTabCounts($account?->id ?? 1);
        $orderTypeCounts = $this->computeOrderTypeCounts($account?->id ?? 1, $tab);

        $carriers = TiktokOrder::query()
            ->whereNotNull('shipping_carrier')
            ->whereRaw("TRIM(shipping_carrier) != ''")
            ->distinct()
            ->orderBy('shipping_carrier', 'asc')
            ->pluck('shipping_carrier')
            ->values()
            ->all();

        $query = TiktokOrder::query()
            ->forTab($tab, $subTab)
            ->forOrderType($orderType)
            ->forPrintStatus($printStatus)
            ->forLogisticsStatus($logisticsStatus);

        if ($account) {
            $query->where(function ($q) use ($account) {
                $q->where('tiktok_account_id', $account->id)
                  ->orWhereNull('tiktok_account_id');
            });
        }

        if ($search !== '') {
            $likePattern = '%' . addcslashes($search, '%_') . '%';
            $query->where(function (Builder $q) use ($likePattern): void {
                $q->where('order_sn', 'like', $likePattern)
                  ->orWhere('tracking_number', 'like', $likePattern)
                  ->orWhere('buyer_username', 'like', $likePattern)
                  ->orWhere('items_json', 'like', $likePattern);
            });
        }

        if ($courier !== '') {
            $query->where('shipping_carrier', $courier);
        }

        if ($dateFrom !== '') {
            $query->where('order_created_at', '>=', $dateFrom . ' 00:00:00');
        }

        if ($dateTo !== '') {
            $query->where('order_created_at', '<=', $dateTo . ' 23:59:59');
        }

        match ($sort) {
            'newest' => $query->orderByDesc('order_created_at')->orderByDesc('id'),
            'oldest' => $query->orderBy('order_created_at', 'asc')->orderBy('id', 'asc'),
            default  => $query->orderByRaw('CASE WHEN ship_by_date IS NULL THEN 1 ELSE 0 END ASC, ship_by_date ASC, order_created_at DESC, id DESC'),
        };

        $orders = $query->paginate(20)->withQueryString();
        $orders->getCollection()->each->makeHidden(['raw_payload']);

        $allMatchingCollection = (clone $query)->limit(2000)->get();
        $allMatchingOrderSns = $allMatchingCollection->pluck('order_sn')->values()->all();
        $allMatchingOrders = $allMatchingCollection->each
            ->makeHidden(['raw_payload', 'recipient_data', 'package_list_json'])
            ->values()
            ->all();

        return Inertia::render('Tiktok/Orders', [
            'account'             => $account?->toSafeArray(),
            'orders'              => $orders,
            'allMatchingOrderSns' => $allMatchingOrderSns,
            'allMatchingOrders'   => $allMatchingOrders,
            'tabCounts'           => $tabCounts,
            'orderTypeCounts'     => $orderTypeCounts,
            'carriers'            => $carriers,
            'hasDummyData'    => TiktokOrder::whereIn('order_sn', TiktokOrderService::DUMMY_ORDER_SNS)->exists(),
            'filters'         => [
                'tab'              => $tab,
                'sub_tab'          => $subTab,
                'order_type'       => $orderType,
                'print_status'     => $printStatus,
                'logistics_status' => $logisticsStatus,
                'search'           => $search,
                'courier'          => $courier,
                'date_from'        => $dateFrom,
                'date_to'          => $dateTo,
                'sort'             => $sort,
            ],
        ]);
    }

    public function clearSample(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        $deleted = $this->orderService->clearSampleOrders();

        return back()->with('success', "Data contoh berhasil dibersihkan ({$deleted} order contoh dihapus). Menunggu pesanan real dari TikTok Shop.");
    }

    public function resetSample(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount();
        $this->orderService->reseedSampleOrders($account);

        return back()->with('success', 'Data contoh (dummy) TikTok berhasil dimuat ulang.');
    }

    public function sync(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount();

        $validated = $request->validate([
            'days'       => ['nullable', 'integer', 'min:1', 'max:90'],
            'start_date' => ['nullable', 'date', 'required_with:end_date'],
            'end_date'   => ['nullable', 'date', 'required_with:start_date'],
        ]);

        if (! empty($validated['start_date']) && ! empty($validated['end_date'])) {
            $startDate = Carbon::parse($validated['start_date'], 'Asia/Jakarta');
            $endDate = Carbon::parse($validated['end_date'], 'Asia/Jakarta');
            if ($startDate->gt($endDate)) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
            $timeFrom = $startDate->copy()->startOfDay()->timestamp;
            $timeTo = $endDate->copy()->endOfDay()->timestamp;
        } else {
            $days = (int) ($validated['days'] ?? 14);
            $timeTo = time();
            $timeFrom = $timeTo - ($days * 86400);
        }

        try {
            $result = $this->orderService->syncOrders($account, $timeFrom, $timeTo);
            return back()->with('success', $result['message']);
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal sinkronisasi pesanan TikTok: ' . $e->getMessage());
        }
    }

    public function autoSync(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount();
        $result = $this->orderService->autoSync($account);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function syncChunk(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount();
        $date = (string) $request->input('date', now()->format('Y-m-d'));
        $chunkIndex = (int) $request->input('chunk_index', 0);
        $totalChunks = (int) $request->input('total_chunks', 1);

        $result = $this->orderService->syncChunk($account, $date, $chunkIndex, $totalChunks);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function massShip(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount($request->input('order_sns.0'));

        $validated = $request->validate([
            'order_sns'        => ['required', 'array', 'min:1'],
            'order_sns.*'      => ['required', 'string'],
            'preferred_method' => ['nullable', 'string', 'in:auto,pickup,dropoff'],
            'address_id'       => ['nullable'],
            'pickup_time_id'   => ['nullable', 'string'],
            'branch_id'        => ['nullable', 'string'],
            'sender_real_name' => ['nullable', 'string', 'max:120'],
        ]);

        $sharedOptions = array_filter([
            'address_id'       => $validated['address_id'] ?? null,
            'pickup_time_id'   => $validated['pickup_time_id'] ?? null,
            'branch_id'        => $validated['branch_id'] ?? null,
            'sender_real_name' => $validated['sender_real_name'] ?? null,
        ], static fn ($v) => $v !== null);

        $result = $this->orderService->massShip(
            $account,
            $validated['order_sns'],
            $validated['preferred_method'] ?? 'auto',
            $sharedOptions
        );

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function pollTrackingNumber(Request $request, string $orderSn): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount($orderSn);

        $order = TiktokOrder::where('order_sn', $orderSn)->first()
            ?? TiktokOrder::where('tiktok_account_id', $account->id)
                ->where('order_sn', $orderSn)
                ->first();

        $trackingNumber = null;
        if ($order && ! empty($order->tracking_number)) {
            $trackingNumber = $order->tracking_number;
        } else {
            $trackingNumber = $this->orderService->fetchTrackingNumber($account, $orderSn, $order?->package_number);
            if (empty($trackingNumber)) {
                $refreshed = $this->orderService->refreshSingleOrder($account, $orderSn);
                $trackingNumber = $refreshed->tracking_number ?: null;
                $order = $refreshed;
            } else {
                $order = $order?->fresh();
            }
        }

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json([
            'status'          => 'success',
            'has_tracking'    => ! empty($trackingNumber),
            'tracking_number' => $trackingNumber,
            'order'           => $order?->fresh()->makeHidden(['raw_payload']),
        ], 200);
    }

    public function shippingParameters(string $orderSn): JsonResponse
    {
        $account = $this->resolveTiktokAccount($orderSn);
        $result = $this->orderService->getShippingParameters($account, $orderSn);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function ship(Request $request, string $orderSn): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount($orderSn);

        $validated = $request->validate([
            'method'             => ['nullable', 'string', 'in:pickup,dropoff,non_integrated'],
            'fulfillment_method' => ['nullable', 'string', 'in:pickup,dropoff,non_integrated'],
            'address_id'         => ['nullable'],
            'pickup_time_id'     => ['nullable', 'string'],
            'branch_id'          => ['nullable', 'string'],
            'tracking_number'    => ['nullable', 'string', 'max:100'],
            'sender_real_name'   => ['nullable', 'string', 'max:120'],
        ]);

        $validated['fulfillment_method'] = $validated['method'] ?? $validated['fulfillment_method'] ?? 'pickup';

        try {
            $result = $this->orderService->ship($account, $orderSn, $validated);

            if (ob_get_length()) {
                ob_clean();
            }

            return response()->json($result, 200);
        } catch (\Throwable $e) {
            if (ob_get_length()) {
                ob_clean();
            }

            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    public function refreshDetail(string $orderSn): JsonResponse
    {
        $account = $this->resolveTiktokAccount($orderSn);

        try {
            $order = $this->orderService->refreshSingleOrder($account, $orderSn);

            return response()->json([
                'status'   => 'success',
                'order_sn' => $order->order_sn,
                'order'    => $order->makeHidden(['raw_payload']),
                'message'  => "Detail pesanan TikTok {$orderSn} berhasil diperbarui dari TikTok Shop.",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal memperbarui pesanan dari TikTok: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function escrowDetail(string $orderSn): JsonResponse
    {
        $account = $this->resolveTiktokAccount($orderSn);
        $result = $this->orderService->getEscrowDetail($account, $orderSn);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function trackingInfo(string $orderSn): JsonResponse
    {
        $account = $this->resolveTiktokAccount($orderSn);
        $result = $this->orderService->getTrackingInfo($account, $orderSn);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function handleCancellation(Request $request, string $orderSn): JsonResponse
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount($orderSn);

        $validated = $request->validate([
            'operation' => ['required', 'string', 'in:ACCEPT,REJECT'],
        ]);

        $result = $this->orderService->handleBuyerCancellation($account, $orderSn, $validated['operation']);

        if (ob_get_length()) {
            ob_clean();
        }

        return response()->json($result, 200);
    }

    public function printWaybill(Request $request, string $orderSn): Response
    {
        $this->authorizeAccess($request);
        $account = $this->resolveTiktokAccount($orderSn);
        $pdfBinary = $this->orderService->generateWaybillPdf($account, [$orderSn]);

        $fileName = "waybill-tiktok-{$orderSn}.pdf";
        try {
            $archived = app(WaybillArchiveService::class)->archiveWaybill('tiktok', $pdfBinary, [$orderSn], $request->user());
            $fileName = $archived->file_name;
        } catch (\Throwable $archiveErr) {
            Log::warning('Gagal mengarsipkan resi TikTok: ' . $archiveErr->getMessage());
        }

        $headers = [
            'Content-Type'          => 'application/pdf',
            'Content-Disposition'   => "inline; filename=\"{$fileName}\"",
            'x-shopee-orders-count' => 1,
            'Cache-Control'         => 'no-store, no-cache, must-revalidate',
        ];

        if (! empty($this->orderService->lastOfficialDocUrl)) {
            $headers['x-tiktok-doc-url'] = $this->orderService->lastOfficialDocUrl;
        }

        return response($pdfBinary, 200, $headers);
    }

    public function massPrintWaybill(Request $request): Response
    {
        $this->authorizeAccess($request);

        $validated = $request->validate([
            'order_sns'   => ['required', 'array', 'min:1'],
            'order_sns.*' => ['required', 'string'],
        ]);

        $account = $this->resolveTiktokAccount($validated['order_sns'][0] ?? null);
        $pdfBinary = $this->orderService->generateWaybillPdf($account, $validated['order_sns']);

        $fileName = 'mass-waybill-tiktok.pdf';
        try {
            $archived = app(WaybillArchiveService::class)->archiveWaybill('tiktok', $pdfBinary, $validated['order_sns'], $request->user());
            $fileName = $archived->file_name;
        } catch (\Throwable $archiveErr) {
            Log::warning('Gagal mengarsipkan resi massal TikTok: ' . $archiveErr->getMessage());
        }

        $headers = [
            'Content-Type'          => 'application/pdf',
            'Content-Disposition'   => "inline; filename=\"{$fileName}\"",
            'x-shopee-orders-count' => count($validated['order_sns']),
            'Cache-Control'         => 'no-store, no-cache, must-revalidate',
        ];

        if (! empty($this->orderService->lastOfficialDocUrl)) {
            $headers['x-tiktok-doc-url'] = $this->orderService->lastOfficialDocUrl;
        }

        return response($pdfBinary, 200, $headers);
    }

    /**
     * Ambil riwayat unduhan resi TikTok (retensi 90 hari).
     */
    public function waybillHistory(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $search = $request->query('search');
        $perPage = (int) $request->query('per_page', 15);
        $perPage = max(5, min(100, $perPage));

        $history = app(WaybillArchiveService::class)->getHistory('tiktok', $search, $perPage);

        return response()->json($history);
    }

    /**
     * Unduh ulang atau preview file resi fisik yang pernah dicetak.
     */
    public function downloadArchivedWaybill(Request $request, int $id): Response|JsonResponse
    {
        $this->authorizeAccess($request);

        $waybill = app(WaybillArchiveService::class)->getWaybillForDownload($id, 'tiktok');
        if (! $waybill) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Berkas resi fisik tidak ditemukan atau sudah kadaluarsa (melewati batas 3 bulan).',
            ], 404);
        }

        $pdfBinary = Storage::disk('local')->get($waybill->file_path);
        $isInline = $request->query('mode') === 'preview';

        return response($pdfBinary, 200, [
            'Content-Type'          => 'application/pdf',
            'Content-Disposition'   => ($isInline ? 'inline' : 'attachment') . '; filename="' . $waybill->file_name . '"',
            'x-shopee-orders-count' => (string) $waybill->order_count,
            'Cache-Control'         => 'private, max-age=3600',
        ]);
    }

    private function resolveTiktokAccount(?string $orderSn = null): TiktokAccount
    {
        if ($orderSn) {
            $order = TiktokOrder::where('order_sn', $orderSn)->first();
            if ($order && $order->tiktok_account_id) {
                $orderAcc = TiktokAccount::find($order->tiktok_account_id);
                if ($orderAcc && (! empty($orderAcc->access_token) || $orderAcc->isConnected())) {
                    return $orderAcc;
                }
            }
        }

        $activeWithToken = TiktokAccount::whereNotNull('access_token')
            ->where('access_token', '!=', '')
            ->first();

        if ($activeWithToken) {
            return $activeWithToken;
        }

        $activeAccount = TiktokAccount::where('status', 'active')->first();
        if ($activeAccount) {
            return $activeAccount;
        }

        return TiktokAccount::first() ?? TiktokAccount::firstOrCreate(
            ['id' => 1],
            [
                'account_name'      => 'RecordShoesOfficial',
                'app_key'           => '6lpakhma3ecn8',
                'service_id'        => '7702820460932712212',
                'shop_id'           => '7494083438199277309',
                'connection_status' => 'connected',
                'status'            => 'active',
            ]
        );
    }

    private function authorizeAccess(Request $request): void
    {
        $user = $request->user();
        if ($user && ($user->isSuperAdmin() || (method_exists($user, 'roles') && $user->roles->contains('name', 'Super Admin')))) {
            return;
        }

        if ($user && $user->hasPermission('orders.tiktok')) {
            return;
        }

        abort(403, 'Akses terbatas untuk Super Admin atau pengguna dengan izin Pesanan TikTok.');
    }

    private function fetchTabCounts(int $accountId): array
    {
        $handedOverSql = TiktokOrder::handedOverPredicateSql();
        $issueSql = TiktokOrder::issueLogisticsPredicateSql();
        $pendingPickupSql = TiktokOrder::pendingPickupPredicateSql();

        $row = TiktokOrder::query()
            ->where(function ($q) use ($accountId) {
                $q->where('tiktok_account_id', $accountId)
                  ->orWhereNull('tiktok_account_id');
            })
            ->selectRaw("
                COUNT(*) as all_count,
                COALESCE(SUM(CASE WHEN order_status = 'UNPAID' THEN 1 ELSE 0 END), 0) as unpaid,
                COALESCE(SUM(CASE WHEN order_status IN ('READY_TO_SHIP', 'AWAITING_SHIPMENT', 'AWAITING_COLLECTION', 'PROCESSED', 'RETRY_SHIP') THEN 1 ELSE 0 END), 0) as to_ship,
                COALESCE(SUM(CASE WHEN order_status IN ('READY_TO_SHIP', 'AWAITING_SHIPMENT', 'RETRY_SHIP') THEN 1 ELSE 0 END), 0) as to_ship_unprocessed,
                COALESCE(SUM(CASE WHEN order_status IN ('PROCESSED', 'AWAITING_COLLECTION') THEN 1 ELSE 0 END), 0) as to_ship_processed,
                COALESCE(SUM(CASE WHEN order_status IN ('SHIPPED', 'IN_TRANSIT') THEN 1 ELSE 0 END), 0) as shipped,
                COALESCE(SUM(CASE WHEN order_status IN ('TO_CONFIRM_RECEIVE', 'DELIVERED', 'COMPLETED') THEN 1 ELSE 0 END), 0) as completed,
                COALESCE(SUM(CASE WHEN order_status IN ('IN_CANCEL', 'CANCELLED', 'TO_RETURN', 'REFUNDED') THEN 1 ELSE 0 END), 0) as cancelled,
                COALESCE(SUM(CASE WHEN COALESCE(label_print_count, 0) = 0 THEN 1 ELSE 0 END), 0) as unprinted,
                COALESCE(SUM(CASE WHEN COALESCE(label_print_count, 0) > 0 THEN 1 ELSE 0 END), 0) as printed,
                COALESCE(SUM(CASE WHEN {$pendingPickupSql} THEN 1 ELSE 0 END), 0) as logistics_pending_pickup,
                COALESCE(SUM(CASE WHEN {$handedOverSql} THEN 1 ELSE 0 END), 0) as logistics_handed_over,
                COALESCE(SUM(CASE WHEN {$issueSql} THEN 1 ELSE 0 END), 0) as logistics_issue
            ")
            ->first();

        return [
            TiktokOrder::TAB_ALL       => (int) ($row->all_count ?? 0),
            TiktokOrder::TAB_UNPAID    => (int) ($row->unpaid ?? 0),
            TiktokOrder::TAB_TO_SHIP   => (int) ($row->to_ship ?? 0),
            'to_ship_unprocessed'      => (int) ($row->to_ship_unprocessed ?? 0),
            'to_ship_processed'        => (int) ($row->to_ship_processed ?? 0),
            TiktokOrder::TAB_SHIPPED   => (int) ($row->shipped ?? 0),
            TiktokOrder::TAB_COMPLETED => (int) ($row->completed ?? 0),
            TiktokOrder::TAB_CANCELLED => (int) ($row->cancelled ?? 0),
            'unprinted'                => (int) ($row->unprinted ?? 0),
            'printed'                  => (int) ($row->printed ?? 0),
            'logistics_pending_pickup' => (int) ($row->logistics_pending_pickup ?? 0),
            'logistics_handed_over'    => (int) ($row->logistics_handed_over ?? 0),
            'logistics_issue'          => (int) ($row->logistics_issue ?? 0),
        ];
    }

    private function computeOrderTypeCounts(int $accountId, string $tab): array
    {
        $base = TiktokOrder::query()
            ->where(function ($q) use ($accountId) {
                $q->where('tiktok_account_id', $accountId)
                  ->orWhereNull('tiktok_account_id');
            })
            ->forTab($tab, 'all');

        return [
            TiktokOrder::ORDERTYPE_ALL     => (clone $base)->count(),
            TiktokOrder::ORDERTYPE_REGULAR => (clone $base)->forOrderType(TiktokOrder::ORDERTYPE_REGULAR)->count(),
            TiktokOrder::ORDERTYPE_INSTANT => (clone $base)->forOrderType(TiktokOrder::ORDERTYPE_INSTANT)->count(),
            TiktokOrder::ORDERTYPE_KILAT   => (clone $base)->forOrderType(TiktokOrder::ORDERTYPE_KILAT)->count(),
        ];
    }

    private function normalizeDateInput(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $val = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
    }

    /**
     * Export data pesanan TikTok ke format 65 kolom resmi TikTok Seller Center.
     */
    public function exportData(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $this->orderService->ensureSchema();

        $account = $this->resolveTiktokAccount();
        if (! $account) {
            return response()->json(['error' => 'Akun TikTok tidak ditemukan.'], 404);
        }

        $rawTab = strtolower(trim((string) $request->input('tab', 'all')));
        $tab = in_array($rawTab, self::VALID_TABS, true) ? $rawTab : 'all';

        $subTab = strtolower(trim((string) $request->input('sub_tab', 'all')));
        $orderType = strtolower(trim((string) $request->input('order_type', 'all')));
        $printStatus = strtolower(trim((string) $request->input('print_status', 'all')));
        $logisticsStatus = strtolower(trim((string) $request->input('logistics_status', 'all')));
        $search = trim((string) $request->input('search', ''));
        $courier = trim((string) $request->input('courier', ''));
        $dateFrom = $this->normalizeDateInput($request->input('date_from'));
        $dateTo = $this->normalizeDateInput($request->input('date_to'));
        $dateType = trim((string) $request->input('date_type', 'created'));

        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $query = TiktokOrder::query()->where(function ($q) use ($account) {
            $q->where('tiktok_account_id', $account->id)
              ->orWhereNull('tiktok_account_id');
        });

        if ($tab !== 'all') {
            $query->forTab($tab, $subTab);
        }
        if ($orderType !== 'all') {
            $query->forOrderType($orderType);
        }
        if ($printStatus !== 'all') {
            $query->forPrintStatus($printStatus);
        }
        if ($logisticsStatus !== 'all') {
            $query->forLogisticsStatus($logisticsStatus);
        }
        if ($courier !== '' && strtolower($courier) !== 'all') {
            $query->where('shipping_carrier', $courier);
        }
        if ($search !== '') {
            $likePattern = '%' . addcslashes($search, '%_') . '%';
            $query->where(function (Builder $q) use ($likePattern): void {
                $q->where('order_sn', 'like', $likePattern)
                  ->orWhere('tracking_number', 'like', $likePattern)
                  ->orWhere('buyer_username', 'like', $likePattern)
                  ->orWhere('items_json', 'like', $likePattern);
            });
        }

        $dateColumn = match ($dateType) {
            'ship_by'  => 'ship_by_date',
            'arranged' => 'shipping_arranged_at',
            default    => 'order_created_at',
        };

        if ($dateFrom !== '') {
            if ($dateColumn === 'order_created_at') {
                $query->whereRaw('COALESCE(order_created_at, created_at) >= ?', [$dateFrom . ' 00:00:00']);
            } else {
                $query->where($dateColumn, '>=', $dateFrom . ' 00:00:00');
            }
        }
        if ($dateTo !== '') {
            if ($dateColumn === 'order_created_at') {
                $query->whereRaw('COALESCE(order_created_at, created_at) <= ?', [$dateTo . ' 23:59:59']);
            } else {
                $query->where($dateColumn, '<=', $dateTo . ' 23:59:59');
            }
        }

        // Urutkan pesanan dari yang paling baru masuk di paling atas (Newest First)
        $query->orderByRaw('COALESCE(order_created_at, created_at) DESC')->orderByDesc('id');

        /** @var \Illuminate\Database\Eloquent\Collection<int, TiktokOrder> $orders */
        $orders = $query->limit(3000)->get();

        $orders = $orders->sort(function ($a, $b) {
            $timeA = $a->order_created_at?->timestamp ?? $a->created_at?->timestamp ?? 0;
            $timeB = $b->order_created_at?->timestamp ?? $b->created_at?->timestamp ?? 0;
            if ($timeA !== $timeB) {
                return $timeB <=> $timeA;
            }
            return (int) $b->id <=> (int) $a->id;
        })->values();

        $headers = [
            'Order ID',
            'Order Status',
            'Order Substatus',
            'Cancelation/Return Type',
            'Normal or Pre-order',
            'SKU ID',
            'Seller SKU',
            'Product Name',
            'Variation',
            'Quantity',
            'Sku Quantity of return',
            'SKU Unit Original Price',
            'SKU Subtotal Before Discount',
            'SKU Platform Discount',
            'SKU Seller Discount',
            'SKU Subtotal After Discount',
            'Shipping Fee After Discount',
            'Original Shipping Fee',
            'Shipping Fee Seller Discount',
            'Shipping Fee Platform Discount',
            'Distance Shipping Fee',
            'Distance Fee',
            'Order Refund Amount',
            'Payment platform discount',
            'Buyer Service Fee',
            'Handling Fee',
            'Shipping Insurance',
            'Item Insurance',
            'Order Amount',
            'Created Time',
            'Paid Time',
            'RTS Time',
            'Shipped Time',
            'Delivered Time',
            'Cancelled Time',
            'Cancel By',
            'Cancel Reason',
            'Fulfillment Type',
            'Warehouse Name',
            'Tracking ID',
            'Delivery Option',
            'Shipping Provider Name',
            'Buyer Message',
            'Buyer Username',
            'Recipient',
            'Phone #',
            'Zipcode',
            'Country',
            'Province',
            'Regency and City',
            'Districts',
            'Villages',
            'Detail Address',
            'Additional address information',
            'Payment Method',
            'Weight(kg)',
            'Product Category',
            'Package ID',
            'Purchase Channel',
            'Seller Note',
            'Checked Status',
            'Checked Marked by',
            'Tokopedia Invoice Number',
            'Order Channel',
            'Creator Handle',
        ];

        $rows = [];
        foreach ($orders as $order) {
            $items = is_array($order->items_json) ? $order->items_json : [];
            if (empty($items)) {
                $items = [[
                    'item_name'                => 'Pesanan TikTok #' . $order->order_sn,
                    'item_id'                  => '',
                    'model_name'               => '',
                    'model_sku'                => '',
                    'model_original_price'     => (float) $order->total_amount,
                    'model_discounted_price'   => (float) $order->total_amount,
                    'model_quantity_purchased' => 1,
                ]];
            }

            $rawPayload = is_array($order->raw_payload)
                ? $order->raw_payload
                : (is_string($order->raw_payload) ? json_decode($order->raw_payload, true) : []);
            if (! is_array($rawPayload)) {
                $rawPayload = [];
            }

            $statusUpper = strtoupper((string) $order->order_status);
            $statusLabel = match ($statusUpper) {
                'UNPAID'                                                             => 'Belum dibayar',
                'READY_TO_SHIP', 'AWAITING_SHIPMENT', 'AWAITING_COLLECTION', 'PROCESSED', 'RETRY_SHIP' => 'Perlu dikirim',
                'SHIPPED', 'IN_TRANSIT'                                              => 'Telah dikirim',
                'TO_CONFIRM_RECEIVE', 'DELIVERED', 'COMPLETED'                       => 'Selesai',
                'IN_CANCEL', 'CANCELLED', 'TO_RETURN', 'REFUNDED'                    => 'Dibatalkan',
                default                                                              => (string) $order->order_status,
            };

            $substatusLabel = '';
            if (in_array($statusUpper, ['PROCESSED', 'AWAITING_COLLECTION'], true) || ! empty($order->tracking_number)) {
                $substatusLabel = 'Menunggu pengambilan';
            } elseif (in_array($statusUpper, ['READY_TO_SHIP', 'AWAITING_SHIPMENT', 'RETRY_SHIP'], true)) {
                $substatusLabel = 'Menunggu pengiriman';
            }

            $recipient = is_array($order->recipient_data) ? $order->recipient_data : [];
            $rawRecip = is_array($rawPayload['recipient_address'] ?? null) ? $rawPayload['recipient_address'] : [];

            $recipientName = (string) ($recipient['name'] ?? $rawRecip['name'] ?? '');
            $recipientPhone = (string) ($recipient['phone'] ?? $rawRecip['phone'] ?? '');
            $recipientAddress = (string) ($rawRecip['address_detail'] ?? $rawRecip['address_line1'] ?? $recipient['address_detail'] ?? $recipient['full_address'] ?? $rawRecip['full_address'] ?? '');
            $recipientAddress2 = (string) ($recipient['address_line2'] ?? $rawRecip['address_line2'] ?? '');
            $recipientZipcode = (string) ($recipient['zipcode'] ?? $recipient['postal_code'] ?? $rawRecip['postal_code'] ?? $rawRecip['zipcode'] ?? '');

            $recipientProvince = (string) ($recipient['province'] ?? $recipient['state'] ?? $recipient['region'] ?? $rawRecip['region'] ?? $rawRecip['state'] ?? '');
            $recipientCity = (string) ($recipient['city'] ?? $rawRecip['city'] ?? '');
            $recipientDistrict = (string) ($recipient['district'] ?? $rawRecip['district'] ?? '');
            $recipientVillage = (string) ($recipient['village'] ?? $rawRecip['village'] ?? '');

            foreach ((array) ($rawRecip['district_info'] ?? []) as $di) {
                $lvl = strtoupper((string) ($di['address_level'] ?? ''));
                $lvlName = strtolower((string) ($di['address_level_name'] ?? ''));
                $val = (string) ($di['address_name'] ?? '');
                if ($val === '') {
                    continue;
                }
                if (($lvl === 'L1' || str_contains($lvlName, 'province') || str_contains($lvlName, 'state')) && $recipientProvince === '') {
                    $recipientProvince = $val;
                } elseif (($lvl === 'L2' || str_contains($lvlName, 'city') || str_contains($lvlName, 'regency')) && $recipientCity === '') {
                    $recipientCity = $val;
                } elseif (($lvl === 'L3' || str_contains($lvlName, 'district')) && $recipientDistrict === '') {
                    $recipientDistrict = $val;
                } elseif (($lvl === 'L4' || str_contains($lvlName, 'village') || str_contains($lvlName, 'town')) && $recipientVillage === '') {
                    $recipientVillage = $val;
                }
            }

            // Jika address masih diawali "Indonesia, Provinsi, Kota...", bersihkan prefix wilayah agar Detail Address rapi
            if ($recipientAddress !== '' && str_starts_with($recipientAddress, 'Indonesia,')) {
                $parts = array_map('trim', explode(',', $recipientAddress));
                if (count($parts) > 5) {
                    $recipientAddress = implode(', ', array_slice($parts, 5));
                }
            }

            $fmtTime = static function ($time): string {
                if (! $time) {
                    return '';
                }
                if ($time instanceof Carbon) {
                    return $time->format('d/m/Y H:i:s');
                }
                if (is_numeric($time)) {
                    return Carbon::createFromTimestamp((int) $time, 'Asia/Jakarta')->format('d/m/Y H:i:s');
                }
                try {
                    return Carbon::parse($time, 'Asia/Jakarta')->format('d/m/Y H:i:s');
                } catch (\Throwable) {
                    return '';
                }
            };

            $createdAtStr = $fmtTime($order->order_created_at ?: $order->created_at);
            $rtsAtStr = $fmtTime($order->shipping_arranged_at ?: ($rawPayload['rts_time'] ?? null));
            $paidAtStr = $fmtTime($rawPayload['paid_time'] ?? (! $order->is_cod ? $order->order_created_at : null));
            $shippedAtStr = $fmtTime($rawPayload['shipped_time'] ?? null);
            $deliveredAtStr = $fmtTime($rawPayload['delivered_time'] ?? null);
            $cancelledAtStr = $fmtTime($rawPayload['cancel_time'] ?? null);

            $paymentMethod = $order->is_cod
                ? 'Bayar di tempat'
                : ($order->payment_method ?: ($rawPayload['payment_method_name'] ?? 'Online Payment'));

            $paymentPayload = is_array($rawPayload['payment'] ?? null) ? $rawPayload['payment'] : [];
            $shippingFeeAfterDisc = (string) round((float) ($paymentPayload['shipping_fee'] ?? $order->estimated_shipping_fee ?? 0));
            $origShippingFee = (string) round((float) ($paymentPayload['original_shipping_fee'] ?? $order->estimated_shipping_fee ?? 0));
            $shippingSellerDisc = (string) round((float) ($paymentPayload['shipping_fee_seller_discount'] ?? 0));
            $shippingPlatformDisc = (string) round((float) ($paymentPayload['shipping_fee_platform_discount'] ?? 0));

            $orderAmount = (string) round((float) $order->total_amount);

            // Ambil Package ID numerik asli TikTok (prioritaskan packages / package_list / line_items sebelum fallback PKG-)
            $pkgJson = is_array($order->package_list_json) ? $order->package_list_json : [];
            $rawPackages = ! empty($rawPayload['packages']) ? $rawPayload['packages'] : ($rawPayload['package_list'] ?? $pkgJson);
            $realPackageId = (string) (
                $rawPackages[0]['package_id']
                ?? $rawPackages[0]['id']
                ?? $rawPayload['line_items'][0]['package_id']
                ?? $pkgJson[0]['package_id']
                ?? $pkgJson[0]['id']
                ?? ''
            );
            $storedPkgNo = (string) ($order->package_number ?? '');
            $packageId = $realPackageId !== '' && ! str_starts_with($realPackageId, 'PKG-')
                ? $realPackageId
                : ($storedPkgNo !== '' && ! str_starts_with($storedPkgNo, 'PKG-')
                    ? $storedPkgNo
                    : ($storedPkgNo !== '' ? $storedPkgNo : ('PKG-' . $order->order_sn)));

            $carrierName = (string) ($order->shipping_carrier ?: ($rawPayload['shipping_provider'] ?? 'J&T Express'));
            $deliveryOption = (string) ($rawPayload['delivery_option_name'] ?? 'Pengiriman standar');
            $buyerUsername = (string) ($order->buyer_username ?: ($rawPayload['buyer_email'] ?? ''));
            $warehouseName = (string) ($rawPayload['warehouse_name'] ?? ($account->account_name ?: 'RecordShoes'));
            $isPreOrder = ! empty($rawPayload['is_pre_order']) ? 'Pre-order' : 'Normal';
            $cancelReturnType = (string) ($rawPayload['cancel_return_type'] ?? '');

            $rawLineItems = is_array($rawPayload['line_items'] ?? null) ? $rawPayload['line_items'] : [];
            $itemCount = count($items);
            $orderPlatformDisc = (float) ($paymentPayload['platform_discount'] ?? 0);
            $orderSellerDisc = (float) ($paymentPayload['seller_discount'] ?? 0);

            foreach ($items as $idx => $item) {
                $rawLi = is_array($rawLineItems[$idx] ?? null) ? $rawLineItems[$idx] : [];
                $qty = (int) ($item['model_quantity_purchased'] ?? $item['quantity'] ?? 1);
                $origPrice = (float) ($item['model_original_price'] ?? $item['original_price'] ?? $item['unit_price'] ?? $rawLi['original_price'] ?? 0);
                $discPrice = (float) ($item['model_discounted_price'] ?? $item['sale_price'] ?? $rawLi['sale_price'] ?? $origPrice);
                $subtotalBefore = $origPrice * $qty;
                $subtotalAfter = $discPrice * $qty;

                $rawPlatformVal = $item['platform_discount']
                    ?? $item['sku_platform_discount']
                    ?? $rawLi['platform_discount']
                    ?? $rawLi['sku_platform_discount']
                    ?? ($itemCount === 1 && $orderPlatformDisc > 0 ? $orderPlatformDisc : null);
                $platformDisc = $rawPlatformVal !== null ? (float) $rawPlatformVal : 0.0;

                $rawSellerVal = $item['seller_discount']
                    ?? $item['sku_seller_discount']
                    ?? $rawLi['seller_discount']
                    ?? $rawLi['sku_seller_discount']
                    ?? ($itemCount === 1 && $orderSellerDisc > 0 ? $orderSellerDisc : null);
                $sellerDiscount = $rawSellerVal !== null
                    ? (float) $rawSellerVal
                    : max(0.0, $subtotalBefore - $subtotalAfter - $platformDisc);

                $weightKg = isset($item['weight']) ? (float) $item['weight'] : 0.45;
                if ($weightKg > 10) {
                    $weightKg /= 1000;
                }

                $rows[] = [
                    (string) $order->order_sn,
                    $statusLabel,
                    $substatusLabel,
                    $cancelReturnType,
                    $isPreOrder,
                    (string) ($item['model_id'] ?? $item['sku_id'] ?? ''),
                    (string) ($item['model_sku'] ?? $item['seller_sku'] ?? ''),
                    (string) ($item['item_name'] ?? $item['product_name'] ?? ''),
                    (string) ($item['model_name'] ?? $item['variation'] ?? ''),
                    (string) $qty,
                    (string) ($item['return_quantity'] ?? '0'),
                    (string) round($origPrice),
                    (string) round($subtotalBefore),
                    (string) round($platformDisc),
                    (string) round($sellerDiscount),
                    (string) round($subtotalAfter),
                    $shippingFeeAfterDisc,
                    $origShippingFee,
                    $shippingSellerDisc,
                    $shippingPlatformDisc,
                    '0',
                    '0',
                    '',
                    '',
                    '0',
                    '',
                    '0',
                    '0',
                    $orderAmount,
                    $createdAtStr,
                    $paidAtStr,
                    $rtsAtStr,
                    $shippedAtStr,
                    $deliveredAtStr,
                    $cancelledAtStr,
                    (string) ($order->cancel_by ?? ''),
                    (string) ($order->cancel_reason ?? $order->buyer_cancel_reason ?? ''),
                    'Fulfillment by seller',
                    $warehouseName,
                    (string) ($order->tracking_number ?? ''),
                    $deliveryOption,
                    $carrierName,
                    (string) ($order->buyer_note ?? ''),
                    $buyerUsername,
                    $recipientName,
                    $recipientPhone,
                    $recipientZipcode,
                    'Indonesia',
                    $recipientProvince,
                    $recipientCity,
                    $recipientDistrict,
                    $recipientVillage,
                    $recipientAddress,
                    $recipientAddress2,
                    $paymentMethod,
                    (string) round($weightKg, 2),
                    (string) ($item['category'] ?? 'Trainer'),
                    $packageId,
                    (string) ($rawPayload['purchase_channel'] ?? 'Aplikasi TikTok'),
                    (string) ($rawPayload['seller_note'] ?? ''),
                    'Unchecked',
                    '',
                    '',
                    (string) ($rawPayload['order_channel'] ?? $item['order_channel'] ?? 'Product cards'),
                    (string) ($item['creator_handle'] ?? $item['creator_username'] ?? $rawPayload['creator_handle'] ?? $rawPayload['creator_username'] ?? ''),
                ];
            }
        }

        $statusPrefix = match ($tab) {
            'to_ship'   => 'Untuk Dikirim',
            'shipped'   => 'Telah Dikirim',
            'completed' => 'Selesai',
            'cancelled' => 'Dibatalkan',
            'unpaid'    => 'Belum Dibayar',
            default     => 'Semua',
        };
        $nowStr = now('Asia/Jakarta')->format('Y-m-d-H_i');
        $fileName = "{$statusPrefix} pesanan-{$nowStr}.xlsx";

        return response()->json([
            'file_name'    => $fileName,
            'sheet_name'   => 'OrderSKUList -',
            'headers'      => $headers,
            'rows'         => $rows,
            'total_rows'   => count($rows),
            'total_orders' => count($orders),
        ]);
    }
}

