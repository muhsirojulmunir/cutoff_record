<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cut_off_orders') || ! Schema::hasColumn('cut_off_orders', 'processed_at')) {
            return;
        }

        // Pulihkan processed_at pada pesanan Shopee/TikTok yang tertimpa tanggal hari berikutnya
        // (misalnya akibat edit/sync sheet) menggunakan waktu shipping_arranged_at asli.
        $sources = [
            ['table' => 'shopee_orders', 'channel' => 'SH'],
            ['table' => 'tiktok_orders', 'channel' => 'TT'],
        ];

        foreach ($sources as $src) {
            if (! Schema::hasTable($src['table'])) {
                continue;
            }

            $arrangedMap = DB::table($src['table'])
                ->whereNotNull('shipping_arranged_at')
                ->pluck('shipping_arranged_at', 'order_sn');

            if ($arrangedMap->isEmpty()) {
                continue;
            }

            DB::table('cut_off_orders')
                ->whereNull('deleted_at')
                ->where('channel', $src['channel'])
                ->whereNotNull('processed_at')
                ->select(['id', 'order_number', 'processed_at'])
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($arrangedMap) {
                    foreach ($rows as $row) {
                        $arrangedRaw = $arrangedMap->get($row->order_number);
                        if (! $arrangedRaw) {
                            continue;
                        }

                        try {
                            $arrangedDt  = Carbon::parse($arrangedRaw, 'Asia/Jakarta');
                            $processedDt = Carbon::parse($row->processed_at, 'Asia/Jakarta');

                            // Jika tanggal processed_at meloncat ke hari setelah shipping_arranged_at, pulihkan!
                            if ($processedDt->toDateString() > $arrangedDt->toDateString()) {
                                DB::table('cut_off_orders')
                                    ->where('id', $row->id)
                                    ->update(['processed_at' => $arrangedDt->format('Y-m-d H:i:s')]);
                            }
                        } catch (\Throwable) {
                            continue;
                        }
                    }
                });
        }

        if (class_exists(\App\Models\CutOffOrder::class)) {
            \App\Models\CutOffOrder::bumpCacheVersion();
        }
    }

    public function down(): void
    {
        // Tidak ada rollback untuk perbaikan data historis timestamp
    }
};
