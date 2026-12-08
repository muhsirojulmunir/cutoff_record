<?php

namespace App\Services;

use App\Models\CutOffOrder;
use App\Models\ShopeeOrder;
use App\Models\TiktokOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class InstantOrderAlertService
{
    /**
     * Ambil ringkasan pesanan Instan / Sameday yang belum diproses (Shopee & TikTok).
     *
     * @return array{
     *   total: int,
     *   shopee_count: int,
     *   tiktok_count: int,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public function getPendingSummary(): array
    {
        $cacheVer = CutOffOrder::getCacheVersion();
        $compute = fn (): array => $this->queryPendingSummary();

        if (app()->runningUnitTests()) {
            return $compute();
        }

        try {
            return Cache::store('file')->remember(
                "instant_order_alerts_v2_{$cacheVer}",
                15,
                $compute
            );
        } catch (\Throwable) {
            return $compute();
        }
    }

    /**
     * @return array{
     *   total: int,
     *   shopee_count: int,
     *   tiktok_count: int,
     *   items: array<int, array<string, mixed>>
     * }
     */
    private function queryPendingSummary(): array
    {
        $shopeeCount = 0;
        $tiktokCount = 0;
        $combined = [];

        if (Schema::hasTable('shopee_orders')) {
            $shopeeBase = ShopeeOrder::query()
                ->whereIn('order_status', ['READY_TO_SHIP', 'RETRY_SHIP'])
                ->whereNull('shipping_arranged_at')
                ->forOrderType(ShopeeOrder::ORDERTYPE_INSTANT);

            $shopeeCount = (clone $shopeeBase)->count();
            if ($shopeeCount > 0) {
                $rows = (clone $shopeeBase)
                    ->orderByRaw('CASE WHEN ship_by_date IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('ship_by_date', 'asc')
                    ->orderBy('order_created_at', 'asc')
                    ->limit(6)
                    ->get([
                        'order_sn',
                        'buyer_username',
                        'shipping_carrier',
                        'items_json',
                        'order_created_at',
                        'ship_by_date',
                    ]);

                foreach ($rows as $row) {
                    $combined[] = $this->formatAlertItem('shopee', $row);
                }
            }
        }

        if (Schema::hasTable('tiktok_orders')) {
            $tiktokBase = TiktokOrder::query()
                ->whereIn('order_status', ['AWAITING_SHIPMENT', 'RETRY_SHIP'])
                ->whereNull('shipping_arranged_at')
                ->forOrderType(TiktokOrder::ORDERTYPE_INSTANT);

            $tiktokCount = (clone $tiktokBase)->count();
            if ($tiktokCount > 0) {
                $rows = (clone $tiktokBase)
                    ->orderByRaw('CASE WHEN ship_by_date IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('ship_by_date', 'asc')
                    ->orderBy('order_created_at', 'asc')
                    ->limit(6)
                    ->get([
                        'order_sn',
                        'buyer_username',
                        'shipping_carrier',
                        'items_json',
                        'order_created_at',
                        'ship_by_date',
                    ]);

                foreach ($rows as $row) {
                    $combined[] = $this->formatAlertItem('tiktok', $row);
                }
            }
        }

        usort($combined, static function (array $a, array $b): int {
            $aDeadline = $a['sort_ts'] ?? PHP_INT_MAX;
            $bDeadline = $b['sort_ts'] ?? PHP_INT_MAX;
            if ($aDeadline !== $bDeadline) {
                return $aDeadline <=> $bDeadline;
            }

            return ($a['created_ts'] ?? PHP_INT_MAX) <=> ($b['created_ts'] ?? PHP_INT_MAX);
        });

        $items = array_map(static function (array $entry): array {
            unset($entry['sort_ts'], $entry['created_ts']);

            return $entry;
        }, array_slice($combined, 0, 6));

        return [
            'total'        => $shopeeCount + $tiktokCount,
            'shopee_count' => $shopeeCount,
            'tiktok_count' => $tiktokCount,
            'items'        => $items,
        ];
    }

    /**
     * @param  ShopeeOrder|TiktokOrder  $order
     * @return array<string, mixed>
     */
    private function formatAlertItem(string $channel, ShopeeOrder|TiktokOrder $order): array
    {
        $items = is_array($order->items_json) ? $order->items_json : [];

        $lineItems = [];
        $totalQty = 0;
        foreach ($items as $it) {
            if (! is_array($it)) {
                continue;
            }
            $sku = trim((string) (
                $it['model_sku']
                ?? $it['item_sku']
                ?? $it['seller_sku']
                ?? $it['sku']
                ?? ''
            ));
            $name = trim((string) (
                $it['item_name']
                ?? $it['product_name']
                ?? $it['name']
                ?? ''
            ));
            $variant = trim((string) (
                $it['model_name']
                ?? $it['variation_name']
                ?? $it['sku_name']
                ?? $it['variation']
                ?? ''
            ));
            $qty = max(1, (int) ($it['model_quantity_purchased'] ?? $it['quantity'] ?? $it['qty'] ?? 1));
            $totalQty += $qty;

            $lineItems[] = [
                'sku'       => $sku !== '' ? $sku : null,
                'name'      => $name !== '' ? $name : ('Pesanan ' . strtoupper($channel)),
                'variation' => $variant !== '' ? $variant : null,
                'qty'       => $qty,
            ];
        }

        if ($totalQty === 0) {
            $totalQty = 1;
        }

        $firstLine = $lineItems[0] ?? null;
        $productSummary = $firstLine ? $firstLine['name'] : ('Pesanan ' . strtoupper($channel));
        if ($firstLine && ! empty($firstLine['variation'])) {
            $productSummary .= ' · ' . $firstLine['variation'];
        }
        if (count($lineItems) > 1) {
            $productSummary .= ' (+' . (count($lineItems) - 1) . ' item)';
        }

        $createdIso = $order->order_created_at
            ? Carbon::parse($order->order_created_at)->toIso8601String()
            : null;
        $shipByIso = $order->ship_by_date
            ? Carbon::parse($order->ship_by_date)->toIso8601String()
            : null;

        $basePath = $channel === 'tiktok' ? '/tiktok-orders' : '/shopee-orders';
        $processUrl = $basePath . '?' . http_build_query([
            'tab'        => 'to_ship',
            'sub_tab'    => 'unprocessed',
            'order_type' => 'instant',
            'search'     => (string) $order->order_sn,
        ]);

        return [
            'channel'          => $channel,
            'order_sn'         => (string) $order->order_sn,
            'buyer_username'   => $order->buyer_username ? (string) $order->buyer_username : null,
            'shipping_carrier' => $order->shipping_carrier ? (string) $order->shipping_carrier : 'Instan',
            'sku'              => $firstLine['sku'] ?? null,
            'product_summary'  => $productSummary,
            'line_items'       => array_slice($lineItems, 0, 5),
            'total_qty'        => $totalQty,
            'order_created_at' => $createdIso,
            'ship_by_date'     => $shipByIso,
            'process_url'      => $processUrl,
            'sort_ts'          => $order->ship_by_date ? Carbon::parse($order->ship_by_date)->getTimestamp() : PHP_INT_MAX,
            'created_ts'       => $order->order_created_at ? Carbon::parse($order->order_created_at)->getTimestamp() : PHP_INT_MAX,
        ];
    }
}
