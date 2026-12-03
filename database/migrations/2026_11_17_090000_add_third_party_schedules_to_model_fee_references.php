<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->json('third_party_schedules')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->dropColumn('third_party_schedules');
        });
    }
};
