<?php

use App\Http\Controllers\CutOffOrderController;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        CutOffOrderController::softDeleteCorruptedImportRows();
    }

    public function down(): void
    {
        // Tidak memulihkan baris korup secara otomatis.
    }
};
