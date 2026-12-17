<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cut_off_orders')) {
            return;
        }

        Schema::table('cut_off_orders', function (Blueprint $table) {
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
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cut_off_orders')) {
            return;
        }

        Schema::table('cut_off_orders', function (Blueprint $table) {
            foreach (['gift_variant', 'gift_sku', 'gift_name', 'gift_enabled'] as $col) {
                if (Schema::hasColumn('cut_off_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
