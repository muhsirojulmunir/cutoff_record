<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SheetChangeApproval extends Model
{
    public static function ensureTable(): void
    {
        if (Schema::hasTable('sheet_change_approvals')) {
            return;
        }

        Schema::create('sheet_change_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cut_off_order_id')->nullable()->index();
            $table->string('order_number', 100)->index();
            $table->string('channel', 40)->nullable();
            $table->date('order_date')->nullable();
            $table->string('action_type', 20)->default('update');
            $table->string('edited_column', 16)->nullable();
            $table->string('source', 40)->default('manual_edit');
            $table->json('payload');
            $table->json('diff')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 255)->nullable();
            $table->timestamps();
        });
    }
    protected $fillable = [
        'cut_off_order_id',
        'order_number',
        'channel',
        'order_date',
        'action_type',
        'edited_column',
        'source',
        'payload',
        'diff',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected $casts = [
        'order_date'  => 'date',
        'payload'     => 'array',
        'diff'        => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function cutOffOrder(): BelongsTo
    {
        return $this->belongsTo(CutOffOrder::class, 'cut_off_order_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
