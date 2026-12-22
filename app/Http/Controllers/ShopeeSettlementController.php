<?php

namespace App\Http\Controllers;

use App\Models\CutOffOrder;
use App\Models\ShopeeSettlement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ShopeeSettlementController extends Controller
{
    private function authorizeAccess(Request $request): void
    {
        $user = $request->user();
        $allowed = $user && (
            $user->isSuperAdmin() ||
            in_array($user->role?->name, ['Super Admin', 'PIC'], true) ||
            $user->roles->contains(fn ($r) => in_array($r->name, ['Super Admin', 'PIC'], true))
        );

        if (! $allowed) {
            abort(403, 'Hanya Super Admin dan PIC yang dapat mengakses Pelunasan SH Utama.');
        }
    }

    private function verifySyncToken(Request $request): bool
    {
        $expected = (string) config('services.cron.sync_token', env('CRON_SYNC_TOKEN', ''));
        $provided = (string) ($request->header('X-Sync-Token') ?: $request->input('secret_token') ?: $request->query('token', ''));

        return $expected !== '' && hash_equals($expected, $provided);
    }

    public function index(Request $request): Response
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $search = trim((string) $request->query('search', ''));
        $type = (string) $request->query('type', 'all');
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        // Hitung batch Penarikan Dana dari bawah ke atas (kronologis ASC)
        $allAsc = ShopeeSettlement::query()
            ->orderBy('transaction_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $batchMetaById = [];
        $runningSum = 0.0;
        $runningBruto = 0.0;
        $runningCount = 0;
        $totalInflow = 0.0;
        $totalWithdrawals = 0.0;
        $missingJlCount = 0;
        $missingBrutoCount = 0;
        $batchStartAt = null;

        foreach ($allAsc as $row) {
            $isWithdrawal = stripos((string) $row->transaction_type, 'Penarikan Dana') !== false;
            $hasOrder = ! empty($row->order_number) && $row->order_number !== '-';
            if ($hasOrder && empty($row->jl_number)) {
                $missingJlCount++;
            }
            if ($hasOrder && $row->bruto === null) {
                $missingBrutoCount++;
            }

            if ($isWithdrawal) {
                $totalWithdrawals += abs((float) $row->amount);
                $batchMetaById[$row->id] = [
                    'is_withdrawal' => true,
                    'batch_sum'     => round($runningSum, 2),
                    'batch_bruto'   => round($runningBruto, 2),
                    'batch_count'   => $runningCount,
                    'batch_diff'    => round($runningSum + (float) $row->amount, 2),
                    'batch_start'   => $batchStartAt,
                ];
                $runningSum = 0.0;
                $runningBruto = 0.0;
                $runningCount = 0;
                $batchStartAt = null;
            } else {
                if ((float) $row->amount > 0) {
                    $totalInflow += (float) $row->amount;
                }
                if ($batchStartAt === null && $row->transaction_at) {
                    $batchStartAt = $row->transaction_at->format('d-m-Y H:i');
                }
                $runningSum += (float) $row->amount;
                $runningBruto += (float) ($row->bruto ?? 0);
                $runningCount++;
            }
        }

        $query = ShopeeSettlement::query()
            ->orderBy('transaction_at', 'desc')
            ->orderBy('id', 'desc');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('jl_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('transaction_type', 'like', "%{$search}%");
            });
        }

        if ($dateFrom !== '') {
            $query->whereDate('transaction_at', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('transaction_at', '<=', $dateTo);
        }

        if ($type === 'withdrawal') {
            $query->where('transaction_type', 'like', '%Penarikan Dana%');
        } elseif ($type === 'missing_jl') {
            $query->whereNotNull('order_number')
                ->where('order_number', '!=', '-')
                ->where(function ($q) {
                    $q->whereNull('jl_number')->orWhere('jl_number', '');
                });
        } elseif ($type === 'missing_bruto') {
            $query->whereNotNull('order_number')
                ->where('order_number', '!=', '-')
                ->whereNull('bruto');
        }

        $settlements = $query->paginate(50)->withQueryString();
        $settlements->getCollection()->transform(function (ShopeeSettlement $item) use ($batchMetaById) {
            $meta = $batchMetaById[$item->id] ?? ['is_withdrawal' => false];
            $item->setAttribute('is_withdrawal', $meta['is_withdrawal']);
            $item->setAttribute('batch_sum', $meta['batch_sum'] ?? null);
            $item->setAttribute('batch_bruto', $meta['batch_bruto'] ?? null);
            $item->setAttribute('batch_count', $meta['batch_count'] ?? null);
            $item->setAttribute('batch_diff', $meta['batch_diff'] ?? null);
            $item->setAttribute('batch_start', $meta['batch_start'] ?? null);
            return $item;
        });

        return Inertia::render('PelunasanSh/Index', [
            'settlements' => $settlements,
            'summary'     => [
                'total_rows'         => $allAsc->count(),
                'total_inflow'       => round($totalInflow, 2),
                'total_withdrawals'  => round($totalWithdrawals, 2),
                'unwithdrawn_sum'    => round($runningSum, 2),
                'unwithdrawn_bruto'  => round($runningBruto, 2),
                'unwithdrawn_count'  => $runningCount,
                'missing_jl_count'   => $missingJlCount,
                'missing_bruto_count'=> $missingBrutoCount,
            ],
            'filters'     => [
                'search'    => $search,
                'type'      => $type,
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
            ],
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $validated = $request->validate([
            'rows'                    => ['required', 'array', 'min:1'],
            'rows.*.transaction_at'   => ['required', 'string'],
            'rows.*.transaction_type' => ['required', 'string'],
            'rows.*.description'      => ['nullable', 'string'],
            'rows.*.order_number'     => ['nullable', 'string'],
            'rows.*.transaction_kind' => ['nullable', 'string'],
            'rows.*.amount'           => ['required', 'numeric'],
            'rows.*.status'           => ['nullable', 'string'],
            'rows.*.ending_balance'   => ['required', 'numeric'],
        ]);

        $rows = $validated['rows'];
        $orderNumbersUpper = array_values(array_unique(array_filter(array_map(function ($r) {
            $ord = trim((string) ($r['order_number'] ?? ''));
            return ($ord !== '' && $ord !== '-') ? strtoupper($ord) : null;
        }, $rows))));

        $cutOffMap = [];
        if (! empty($orderNumbersUpper)) {
            CutOffOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNumbersUpper)
                ->get(['order_number', 'jl_number', 'piutang_debet'])
                ->each(function (CutOffOrder $c) use (&$cutOffMap) {
                    $key = strtoupper(trim((string) $c->order_number));
                    $cutOffMap[$key] = [
                        'jl_number' => ! empty($c->jl_number) ? trim((string) $c->jl_number) : null,
                        'bruto'     => $c->piutang_debet !== null ? (float) $c->piutang_debet : null,
                    ];
                });
        }

        $inserted = 0;
        $updated = 0;
        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($rows, $cutOffMap, $userId, &$inserted, &$updated) {
            foreach ($rows as $r) {
                $txAt = trim((string) $r['transaction_at']);
                $txType = trim((string) $r['transaction_type']);
                $desc = isset($r['description']) ? trim((string) $r['description']) : null;
                $rawOrder = trim((string) ($r['order_number'] ?? ''));
                $orderNumber = ($rawOrder !== '' && $rawOrder !== '-') ? $rawOrder : null;
                $amount = round((float) $r['amount'], 2);
                $endingBalance = round((float) $r['ending_balance'], 2);

                $txHash = hash('sha256', implode('|', [
                    $txAt,
                    $txType,
                    $orderNumber ?? '-',
                    number_format($amount, 2, '.', ''),
                    number_format($endingBalance, 2, '.', ''),
                ]));

                $match = $orderNumber ? ($cutOffMap[strtoupper($orderNumber)] ?? null) : null;
                $jlNumber = $match['jl_number'] ?? null;
                $bruto = $match['bruto'] ?? null;

                $existing = ShopeeSettlement::where('tx_hash', $txHash)->first();
                if ($existing) {
                    $updates = [];
                    if ($jlNumber !== null && $existing->jl_number !== $jlNumber) {
                        $updates['jl_number'] = $jlNumber;
                    }
                    if ($bruto !== null && $existing->bruto !== $bruto) {
                        $updates['bruto'] = $bruto;
                    }
                    if (! empty($updates)) {
                        $existing->update($updates);
                        $updated++;
                    }
                } else {
                    ShopeeSettlement::create([
                        'transaction_at'   => $txAt,
                        'transaction_type' => $txType,
                        'description'      => $desc,
                        'order_number'     => $orderNumber,
                        'jl_number'        => $jlNumber,
                        'bruto'            => $bruto,
                        'transaction_kind' => isset($r['transaction_kind']) ? trim((string) $r['transaction_kind']) : null,
                        'amount'           => $amount,
                        'status'           => isset($r['status']) ? trim((string) $r['status']) : null,
                        'ending_balance'   => $endingBalance,
                        'tx_hash'          => $txHash,
                        'uploaded_by'      => $userId,
                    ]);
                    $inserted++;
                }
            }
        });

        return back()->with('success', "Berhasil mengimport Pelunasan SH Utama: {$inserted} transaksi baru, {$updated} diperbarui JL/Bruto.");
    }

    public function update(Request $request, ShopeeSettlement $shopeeSettlement): RedirectResponse
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $validated = $request->validate([
            'description'  => ['nullable', 'string', 'max:500'],
            'bruto'        => ['nullable', 'numeric'],
            'bruto_revisi' => ['nullable', 'numeric'],
        ]);

        $shopeeSettlement->update($validated);

        return back()->with('success', 'Data baris pelunasan berhasil diperbarui.');
    }

    public function syncFromCutOff(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $orderNumbersUpper = ShopeeSettlement::query()
            ->whereNotNull('order_number')
            ->where('order_number', '!=', '-')
            ->pluck('order_number')
            ->map(fn ($o) => strtoupper(trim((string) $o)))
            ->unique()
            ->values()
            ->all();

        if (empty($orderNumbersUpper)) {
            return back()->with('error', 'Belum ada transaksi pesanan untuk disinkronkan.');
        }

        $cutOffMap = [];
        CutOffOrder::query()
            ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNumbersUpper)
            ->get(['order_number', 'jl_number', 'piutang_debet'])
            ->each(function (CutOffOrder $c) use (&$cutOffMap) {
                $key = strtoupper(trim((string) $c->order_number));
                $cutOffMap[$key] = [
                    'jl_number' => ! empty($c->jl_number) ? trim((string) $c->jl_number) : null,
                    'bruto'     => $c->piutang_debet !== null ? (float) $c->piutang_debet : null,
                ];
            });

        $updated = 0;
        ShopeeSettlement::query()
            ->whereNotNull('order_number')
            ->where('order_number', '!=', '-')
            ->chunkById(200, function ($chunk) use ($cutOffMap, &$updated) {
                foreach ($chunk as $row) {
                    $key = strtoupper(trim((string) $row->order_number));
                    if (! isset($cutOffMap[$key])) {
                        continue;
                    }
                    $updates = [];
                    if ($cutOffMap[$key]['jl_number'] !== null && $row->jl_number !== $cutOffMap[$key]['jl_number']) {
                        $updates['jl_number'] = $cutOffMap[$key]['jl_number'];
                    }
                    if ($cutOffMap[$key]['bruto'] !== null && (float) ($row->bruto ?? -1) !== (float) $cutOffMap[$key]['bruto']) {
                        $updates['bruto'] = $cutOffMap[$key]['bruto'];
                    }
                    if (! empty($updates)) {
                        $row->update($updates);
                        $updated++;
                    }
                }
            });

        return back()->with('success', "Sinkronisasi selesai: {$updated} baris diperbarui No. JL & Bruto dari Cut Off / Kartu Piutang.");
    }

    /**
     * Preview Kartu Piutang untuk Pelunasan SH: tampilkan hanya baris yang KOSONG atau JL/Bruto-nya KURANG SESUAI dengan Excel.
     */
    public function previewPiutang(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $validated = $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.order_number'   => ['required', 'string'],
            'items.*.jl_number'      => ['required', 'string'],
            'items.*.debet'          => ['nullable', 'numeric'],
            'items.*.gift_jl_number' => ['nullable', 'string', 'max:100'],
            'items.*.gift_debet'     => ['nullable', 'numeric'],
        ]);

        $excelByOrder = [];
        foreach ($validated['items'] as $item) {
            $key = strtoupper(trim((string) $item['order_number']));
            if ($key !== '' && ! isset($excelByOrder[$key])) {
                $excelByOrder[$key] = $item;
            }
        }
        $excelKeys = array_keys($excelByOrder);

        $relevantRows = ShopeeSettlement::query()
            ->whereNotNull('order_number')
            ->where('order_number', '!=', '')
            ->where('order_number', '!=', '-')
            ->where(function ($q) use ($excelKeys) {
                $q->whereNull('jl_number')
                    ->orWhere('jl_number', '')
                    ->orWhereNull('bruto');
                if (! empty($excelKeys)) {
                    $q->orWhereIn(DB::raw('UPPER(TRIM(order_number))'), $excelKeys);
                }
            })
            ->orderByDesc('transaction_at')
            ->get(['id', 'order_number', 'transaction_at', 'jl_number', 'bruto']);

        $grouped = [];
        foreach ($relevantRows as $row) {
            $key = strtoupper(trim((string) $row->order_number));
            if ($key === '') {
                continue;
            }
            $jlStr = ! empty(trim((string) ($row->jl_number ?? ''))) ? trim((string) $row->jl_number) : null;
            $brutoNum = $row->bruto !== null ? (float) $row->bruto : null;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'order_number'    => trim((string) $row->order_number),
                    'transaction_at'  => $row->transaction_at ? $row->transaction_at->format('Y-m-d H:i') : '-',
                    'current_jl'      => $jlStr,
                    'current_bruto'   => $brutoNum,
                    'has_empty_jl'    => $jlStr === null,
                    'has_empty_bruto' => $brutoNum === null,
                ];
            } else {
                if ($jlStr === null) {
                    $grouped[$key]['has_empty_jl'] = true;
                } elseif ($grouped[$key]['current_jl'] === null) {
                    $grouped[$key]['current_jl'] = $jlStr;
                }
                if ($brutoNum === null) {
                    $grouped[$key]['has_empty_bruto'] = true;
                } elseif ($grouped[$key]['current_bruto'] === null) {
                    $grouped[$key]['current_bruto'] = $brutoNum;
                }
            }
        }

        $matched = [];
        $unmatched = [];
        $alreadyComplete = 0;
        $totalMissingSh = 0;
        $totalMismatch = 0;

        foreach ($grouped as $key => $info) {
            $isMissingAny = $info['has_empty_jl'] || $info['has_empty_bruto'];
            if ($isMissingAny) {
                $totalMissingSh++;
            }

            if (isset($excelByOrder[$key])) {
                $ex = $excelByOrder[$key];
                $newJl = trim((string) $ex['jl_number']);
                $debetVal = isset($ex['debet']) && $ex['debet'] !== null ? (float) $ex['debet'] : null;

                $jlMismatch = ! $info['has_empty_jl'] && $info['current_jl'] !== null && $newJl !== '' && strtoupper($info['current_jl']) !== strtoupper($newJl);
                $jlStatus = $info['has_empty_jl'] && $newJl !== ''
                    ? 'empty'
                    : ($jlMismatch ? 'diff' : 'same');

                $brutoMismatch = ! $info['has_empty_bruto'] && $info['current_bruto'] !== null && $debetVal !== null && abs($info['current_bruto'] - $debetVal) >= 1;
                $brutoStatus = $info['has_empty_bruto'] && $debetVal !== null
                    ? 'empty'
                    : ($brutoMismatch ? 'diff' : 'same');

                if ($jlStatus !== 'same' || $brutoStatus !== 'same') {
                    if ($jlStatus === 'diff' || $brutoStatus === 'diff') {
                        $totalMismatch++;
                    }
                    $matched[] = [
                        'order_number'   => $info['order_number'],
                        'transaction_at' => $info['transaction_at'],
                        'current_jl'     => $info['current_jl'],
                        'current_bruto'  => $info['current_bruto'],
                        'new_jl'         => $newJl,
                        'debet'          => $debetVal,
                        'new_gift_jl'    => isset($ex['gift_jl_number']) && trim((string) $ex['gift_jl_number']) !== '' ? trim((string) $ex['gift_jl_number']) : null,
                        'gift_debet'     => isset($ex['gift_debet']) && $ex['gift_debet'] !== null ? (float) $ex['gift_debet'] : null,
                        'jl_status'      => $jlStatus,
                        'bruto_status'   => $brutoStatus,
                    ];
                } elseif ($isMissingAny) {
                    $unmatched[] = [
                        'order_number'   => $info['order_number'],
                        'transaction_at' => $info['transaction_at'],
                        'reason'         => 'Ketemu di Excel, tapi nilai Debet kosong sehingga Bruto belum bisa diisi',
                    ];
                } else {
                    $alreadyComplete++;
                }
            } elseif ($isMissingAny) {
                $missingParts = [];
                if ($info['has_empty_jl']) {
                    $missingParts[] = 'JL';
                }
                if ($info['has_empty_bruto']) {
                    $missingParts[] = 'Bruto';
                }
                $unmatched[] = [
                    'order_number'   => $info['order_number'],
                    'transaction_at' => $info['transaction_at'],
                    'reason'         => 'Masih kosong (' . implode(' & ', $missingParts) . ') dan belum ada di file Excel ini',
                ];
            }
        }

        // Urutkan baris yang "kurang sesuai" (diff) ke paling atas agar mudah dicek PIC
        usort($matched, function ($a, $b) {
            $aDiff = ($a['jl_status'] === 'diff' || $a['bruto_status'] === 'diff') ? 1 : 0;
            $bDiff = ($b['jl_status'] === 'diff' || $b['bruto_status'] === 'diff') ? 1 : 0;
            return $bDiff <=> $aDiff;
        });

        return response()->json([
            'success'          => true,
            'total_excel'      => count($excelByOrder),
            'total_missing_sh' => $totalMissingSh,
            'total_mismatch'   => $totalMismatch,
            'already_complete' => $alreadyComplete,
            'total_matched'    => count($matched),
            'total_unmatched'  => count($unmatched),
            'matched'          => $matched,
            'unmatched'        => $unmatched,
        ]);
    }

    /**
     * Terapkan No. JL & Bruto untuk baris Pelunasan SH (dan Cut Off) yang kosong atau dikoreksi.
     */
    public function importPiutang(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        ShopeeSettlement::ensureSchema();

        $validated = $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.order_number'   => ['required', 'string'],
            'items.*.jl_number'      => ['required', 'string'],
            'items.*.debet'          => ['nullable', 'numeric'],
            'items.*.gift_jl_number' => ['nullable', 'string', 'max:100'],
        ]);

        $items = $validated['items'];
        $updatedCutOff = false;

        DB::transaction(function () use ($items, &$updatedCutOff) {
            foreach ($items as $item) {
                $orderNumber = strtoupper(trim((string) $item['order_number']));
                $jlNumber = trim((string) $item['jl_number']);
                $debet = isset($item['debet']) && $item['debet'] !== null ? (float) $item['debet'] : null;
                $giftJl = isset($item['gift_jl_number']) && trim((string) $item['gift_jl_number']) !== ''
                    ? trim((string) $item['gift_jl_number'])
                    : null;

                ShopeeSettlement::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                    ->where(fn ($q) => $q->whereNull('jl_number')->orWhere('jl_number', '!=', $jlNumber))
                    ->update(['jl_number' => $jlNumber]);

                if ($debet !== null) {
                    ShopeeSettlement::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                        ->where(fn ($q) => $q->whereNull('bruto')->orWhere('bruto', '!=', $debet))
                        ->update(['bruto' => $debet]);
                }

                $coCols = ['jl_number' => $jlNumber];
                if ($debet !== null) {
                    $coCols['piutang_debet'] = $debet;
                }
                if ($giftJl !== null) {
                    $coCols['gift_jl_number'] = $giftJl;
                }
                $coAffected = CutOffOrder::whereRaw('UPPER(TRIM(order_number)) = ?', [$orderNumber])
                    ->update($coCols);
                if ($coAffected > 0) {
                    $updatedCutOff = true;
                }
            }
        });

        if ($updatedCutOff) {
            CutOffOrder::bumpCacheVersion();
        }

        return back()->with('success', 'Berhasil memperbarui/melengkapi No. JL & Bruto untuk ' . count($items) . ' pesanan di Pelunasan SH.');
    }

    public function exportForSheet(Request $request): JsonResponse
    {
        if (! $this->verifySyncToken($request)) {
            return response()->json(['status' => 'error', 'message' => 'Token keamanan tidak valid.'], 403);
        }

        ShopeeSettlement::ensureSchema();
        $days = max(1, min(90, (int) $request->query('days', 45)));
        $since = now('Asia/Jakarta')->subDays($days)->startOfDay()->format('Y-m-d H:i:s');

        $rowsAsc = ShopeeSettlement::query()
            ->where('transaction_at', '>=', $since)
            ->orderBy('transaction_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Hitung batch Penarikan Dana dari bawah ke atas (kronologis ASC)
        $batchSumById = [];
        $runningSum = 0.0;
        foreach ($rowsAsc as $r) {
            $isWithdrawal = stripos((string) $r->transaction_type, 'Penarikan Dana') !== false;
            if ($isWithdrawal) {
                $batchSumById[$r->id] = round($runningSum, 2);
                $runningSum = 0.0;
            } else {
                $runningSum += (float) $r->amount;
            }
        }

        // Ambil live JL & Debet Kartu Piutang dari cut_off_orders
        $orderNos = $rowsAsc->pluck('order_number')->filter(fn ($o) => ! empty($o) && $o !== '-')->map(fn ($o) => strtoupper(trim((string) $o)))->unique()->values()->all();
        $cutOffMap = [];
        if (! empty($orderNos)) {
            CutOffOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(order_number))'), $orderNos)
                ->get(['order_number', 'jl_number', 'piutang_debet'])
                ->each(function (CutOffOrder $c) use (&$cutOffMap) {
                    $cutOffMap[strtoupper(trim((string) $c->order_number))] = [
                        'jl_number' => ! empty($c->jl_number) ? trim((string) $c->jl_number) : '',
                        'bruto'     => $c->piutang_debet !== null ? (float) $c->piutang_debet : null,
                    ];
                });
        }

        // Keluarkan dalam urutan DESC (terbaru di atas -> terlama di bawah, persis seperti sheet)
        $formatted = [];
        foreach ($rowsAsc->reverse() as $r) {
            $ord = trim((string) ($r->order_number ?? ''));
            $co = ($ord !== '' && $ord !== '-') ? ($cutOffMap[strtoupper($ord)] ?? null) : null;
            $isWithdrawal = stripos((string) $r->transaction_type, 'Penarikan Dana') !== false;

            $formatted[] = [
                'tx_hash'         => $r->tx_hash,
                'tgl'             => $r->transaction_at ? $r->transaction_at->format('Y-m-d H:i:s') : '',
                'tipe_transaksi'  => (string) $r->transaction_type,
                'deskripsi'       => (string) ($r->description ?? ''),
                'no_pesanan'      => $ord !== '' ? $ord : '-',
                'jl'              => $co['jl_number'] ?? (string) ($r->jl_number ?? ''),
                'bruto'           => $co['bruto'] ?? $r->bruto,
                'jenis_transaksi' => (string) ($r->transaction_kind ?? ''),
                'jumlah'          => (float) $r->amount,
                'status'          => (string) ($r->status ?? ''),
                'saldo_akhir'     => (float) $r->ending_balance,
                'is_withdrawal'   => $isWithdrawal,
                'batch_sum'       => $batchSumById[$r->id] ?? null,
            ];
        }

        return response()->json([
            'status'          => 'success',
            'total_rows'      => count($formatted),
            'unwithdrawn_sum' => round($runningSum, 2),
            'rows'            => $formatted,
        ]);
    }
}
