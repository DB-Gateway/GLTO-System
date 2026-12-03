<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->json('undo_snapshot')->nullable();
            $table->json('undo_history')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('area_transfer_requests', fn (Blueprint $table) => $table->dropColumn(['undo_snapshot', 'undo_history']));
    }
};
