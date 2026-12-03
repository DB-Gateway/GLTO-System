<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->string('short_type', 80)->nullable();
            $table->string('plate_number', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropColumn(['short_type', 'plate_number']);
        });
    }
};
