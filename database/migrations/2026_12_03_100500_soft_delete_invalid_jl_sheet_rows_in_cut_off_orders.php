<?php

use App\Models\CutOffOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soft-delete baris nyasar di cut_off_orders akibat paste kolom tergeser dari Google Sheet
     * (misal No. JL masuk ke kolom order_number atau angka urutan "1" masuk ke kolom channel).
     */
    public function up(): void
    {
        if (! Schema::hasTable('cut_off_orders') || ! Schema::hasColumn('cut_off_orders', 'deleted_at')) {
            return;
        }

        $now = now('Asia/Jakarta')->format('Y-m-d H:i:s');

        $affected = DB::table('cut_off_orders')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->where('order_number', 'like', 'JL/%')
                    ->orWhere('order_number', 'like', 'JL-%')
                    ->orWhere('order_number', 'like', 'TEST-%')
                    ->orWhereIn('channel', ['1', '0']);
            })
            ->update(['deleted_at' => $now]);

        if ($affected > 0) {
            CutOffOrder::bumpCacheVersion();
        }
    }

    public function down(): void
    {
        // Tidak memulihkan baris invalid secara otomatis.
    }
};
