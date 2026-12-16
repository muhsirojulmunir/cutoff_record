<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_change_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cut_off_order_id')->nullable()->index();
            $table->string('order_number', 100)->index();
            $table->string('channel', 40)->nullable();
            $table->date('order_date')->nullable();
            $table->string('action_type', 20)->default('update'); // 'create' | 'update'
            $table->string('edited_column', 16)->nullable();
            $table->string('source', 40)->default('manual_edit');
            $table->json('payload');
            $table->json('diff')->nullable();
            $table->string('status', 20)->default('pending')->index(); // 'pending' | 'approved' | 'rejected'
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_change_approvals');
    }
};
