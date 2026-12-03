<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->json('unit_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropColumn('unit_snapshot');
        });
    }
};
