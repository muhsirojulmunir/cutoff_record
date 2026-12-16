<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ShopeeSettlement extends Model
{
    protected $fillable = [
        'transaction_at',
        'transaction_type',
        'description',
        'order_number',
        'jl_number',
        'bruto',
        'bruto_revisi',
        'transaction_kind',
        'amount',
        'status',
        'ending_balance',
        'tx_hash',
        'uploaded_by',
    ];

    protected $casts = [
        'transaction_at' => 'datetime',
        'bruto'          => 'float',
        'bruto_revisi'   => 'float',
        'amount'         => 'float',
        'ending_balance' => 'float',
    ];

    public static function ensureSchema(): void
    {
        if (Schema::hasTable('cut_off_orders') && ! Schema::hasColumn('cut_off_orders', 'piutang_debet')) {
            Schema::table('cut_off_orders', function (Blueprint $table) {
                $table->decimal('piutang_debet', 15, 2)->nullable()->after('jl_number');
            });
        }

        if (! Schema::hasTable('shopee_settlements')) {
            Schema::create('shopee_settlements', function (Blueprint $table) {
                $table->id();
                $table->dateTime('transaction_at')->index();
                $table->string('transaction_type', 120);
                $table->string('description', 500)->nullable();
                $table->string('order_number', 100)->nullable()->index();
                $table->string('jl_number', 80)->nullable();
                $table->decimal('bruto', 15, 2)->nullable();
                $table->decimal('bruto_revisi', 15, 2)->nullable();
                $table->string('transaction_kind', 60)->nullable();
                $table->decimal('amount', 15, 2)->default(0);
                $table->string('status', 60)->nullable();
                $table->decimal('ending_balance', 15, 2)->default(0);
                $table->string('tx_hash', 64)->unique();
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->timestamps();
            });
        }
    }
}
