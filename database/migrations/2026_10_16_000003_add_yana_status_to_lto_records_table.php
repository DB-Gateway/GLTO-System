<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            // Older records have no verified YANA status until reviewed or imported.
            $table->enum('yana_status', ['For Request', 'Closed', 'Completed'])->nullable()->after('status')->index();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropColumn('yana_status');
        });
    }
};
