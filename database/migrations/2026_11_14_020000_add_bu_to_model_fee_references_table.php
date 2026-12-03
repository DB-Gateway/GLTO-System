<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('model_fee_references', 'bu')) {
            Schema::table('model_fee_references', function (Blueprint $table) {
                $table->string('bu', 32)->nullable()->after('region');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('model_fee_references', 'bu')) {
            Schema::table('model_fee_references', function (Blueprint $table) {
                $table->dropColumn('bu');
            });
        }
    }
};
