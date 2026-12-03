<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_import_drafts', function (Blueprint $table) {
            $table->index('user_id');
        });
        Schema::table('vehicle_import_drafts', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_import_drafts', function (Blueprint $table) {
            $table->unique('user_id');
            $table->dropIndex(['user_id']);
        });
    }
};
