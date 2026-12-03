<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->json('dealer_receiving_stages')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', fn (Blueprint $table) => $table->dropColumn('dealer_receiving_stages'));
    }
};
