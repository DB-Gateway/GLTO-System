<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('lto_records', 'item_no')) {
            Schema::table('lto_records', function (Blueprint $table) {
                $table->dropIndex('lto_records_item_no_index');
                $table->dropColumn('item_no');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('lto_records', 'item_no')) {
            Schema::table('lto_records', function (Blueprint $table) {
                $table->unsignedInteger('item_no')->nullable()->index();
            });
        }
    }
};
