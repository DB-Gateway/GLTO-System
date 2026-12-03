<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->decimal('lto_convenience_fee', 10, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->dropColumn('lto_convenience_fee');
        });
    }
};
