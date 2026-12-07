<?php

namespace App\Http\Controllers;

use App\Models\CutOffReturn;
use App\Models\ShopeeAccount;
use App\Models\ShopeeOrder;
use App\Models\TiktokAccount;
use App\Models\TiktokOrder;
use App\Services\ShopeeOrderService;
use App\Services\TiktokOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class CutOffReturnController extends Controller
{
    /**
     * Tampilkan data retur online dengan filter dan ringkasan.
     */
    public function index(Request $request): Response
    {
        CutOffReturn::ensureReturnStageSchema();
        CutOffReturn::pruneFalseLogisticsIssues();
        $this->autoRefreshActiveLogisticsTracking();

        $filters = $request->only([
            'search',
            'marketplace',
            'needs_action',
            'stage',
            'date_from',
            'date_to',
            'per_page',
        ]);

        $perPage = (int) ($filters['per_page'] ?? 25);
        if (!in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 25;
        }

        $returns = CutOffReturn::query()
            ->filter($filters)
            ->orderBy('id', 'desc')
            ->paginate($perPage)
            ->withQueryString();

        $this->enrichReturnItems($returns->items());

        try {
            $rawSummary = DB::table('cut_off_returns')
                ->whereNull('deleted_at')
                ->selectRaw("
                    COUNT(*) as total_retur,
                    COALESCE(SUM(CASE WHEN marketplace = 'SH' THEN 1 ELSE 0 END), 0) as total_shopee,
                    COALESCE(SUM(CASE WHEN marketplace = 'TT' THEN 1 ELSE 0 END), 0) as total_tokopedia,
                    COALESCE(SUM(CASE WHEN no_pesanan_baru IS NOT NULL AND no_pesanan_baru != '' THEN 1 ELSE 0 END), 0) as total_pesanan_baru,
                    COALESCE(SUM(CASE WHEN marketplace IS NOT NULL AND marketplace NOT IN ('SH', 'TT') THEN 1 ELSE 0 END), 0) as total_lainnya
                ")
                ->first();

            $awaitingCount       = CutOffReturn::query()->forStage('awaiting_appeal')->count();
            $otwCount            = CutOffReturn::query()->forStage('otw_office')->count();
            $platformReviewCount = CutOffReturn::query()->forStage('platform_review')->count();
            $sevenDaysAgo = now('Asia/Jakarta')->subDays(7)->startOfDay()->toDateTimeString();
            $logisticsIssueAllCount = CutOffReturn::query()->forStage('logistics_issue')->count();
            $logisticsIssueCount    = CutOffReturn::query()
                ->forStage('logistics_issue')
                ->where(function ($q) {
                    $q->whereNull('return_logistics_status')
                      ->orWhere('return_logistics_status', '!=', 'LOGISTICS_RETURNED_TO_SELLER');
                })
                ->where(function ($q) use ($sevenDaysAgo) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), ['LOGISTICS_RETURNING_TO_SELLER', 'LOGISTICS_LOST'])
                      ->orWhereRaw('COALESCE(return_shipped_at, tgl_rj, tgl_input_mp) >= ?', [$sevenDaysAgo]);
                })
                ->count();
            $submittedCount      = CutOffReturn::query()->forStage('appeal_submitted')->count();
            $noAppealCount       = CutOffReturn::query()->forStage('no_appeal_needed')->count();

            $summary = [
                'total_retur'               => (int) ($rawSummary->total_retur ?? 0),
                'total_shopee'              => (int) ($rawSummary->total_shopee ?? 0),
                'total_tokopedia'           => (int) ($rawSummary->total_tokopedia ?? 0),
                'total_pesanan_baru'        => (int) ($rawSummary->total_pesanan_baru ?? 0),
                'total_needs_action'        => $awaitingCount,
                'total_awaiting_appeal'     => $awaitingCount,
                'total_otw_office'          => $otwCount,
                'total_platform_review'     => $platformReviewCount,
                'total_logistics_issue'     => $logisticsIssueCount,
                'total_logistics_issue_all' => $logisticsIssueAllCount,
                'total_appeal_submitted'    => $submittedCount,
                'total_no_appeal_needed'    => $noAppealCount,
                'total_lainnya'             => (int) ($rawSummary->total_lainnya ?? 0),
            ];
        } catch (\Throwable $e) {
            $summary = [
                'total_retur'               => 0,
                'total_shopee'              => 0,
                'total_tokopedia'           => 0,
                'total_pesanan_baru'        => 0,
                'total_needs_action'        => 0,
                'total_awaiting_appeal'     => 0,
                'total_otw_office'          => 0,
                'total_platform_review'     => 0,
                'total_logistics_issue'     => 0,
                'total_logistics_issue_all' => 0,
                'total_appeal_submitted'    => 0,
                'total_no_appeal_needed'    => 0,
                'total_lainnya'             => 0,
            ];
        }

        // Ambil daftar kasus per tahap workflow secara terpisah untuk widget monitoring
        $nowStr = now()->toDateTimeString();
        try {
            $awaitingTasks = CutOffReturn::query()
                ->forStage('awaiting_appeal')
                ->orderByRaw('CASE WHEN due_date IS NOT NULL AND due_date >= ? THEN 0 ELSE 1 END ASC', [$nowStr])
                ->orderBy('due_date', 'asc')
                ->take(30)
                ->get();

            $otwTasks = CutOffReturn::query()
                ->forStage('otw_office')
                ->orderByRaw('CASE WHEN estimated_arrival_at IS NOT NULL THEN 0 ELSE 1 END ASC')
                ->orderBy('estimated_arrival_at', 'asc')
                ->take(30)
                ->get();

            $platformReviewTasks = CutOffReturn::query()
                ->forStage('platform_review')
                ->orderByDesc('updated_at')
                ->take(30)
                ->get();

            $logisticsIssueTasks = CutOffReturn::query()
                ->forStage('logistics_issue')
                ->orderByDesc('return_shipped_at')
                ->orderByDesc('id')
                ->take(120)
                ->get();

            $submittedTasks = CutOffReturn::query()
                ->forStage('appeal_submitted')
                ->orderByDesc('dispute_action_at')
                ->orderByDesc('updated_at')
                ->take(30)
                ->get();

            $this->enrichReturnItems($awaitingTasks->all());
            $this->enrichReturnItems($otwTasks->all());
            $this->enrichReturnItems($platformReviewTasks->all());
            $this->enrichReturnItems($logisticsIssueTasks->all());
            $this->enrichReturnItems($submittedTasks->all());
        } catch (\Throwable $e) {
            $awaitingTasks       = collect();
            $otwTasks            = collect();
            $platformReviewTasks = collect();
            $logisticsIssueTasks = collect();
            $submittedTasks      = collect();
        }

        $stageTasks = [
            'awaiting_appeal'  => $awaitingTasks,
            'otw_office'       => $otwTasks,
            'platform_review'  => $platformReviewTasks,
            'logistics_issue'  => $logisticsIssueTasks,
            'appeal_submitted' => $submittedTasks,
        ];

        $marketplaces = CutOffReturn::query()
            ->select('marketplace', DB::raw('count(*) as count'))
            ->whereNotNull('marketplace')
            ->where('marketplace', '!=', '')
            ->groupBy('marketplace')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($item) => [
                'name'  => (string) ($item->marketplace ?? ''),
                'count' => (int) ($item->count ?? 0),
            ])
            ->values()
            ->all();

        return Inertia::render('CutOff/Returns', [
            'returns'      => $returns,
            'filters'      => $filters,
            'summary'      => $summary,
            'disputeTasks' => $awaitingTasks,
            'stageTasks'   => $stageTasks,
            'marketplaces' => $marketplaces,
        ]);
    }

    /**
     * Tambah data retur baru secara manual.
     */
    public function store(Request $request): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $validated = $request->validate([
            'marketplace'      => ['required', 'string', 'max:50'],
            'tgl_input_mp'     => ['nullable', 'date'],
            'nama_barang_mp'   => ['required', 'string', 'max:255'],
            'jml_produk_mp'    => ['nullable', 'integer', 'min:1'],
            'no_invoice_mp'    => ['nullable', 'string', 'max:100'],
            'no_invoice_baru'  => ['nullable', 'string', 'max:100'],
            'no_retur'         => ['nullable', 'string', 'max:100'],
            'no_rj'            => ['nullable', 'string', 'max:100'],
            'tgl_rj'           => ['nullable', 'date'],
            'tgl_terima_brg'   => ['nullable', 'date'],
            'nama_barang_fisik'=> ['nullable', 'string', 'max:255'],
            'jml_brg_fisik'    => ['nullable', 'integer', 'min:0'],
            'keterangan'       => ['nullable', 'string'],
            'barcode'          => ['nullable', 'string', 'max:100'],
            'tgl_banding'      => ['nullable', 'string', 'max:100'],
            'due_date'         => ['nullable', 'date'],
            'no_pengajuan'     => ['nullable', 'string', 'max:100'],
            'no_pesanan_baru'  => ['nullable', 'string', 'max:100'],
        ]);

        $record = CutOffReturn::create($validated);

        $label = $record->no_retur ?: $record->no_invoice_mp;
        return back()->with('success', "Retur #{$label} berhasil ditambahkan.");
    }

    /**
     * Import batch data retur dari Excel (parsed di frontend via SheetJS).
     * Excel header: baris 1-3 = header/group. Data mulai baris 4.
     * Mapping: Col1=no_urut, Col2=marketplace, Col3=tgl_input_mp, Col4=nama_barang_mp,
     *          Col5=jml_produk_mp, Col6=no_invoice_mp, Col7=no_invoice_baru, Col8=no_retur,
     *          Col9=tgl_rj, Col10=tgl_terima_brg, Col11=nama_barang_fisik, Col12=jml_brg_fisik,
     *          Col13=keterangan, Col14=barcode, Col15=tgl_banding, Col16=no_pengajuan, Col17=no_pesanan_baru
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

        $rows    = $request->input('rows');
        $inserted = 0;
        $batch   = [];
        $now     = now();

        foreach ($rows as $r) {
            // Skip baris kosong (tidak ada marketplace DAN nama barang)
            if (empty($r['marketplace']) && empty($r['nama_barang_mp'])) {
                continue;
            }

            $batch[] = [
                'no_urut'           => isset($r['no_urut']) && is_numeric($r['no_urut']) ? (int) $r['no_urut'] : null,
                'marketplace'       => !empty($r['marketplace']) ? strtoupper(trim((string) $r['marketplace'])) : null,
                'tgl_input_mp'      => !empty($r['tgl_input_mp']) ? $this->parseDate($r['tgl_input_mp']) : null,
                'nama_barang_mp'    => !empty($r['nama_barang_mp']) ? trim((string) $r['nama_barang_mp']) : null,
                'jml_produk_mp'     => isset($r['jml_produk_mp']) && is_numeric($r['jml_produk_mp']) ? (int) $r['jml_produk_mp'] : 1,
                'no_invoice_mp'     => !empty($r['no_invoice_mp']) ? trim((string) $r['no_invoice_mp']) : null,
                'no_invoice_baru'   => !empty($r['no_invoice_baru']) ? trim((string) $r['no_invoice_baru']) : null,
                'no_retur'          => !empty($r['no_retur']) ? trim((string) $r['no_retur']) : null,
                'tgl_rj'            => !empty($r['tgl_rj']) ? $this->parseDate($r['tgl_rj']) : null,
                'tgl_terima_brg'    => !empty($r['tgl_terima_brg']) ? $this->parseDate($r['tgl_terima_brg']) : null,
                'nama_barang_fisik' => !empty($r['nama_barang_fisik']) ? trim((string) $r['nama_barang_fisik']) : null,
                'jml_brg_fisik'     => isset($r['jml_brg_fisik']) && is_numeric($r['jml_brg_fisik']) ? (int) $r['jml_brg_fisik'] : null,
                'keterangan'        => !empty($r['keterangan']) ? trim((string) $r['keterangan']) : null,
                'barcode'           => !empty($r['barcode']) ? trim((string) $r['barcode']) : null,
                'tgl_banding'       => !empty($r['tgl_banding']) ? trim((string) $r['tgl_banding']) : null,
                'no_pengajuan'      => !empty($r['no_pengajuan']) ? trim((string) $r['no_pengajuan']) : null,
                'no_pesanan_baru'   => !empty($r['no_pesanan_baru']) ? trim((string) $r['no_pesanan_baru']) : null,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];

            if (count($batch) >= 500) {
                CutOffReturn::insert($batch);
                $inserted += count($batch);
                $batch = [];
            }
        }

        if (!empty($batch)) {
            CutOffReturn::insert($batch);
            $inserted += count($batch);
        }

        return back()->with('success', "Berhasil mengimpor {$inserted} data retur ke dalam database.");
    }

    /**
     * Update data retur (keterangan, status banding, dll).
     */
    public function update(Request $request, CutOffReturn $cutOffReturn): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        try {
            $validated = $request->validate([
                'marketplace'       => ['nullable', 'string', 'max:50'],
                'tgl_input_mp'      => ['nullable', 'date'],
                'nama_barang_mp'    => ['nullable', 'string', 'max:255'],
                'jml_produk_mp'     => ['nullable', 'integer'],
                'no_invoice_mp'     => ['nullable', 'string', 'max:100'],
                'no_invoice_baru'   => ['nullable', 'string', 'max:100'],
                'no_retur'          => ['nullable', 'string', 'max:100'],
                'no_rj'             => ['nullable', 'string', 'max:100'],
                'tgl_rj'            => ['nullable', 'date'],
                'tgl_terima_brg'    => ['nullable', 'date'],
                'nama_barang_fisik' => ['nullable', 'string', 'max:255'],
                'jml_brg_fisik'     => ['nullable', 'integer'],
                'keterangan'        => ['nullable', 'string'],
                'barcode'           => ['nullable', 'string', 'max:100'],
                'tgl_banding'       => ['nullable', 'string', 'max:100'],
                'due_date'          => ['nullable'],
                'no_pengajuan'      => ['nullable', 'string', 'max:100'],
                'no_pesanan_baru'   => ['nullable', 'string', 'max:100'],
            ]);

            // Normalisasi nilai string kosong menjadi null agar aman untuk kolom date/integer
            foreach (['tgl_input_mp', 'tgl_rj', 'tgl_terima_brg', 'due_date', 'jml_brg_fisik', 'jml_produk_mp'] as $field) {
                if (array_key_exists($field, $validated)) {
                    if ($validated[$field] === '' || $validated[$field] === null) {
                        $validated[$field] = null;
                    } elseif ($field === 'due_date' && is_string($validated[$field])) {
                        try {
                            $validated[$field] = \Carbon\Carbon::parse($validated[$field]);
                        } catch (\Throwable) {
                            $validated[$field] = null;
                        }
                    }
                }
            }

            // Status banding MP dikelola otomatis oleh sync marketplace & aksi banding (tidak diubah manual lewat form edit)
            unset($validated['tgl_banding']);

            CutOffReturn::ensureReturnStageSchema();
            $cutOffReturn->update($validated);

            $label = $cutOffReturn->no_retur ?: $cutOffReturn->id;
            return back()->with('success', "Data retur #{$label} berhasil diperbarui.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Gagal update retur #{$cutOffReturn->id}: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return back()->with('error', "Gagal menyimpan perubahan: " . $e->getMessage());
        }
    }

    /**
     * Aksi cepat Admin untuk menandai status pengajuan banding atau diterima tanpa banding.
     */
    public function disputeAction(Request $request, CutOffReturn $cutOffReturn): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        CutOffReturn::ensureReturnStageSchema();

        $validated = $request->validate([
            'action' => ['required', 'in:appeal_submitted,no_appeal_needed,reopen'],
            'note'   => ['nullable', 'string', 'max:255'],
        ]);

        $actorName = $request->user()?->name ?? 'Admin';
        $note      = trim((string) ($validated['note'] ?? ''));
        $label     = $cutOffReturn->no_retur ?: $cutOffReturn->no_invoice_mp ?: $cutOffReturn->id;

        if ($validated['action'] === 'appeal_submitted') {
            $cutOffReturn->update([
                'dispute_action'      => 'appeal_submitted',
                'dispute_action_at'   => now(),
                'dispute_action_by'   => $actorName,
                'dispute_action_note' => $note !== '' ? $note : null,
                'needs_action'        => false,
                'tgl_banding'         => 'Sudah Banding (' . now('Asia/Jakarta')->format('d M Y') . ')',
            ]);

            return back()->with('success', "Retur #{$label} ditandai Sudah Diajukan Banding.");
        }

        if ($validated['action'] === 'no_appeal_needed') {
            $isLogisticsIssue = in_array(strtoupper((string) $cutOffReturn->return_status), CutOffReturn::LOGISTICS_ISSUE_STATUSES, true)
                || in_array(strtoupper((string) $cutOffReturn->return_logistics_status), CutOffReturn::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true);

            $updateData = [
                'dispute_action'      => 'no_appeal_needed',
                'dispute_action_at'   => now(),
                'dispute_action_by'   => $actorName,
                'dispute_action_note' => $note !== '' ? $note : ($isLogisticsIssue ? 'Barang retur logistik sudah diterima di gudang' : 'Diterima / Tidak perlu ajukan banding'),
                'needs_action'        => false,
                'tgl_banding'         => $isLogisticsIssue ? 'Barang Tiba (Logistik)' : 'Tidak Perlu Banding',
            ];

            if ($isLogisticsIssue && empty($cutOffReturn->tgl_terima_brg)) {
                $updateData['tgl_terima_brg'] = now('Asia/Jakarta')->toDateString();
            }

            $cutOffReturn->update($updateData);

            return back()->with('success', $isLogisticsIssue
                ? "Paket masalah logistik #{$label} ditandai sudah diterima di gudang."
                : "Retur #{$label} diterima tanpa perlu banding.");
        }

        $cutOffReturn->update([
            'dispute_action'      => null,
            'dispute_action_at'   => null,
            'dispute_action_by'   => null,
            'dispute_action_note' => null,
            'needs_action'        => true,
            'tgl_banding'         => null,
        ]);

        return back()->with('success', "Status banding retur #{$label} dibuka kembali ke antrean validasi.");
    }

    /**
     * Tembak API tracking marketplace (TikTok / Shopee) secara manual untuk 1 baris retur/logistik.
     */
    public function refreshTracking(Request $request, CutOffReturn $cutOffReturn): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $ok = $this->pullLiveTrackingForReturn($cutOffReturn);
        if ($ok) {
            CutOffReturn::pruneFalseLogisticsIssues();
            $label = $cutOffReturn->no_invoice_mp ?: ($cutOffReturn->no_retur ?: $cutOffReturn->id);
            return back()->with('success', "Posisi & tracking pengiriman #{$label} berhasil diperbarui langsung dari marketplace.");
        }

        return back()->with('error', 'Belum dapat mengambil tracking live (pastikan akun marketplace terhubung & no. pesanan tersedia).');
    }

    /**
     * Auto-refresh tracking kurir (cooldown 10 menit/order) untuk item Masalah Logistik aktif 7 hari
     * agar Admin langsung melihat lokasi paket terbaru saat membuka halaman.
     */
    private function autoRefreshActiveLogisticsTracking(): void
    {
        try {
            $sevenDaysAgo = now('Asia/Jakarta')->subDays(7)->startOfDay()->toDateTimeString();
            $activeRows = CutOffReturn::query()
                ->forStage('logistics_issue')
                ->where(function ($q) {
                    $q->whereNull('return_logistics_status')
                      ->orWhere('return_logistics_status', '!=', 'LOGISTICS_RETURNED_TO_SELLER');
                })
                ->where(function ($q) use ($sevenDaysAgo) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), ['LOGISTICS_RETURNING_TO_SELLER', 'LOGISTICS_LOST'])
                      ->orWhereRaw('COALESCE(return_shipped_at, tgl_rj, tgl_input_mp) >= ?', [$sevenDaysAgo]);
                })
                ->orderByDesc('id')
                ->take(8)
                ->get();

            $refreshedAny = false;
            foreach ($activeRows as $row) {
                $mp = strtoupper(trim((string) $row->marketplace));
                $orderSn = trim((string) $row->no_invoice_mp);
                if ($orderSn === '' || ! in_array($mp, ['TT', 'SH'], true)) {
                    continue;
                }

                $cdKey = "logistics_track_cd_{$mp}_{$orderSn}";
                if (Cache::has($cdKey)) {
                    continue;
                }
                Cache::put($cdKey, true, now()->addMinutes(10));

                if ($this->pullLiveTrackingForReturn($row)) {
                    $refreshedAny = true;
                }
            }

            if ($refreshedAny) {
                CutOffReturn::pruneFalseLogisticsIssues();
            }
        } catch (\Throwable) {
            // Jangan gagalkan render halaman jika API tracking marketplace sedang lambat/error
        }
    }

    private function pullLiveTrackingForReturn(CutOffReturn $row): bool
    {
        $mp = strtoupper(trim((string) $row->marketplace));
        $orderSn = trim((string) $row->no_invoice_mp);
        if ($orderSn === '') {
            return false;
        }

        try {
            if ($mp === 'TT' && class_exists(TiktokOrder::class)) {
                $order = TiktokOrder::where('order_sn', $orderSn)->first();
                $account = ($order?->tiktok_account_id ? TiktokAccount::find($order->tiktok_account_id) : null)
                    ?? TiktokAccount::whereNotNull('access_token')->where('access_token', '!=', '')->first();

                if (! $account || empty($account->access_token)) {
                    return false;
                }

                app(TiktokOrderService::class)->getTrackingInfo($account, $orderSn);
                return true;
            }

            if ($mp === 'SH' && class_exists(ShopeeOrder::class)) {
                $order = ShopeeOrder::where('order_sn', $orderSn)->first();
                $account = ($order?->shopee_account_id ? ShopeeAccount::find($order->shopee_account_id) : null)
                    ?? ShopeeAccount::whereNotNull('access_token')->where('access_token', '!=', '')->first();

                if (! $account || empty($account->access_token)) {
                    return false;
                }

                app(ShopeeOrderService::class)->getTrackingInfo($account, $orderSn, $order?->package_number ?: null);
                return true;
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Lengkapi nomer JL, SKU singkat, opsi pengiriman, dan posisi tracking terakhir dari data order marketplace.
     */
    private function enrichReturnItems(array $items): void
    {
        if (empty($items)) {
            return;
        }

        try {
            $orderNumbers = collect();
            foreach ($items as $item) {
                if (! empty($item->no_pesanan_baru)) {
                    $orderNumbers->push($item->no_pesanan_baru);
                }
                if (! empty($item->no_invoice_mp)) {
                    $orderNumbers->push($item->no_invoice_mp);
                }
            }

            if ($orderNumbers->isEmpty()) {
                return;
            }

            $uniqueOrderNums = $orderNumbers->unique()->values()->all();

            $matchedOrders = Schema::hasTable('cut_off_orders')
                ? DB::table('cut_off_orders')
                    ->whereIn('order_number', $uniqueOrderNums)
                    ->select(['order_number', 'jl_number', 'sku_utama', 'shipping_courier'])
                    ->get()
                    ->keyBy('order_number')
                : collect();

            $ttOrders = Schema::hasTable('tiktok_orders')
                ? DB::table('tiktok_orders')
                    ->whereIn('order_sn', $uniqueOrderNums)
                    ->select(['order_sn', 'shipping_carrier', 'tracking_number', 'logistics_status', 'raw_payload'])
                    ->get()
                    ->keyBy('order_sn')
                : collect();

            $shOrders = Schema::hasTable('shopee_orders')
                ? DB::table('shopee_orders')
                    ->whereIn('order_sn', $uniqueOrderNums)
                    ->select(['order_sn', 'shipping_carrier', 'tracking_number', 'logistics_status', 'raw_payload'])
                    ->get()
                    ->keyBy('order_sn')
                : collect();

            $normalizeOptionLabel = static function (?string $rawOpt, ?string $carrier): ?string {
                $opt = trim((string) $rawOpt);
                $car = trim((string) $carrier);
                $probe = strtolower($opt !== '' ? $opt : $car);
                if ($probe === '') {
                    return null;
                }
                if (str_contains($probe, 'besok') || str_contains($probe, 'next day') || str_contains($probe, 'next-day') || str_contains($probe, 'next_day')) {
                    return 'Pengiriman besok sampai';
                }
                if (str_contains($probe, 'hari yang sama') || str_contains($probe, 'same day') || str_contains($probe, 'sameday') || str_contains($probe, 'same_day')) {
                    return 'Tiba di hari yang sama';
                }
                if (str_contains($probe, 'instant') || str_contains($probe, 'instan')) {
                    return 'Instant';
                }
                if ($opt !== '') {
                    if (in_array(strtolower($opt), ['standard', 'standard delivery', 'regular'], true)) {
                        return 'Reguler';
                    }
                    if (in_array(strtolower($opt), ['economy', 'economical', 'hemat'], true)) {
                        return 'Hemat';
                    }
                    return $opt;
                }
                if (str_contains($probe, 'hemat') || str_contains($probe, 'economy')) {
                    return 'Hemat';
                }
                if (str_contains($probe, 'standard') || str_contains($probe, 'reguler') || str_contains($probe, 'reg')) {
                    return 'Reguler';
                }
                return null;
            };

            foreach ($items as $item) {
                $matched = $matchedOrders[$item->no_pesanan_baru]
                    ?? $matchedOrders[$item->no_invoice_mp]
                    ?? null;

                if (empty($item->no_invoice_baru) && $matched && ! empty($matched->jl_number)) {
                    $item->no_invoice_baru = $matched->jl_number;
                }

                if ($matched && ! empty($matched->sku_utama)) {
                    if (empty($item->nama_barang_mp) || strlen($item->nama_barang_mp) > 30 || stripos($item->nama_barang_mp, 'RECORD') !== false) {
                        $item->nama_barang_mp = $matched->sku_utama;
                    }
                }

                $mp = strtoupper(trim((string) $item->marketplace));
                $orderSn = trim((string) $item->no_invoice_mp);
                $mpOrder = $mp === 'TT'
                    ? ($ttOrders[$orderSn] ?? null)
                    : ($mp === 'SH' ? ($shOrders[$orderSn] ?? null) : ($ttOrders[$orderSn] ?? $shOrders[$orderSn] ?? null));

                if ($mpOrder) {
                    $raw = $mpOrder->raw_payload ?? null;
                    if (is_string($raw)) {
                        $raw = json_decode($raw, true);
                    }
                    $raw = is_array($raw) ? $raw : [];

                    $carrier = trim((string) ($mpOrder->shipping_carrier ?? $raw['shipping_provider'] ?? $matched?->shipping_courier ?? ''));
                    $deliveryOption = trim((string) ($raw['delivery_option_name'] ?? ''));

                    $item->shipping_carrier = $carrier !== '' ? $carrier : null;
                    $item->shipping_option  = $normalizeOptionLabel($deliveryOption, $carrier);

                    $rawEvents = is_array($raw['_tracking_events'] ?? null) ? $raw['_tracking_events'] : [];
                    $events = [];
                    foreach ($rawEvents as $ev) {
                        if (! is_array($ev)) {
                            continue;
                        }
                        $ts = (int) ($ev['update_time'] ?? $ev['time'] ?? 0);
                        $desc = trim((string) ($ev['description'] ?? $ev['desc'] ?? $ev['status'] ?? ''));
                        if ($ts <= 0 && $desc === '') {
                            continue;
                        }
                        $events[] = [
                            'update_time'           => $ts,
                            'update_time_formatted' => $ev['update_time_formatted'] ?? ($ts > 0
                                ? \Carbon\Carbon::createFromTimestamp($ts, 'Asia/Jakarta')->format('d M Y, H:i') . ' WIB'
                                : '-'),
                            'description'           => $desc !== '' ? $desc : '-',
                            'logistics_status'      => $ev['logistics_status'] ?? ($ev['stage'] ?? null),
                        ];
                    }
                    usort($events, static fn (array $a, array $b): int => $b['update_time'] <=> $a['update_time']);

                    if (! empty($events)) {
                        $item->latest_tracking_desc = $events[0]['description'];
                        $item->latest_tracking_time = $events[0]['update_time_formatted'];
                        $item->tracking_events      = array_slice($events, 0, 5);
                    }
                    if (! empty($raw['_tracking_synced_at']) && is_numeric($raw['_tracking_synced_at'])) {
                        $item->tracking_synced_at = \Carbon\Carbon::createFromTimestamp((int) $raw['_tracking_synced_at'], 'Asia/Jakarta')
                            ->format('d M, H:i') . ' WIB';
                    }
                } elseif ($matched && ! empty($matched->shipping_courier)) {
                    $item->shipping_carrier = $matched->shipping_courier;
                    $item->shipping_option  = $normalizeOptionLabel(null, (string) $matched->shipping_courier);
                }
            }
        } catch (\Throwable) {
            // Abaikan jika query order tidak tersedia
        }
    }

    /**
     * Hapus data retur (soft delete).
     */
    public function destroy(Request $request, CutOffReturn $cutOffReturn): RedirectResponse
    {
        if ($request->user() && in_array($request->user()->role?->name, ['Management', 'Direktur'])) {
            abort(403, 'Akses ditolak. Akun Direktur / Management hanya memiliki izin melihat data (read-only).');
        }

        $cutOffReturn->delete();

        $label = $cutOffReturn->no_retur ?: $cutOffReturn->id;
        return back()->with('success', "Data retur #{$label} berhasil dihapus.");
    }

    /**
     * Parse tanggal dari Excel serial number atau string biasa.
     * Excel date serial: jumlah hari sejak 1 Jan 1900.
     */
    private function parseDate($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        // Excel serial number (angka seperti 45915)
        if (is_numeric($value) && (int) $value > 40000) {
            try {
                $date = \Carbon\Carbon::createFromDate(1899, 12, 30)->addDays((int) $value);
                return $date->toDateString();
            } catch (\Exception $e) {
                return null;
            }
        }

        // String tanggal biasa
        try {
            return \Carbon\Carbon::parse((string) $value)->toDateString();
        } catch (\Exception $e) {
            return null;
        }
    }
}

