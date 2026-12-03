<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropForeign(['lto_record_id']);
            $table->foreign('lto_record_id')->references('id')->on('lto_records')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropForeign(['lto_record_id']);
            $table->foreign('lto_record_id')->references('id')->on('lto_records')->cascadeOnDelete();
        });
    }
};
