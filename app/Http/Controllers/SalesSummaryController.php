<?php

namespace App\Http\Controllers;

use App\Models\CutOffOrder;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class SalesSummaryController extends Controller
{
    public function index(Request $request): Response
    {
        Role::ensureReportPermissionsExist();
        Gate::authorize('reports.sales_summary');

        Carbon::setLocale('id');
        $now = Carbon::now('Asia/Jakarta');

        $dateFrom = trim((string) $request->input('date_from', $now->copy()->startOfMonth()->toDateString()));
        $dateTo   = trim((string) $request->input('date_to', $now->toDateString()));
        $channel  = strtoupper(trim((string) $request->input('channel', 'ALL')));
        $search   = trim((string) $request->input('search', ''));

        if ($dateFrom === '') {
            $dateFrom = $now->copy()->startOfMonth()->toDateString();
        }
        if ($dateTo === '') {
            $dateTo = $now->toDateString();
        }
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $startAt = $dateFrom . ' 00:00:00';
        $endAt   = $dateTo . ' 23:59:59';

        $baseQuery = CutOffOrder::query()
            ->onlyProcessed()
            ->where(function ($q) use ($startAt, $endAt) {
                $q->where(function ($p) use ($startAt, $endAt) {
                    $p->whereNotNull('processed_at')
                      ->where('processed_at', '>=', $startAt)
                      ->where('processed_at', '<=', $endAt);
                })->orWhere(function ($o) use ($startAt, $endAt) {
                    $o->whereNull('processed_at')
                      ->where('order_date', '>=', $startAt)
                      ->where('order_date', '<=', $endAt);
                });
            });

        if ($channel !== '' && $channel !== 'ALL') {
            $baseQuery->where(function ($q) use ($channel) {
                $q->where('channel', $channel)
                  ->orWhere('channel', 'like', $channel . '%');
            });
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseQuery->where(function ($q) use ($like) {
                $q->where('sku_utama', 'like', $like)
                  ->orWhere('product_name', 'like', $like)
                  ->orWhere('order_number', 'like', $like);
            });
        }

        // Hitung total batal & retur sebelum filter valid sales
        $statusStats = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as gross_orders,
                COUNT(CASE WHEN order_status LIKE '%Batal%' OR order_status LIKE '%Cancel%' THEN 1 END) as cancelled_orders,
                COUNT(CASE WHEN order_status LIKE '%RJ%' OR order_status LIKE '%Retur%' THEN 1 END) as return_orders
            ")
            ->first();

        $validQuery = (clone $baseQuery)->where(function ($q) {
            $q->whereNull('order_status')
              ->orWhere(function ($sub) {
                  $sub->where('order_status', 'not like', '%Batal%')
                      ->where('order_status', 'not like', '%Cancel%')
                      ->where('order_status', 'not like', '%Belum Bayar%')
                      ->where('order_status', 'not like', '%Tertahan%')
                      ->where('order_status', 'not like', '%RJ%')
                      ->where('order_status', 'not like', '%Retur%');
              });
        });

        $kpiRow = (clone $validQuery)
            ->selectRaw('
                COUNT(*) as total_orders,
                COALESCE(SUM(qty), 0) as total_qty,
                COALESCE(SUM(est_net_income), 0) as total_omset,
                COALESCE(SUM(marketplace_net_payout), 0) as total_net_payout
            ')
            ->first();

        $totalOrders    = (int) ($kpiRow?->total_orders ?? 0);
        $totalQty       = (int) ($kpiRow?->total_qty ?? 0);
        $totalOmset     = (float) ($kpiRow?->total_omset ?? 0);
        $totalNetPayout = (float) ($kpiRow?->total_net_payout ?? 0);

        $summary = [
            'total_orders'     => $totalOrders,
            'total_qty'        => $totalQty,
            'total_omset'      => $totalOmset,
            'total_net_payout' => $totalNetPayout,
            'avg_order_value'  => $totalOrders > 0 ? round($totalOmset / $totalOrders, 0) : 0,
            'gross_orders'     => (int) ($statusStats?->gross_orders ?? 0),
            'cancelled_orders' => (int) ($statusStats?->cancelled_orders ?? 0),
            'return_orders'    => (int) ($statusStats?->return_orders ?? 0),
        ];

        $hppBySkuLower = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('products')) {
            $productRows = DB::table('products')
                ->leftJoin('product_hpps', 'products.id', '=', 'product_hpps.product_id')
                ->select(
                    'products.sku',
                    DB::raw('COALESCE(product_hpps.hpp, products.purchase_price, 0) as unit_hpp')
                )
                ->whereNotNull('products.sku')
                ->where('products.sku', '!=', '')
                ->get();

            foreach ($productRows as $pr) {
                $k = strtolower(trim((string) $pr->sku));
                if ($k !== '') {
                    $hppBySkuLower[$k] = (float) $pr->unit_hpp;
                }
            }
        }

        $shopeeStore = \Illuminate\Support\Facades\Schema::hasTable('shopee_accounts')
            ? DB::table('shopee_accounts')->orderBy('id')->value('account_name')
            : null;
        $tiktokStore = \Illuminate\Support\Facades\Schema::hasTable('tiktok_accounts')
            ? DB::table('tiktok_accounts')->orderBy('id')->value('account_name')
            : null;

        $resolveStoreName = static function (?string $ch) use ($shopeeStore, $tiktokStore): string {
            $up = strtoupper(trim((string) $ch));
            if ($up === 'SH' || str_starts_with($up, 'SH')) {
                return $shopeeStore ? "Shopee — {$shopeeStore}" : 'Shopee (SH)';
            }
            if ($up === 'TT' || str_starts_with($up, 'TT')) {
                return $tiktokStore ? "TikTok Shop — {$tiktokStore}" : 'TikTok Shop (TT)';
            }
            return $up !== '' ? $up : 'LAINNYA';
        };

        $storeBuckets = [];
        $rawOrders = (clone $baseQuery)
            ->select(['channel', 'order_number', 'sku_utama', 'qty', 'est_net_income', 'order_status', 'financial_breakdown'])
            ->cursor();

        foreach ($rawOrders as $row) {
            $status = (string) ($row->order_status ?? '');
            if (
                stripos($status, 'Batal') !== false
                || stripos($status, 'Cancel') !== false
                || stripos($status, 'Belum Bayar') !== false
                || stripos($status, 'Tertahan') !== false
            ) {
                continue;
            }

            $storeName = $resolveStoreName($row->channel);
            if (! isset($storeBuckets[$storeName])) {
                $storeBuckets[$storeName] = [
                    'store_name'       => $storeName,
                    'invoices'         => [],
                    'total_quantity'   => 0,
                    'total_price'      => 0.0,
                    'total_discount'   => 0.0,
                    'total_hpp'        => 0.0,
                    'total_return'     => 0.0,
                    'total_hpp_return' => 0.0,
                    'total_fo'         => 0.0,
                ];
            }

            $qty = max(0, (int) $row->qty);
            $skuLower = strtolower(trim((string) ($row->sku_utama ?? '')));
            $unitHpp = $skuLower !== '' ? ($hppBySkuLower[$skuLower] ?? 0.0) : 0.0;
            $rowHpp = $unitHpp * $qty;

            $fb = is_array($row->financial_breakdown) ? $row->financial_breakdown : [];
            if (! empty($fb['manual_override'])) {
                $rowPrice = (float) ($row->est_net_income ?? 0);
                $rowDiscount = 0.0;
            } else {
                $rowPrice = ((float) ($fb['subtotal_order'] ?? 0) > 0)
                    ? (float) $fb['subtotal_order']
                    : (float) ($row->est_net_income ?? 0);
                $rowDiscount = (float) ($fb['voucher_total'] ?? 0);
            }

            $isReturn = stripos($status, 'RJ') !== false || stripos($status, 'Retur') !== false;
            if ($isReturn) {
                $storeBuckets[$storeName]['total_return'] += $rowPrice;
                $storeBuckets[$storeName]['total_hpp_return'] += $rowHpp;
            } else {
                $ordNo = trim((string) ($row->order_number ?? ''));
                if ($ordNo !== '') {
                    $storeBuckets[$storeName]['invoices'][$ordNo] = true;
                }
                $storeBuckets[$storeName]['total_quantity'] += $qty;
                $storeBuckets[$storeName]['total_price'] += $rowPrice;
                $storeBuckets[$storeName]['total_discount'] += $rowDiscount;
                $storeBuckets[$storeName]['total_hpp'] += $rowHpp;
            }
        }

        $storeSummary = array_values(array_map(static function (array $b): array {
            $totalPrice     = round($b['total_price'], 2);
            $totalDiscount  = round($b['total_discount'], 2);
            $totalHpp       = round($b['total_hpp'], 2);
            $totalReturn    = round($b['total_return'], 2);
            $totalHppReturn = round($b['total_hpp_return'], 2);
            $totalFo        = round($b['total_fo'], 2);
            $biayaAdmin     = round(0.07 * max(0.0, $totalPrice - $totalDiscount - $totalReturn), 2);
            $totalAkhir     = round($totalPrice - $totalDiscount - $totalReturn - $totalFo - $biayaAdmin, 2);
            $hppAkhir       = round($totalHpp - $totalHppReturn, 2);
            $selisih        = round($totalAkhir - $hppAkhir, 2);
            $margin         = $totalAkhir > 0 ? round(($selisih / $totalAkhir) * 100, 2) : 0.0;

            return [
                'store_name'       => $b['store_name'],
                'total_invoice'    => count($b['invoices']),
                'total_quantity'   => (int) $b['total_quantity'],
                'total_price'      => $totalPrice,
                'total_discount'   => $totalDiscount,
                'total_hpp'        => $totalHpp,
                'total_return'     => $totalReturn,
                'total_hpp_return' => $totalHppReturn,
                'total_fo'         => $totalFo,
                'biaya_admin'      => $biayaAdmin,
                'total_akhir'      => $totalAkhir,
                'hpp_akhir'        => $hppAkhir,
                'selisih'          => $selisih,
                'margin'           => $margin,
            ];
        }, $storeBuckets));

        usort($storeSummary, static fn (array $a, array $b): int => $b['total_akhir'] <=> $a['total_akhir']);

        $dailyBreakdown = (clone $validQuery)
            ->select(
                DB::raw('DATE(COALESCE(processed_at, order_date)) as date'),
                DB::raw('COUNT(*) as orders'),
                DB::raw('COALESCE(SUM(qty), 0) as qty'),
                DB::raw('COALESCE(SUM(est_net_income), 0) as omset'),
                DB::raw('COALESCE(SUM(marketplace_net_payout), 0) as net_payout')
            )
            ->groupBy('date')
            ->orderByDesc('date')
            ->limit(60)
            ->get()
            ->map(fn ($row) => [
                'date'       => (string) $row->date,
                'orders'     => (int) $row->orders,
                'qty'        => (int) $row->qty,
                'omset'      => (float) $row->omset,
                'net_payout' => (float) $row->net_payout,
            ])
            ->values()
            ->toArray();

        $topProducts = (clone $validQuery)
            ->select(
                'sku_utama',
                DB::raw("MAX(NULLIF(TRIM(product_name), '')) as product_name"),
                DB::raw('COUNT(*) as orders'),
                DB::raw('COALESCE(SUM(qty), 0) as qty'),
                DB::raw('COALESCE(SUM(est_net_income), 0) as omset'),
                DB::raw('COALESCE(SUM(marketplace_net_payout), 0) as net_payout')
            )
            ->whereNotNull('sku_utama')
            ->where('sku_utama', '!=', '')
            ->groupBy('sku_utama')
            ->orderByDesc('qty')
            ->orderByDesc('omset')
            ->limit(25)
            ->get()
            ->map(fn ($row, int $idx) => [
                'rank'         => $idx + 1,
                'sku'          => (string) $row->sku_utama,
                'product_name' => (string) ($row->product_name ?: $row->sku_utama),
                'orders'       => (int) $row->orders,
                'qty'          => (int) $row->qty,
                'omset'        => (float) $row->omset,
                'net_payout'   => (float) $row->net_payout,
            ])
            ->values()
            ->toArray();

        return Inertia::render('Reports/SalesSummary', [
            'filters' => [
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
                'channel'   => $channel,
                'search'    => $search,
            ],
            'summary'        => $summary,
            'storeSummary'   => $storeSummary,
            'dailyBreakdown' => $dailyBreakdown,
            'topProducts'    => $topProducts,
        ]);
    }
}
