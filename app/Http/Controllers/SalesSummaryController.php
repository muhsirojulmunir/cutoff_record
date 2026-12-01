<?php

namespace App\Http\Controllers;

use App\Models\CutOffOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SalesSummaryController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $isSuperAdmin = $user && (
            (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())
            || ($user->role && $user->role->name === 'Super Admin')
        );

        if (! $isSuperAdmin) {
            abort(403, 'Hanya Super Admin yang dapat mengakses halaman Sales Summary.');
        }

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

        $channelBreakdown = (clone $validQuery)
            ->select(
                DB::raw("COALESCE(NULLIF(TRIM(channel), ''), 'LAINNYA') as channel"),
                DB::raw('COUNT(*) as orders'),
                DB::raw('COALESCE(SUM(qty), 0) as qty'),
                DB::raw('COALESCE(SUM(est_net_income), 0) as omset'),
                DB::raw('COALESCE(SUM(marketplace_net_payout), 0) as net_payout')
            )
            ->groupBy('channel')
            ->orderByDesc('omset')
            ->get()
            ->map(function ($row) use ($totalOmset) {
                $omset = (float) $row->omset;
                return [
                    'channel'       => (string) $row->channel,
                    'orders'        => (int) $row->orders,
                    'qty'           => (int) $row->qty,
                    'omset'         => $omset,
                    'net_payout'    => (float) $row->net_payout,
                    'share_percent' => $totalOmset > 0 ? round(($omset / $totalOmset) * 100, 1) : 0,
                ];
            })
            ->values()
            ->toArray();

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

        $courierBreakdown = (clone $validQuery)
            ->select(
                DB::raw("COALESCE(NULLIF(TRIM(shipping_courier), ''), 'Tanpa Ekspedisi') as courier"),
                DB::raw('COUNT(*) as orders'),
                DB::raw('COALESCE(SUM(qty), 0) as qty'),
                DB::raw('COALESCE(SUM(est_net_income), 0) as omset')
            )
            ->groupBy('courier')
            ->orderByDesc('orders')
            ->limit(8)
            ->get()
            ->map(fn ($row) => [
                'courier' => (string) $row->courier,
                'orders'  => (int) $row->orders,
                'qty'     => (int) $row->qty,
                'omset'   => (float) $row->omset,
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
            'summary'          => $summary,
            'channelBreakdown' => $channelBreakdown,
            'dailyBreakdown'   => $dailyBreakdown,
            'topProducts'      => $topProducts,
            'courierBreakdown' => $courierBreakdown,
        ]);
    }
}
