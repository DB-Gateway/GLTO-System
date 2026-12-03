<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->string('request_series_code')->nullable()->after('to_area')->index();
        });
    }

    public function down(): void
    {
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->dropColumn('request_series_code');
        });
    }
};
