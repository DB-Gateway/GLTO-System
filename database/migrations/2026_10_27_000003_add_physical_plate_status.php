<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->boolean('has_physical_plate')->default(false)->after('plate_assignment');
        });
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->boolean('has_physical_plate')->nullable()->after('plate_number');
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropColumn('has_physical_plate');
        });
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropColumn('has_physical_plate');
        });
    }
};
