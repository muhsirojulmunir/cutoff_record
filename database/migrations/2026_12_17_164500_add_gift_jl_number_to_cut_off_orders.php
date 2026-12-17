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
            if (! Schema::hasColumn('cut_off_orders', 'gift_jl_number')) {
                $table->string('gift_jl_number', 100)->nullable()->after('gift_variant')->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cut_off_orders')) {
            return;
        }

        Schema::table('cut_off_orders', function (Blueprint $table) {
            if (Schema::hasColumn('cut_off_orders', 'gift_jl_number')) {
                $table->dropColumn('gift_jl_number');
            }
        });
    }
};
