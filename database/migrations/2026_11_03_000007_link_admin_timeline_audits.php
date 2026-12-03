<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_timeline_undo_audits', function (Blueprint $table) {
            $table->foreign('payment_request_id')->references('id')->on('payment_requests')->cascadeOnDelete();
            $table->foreign('payment_request_item_id')->references('id')->on('payment_request_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('admin_timeline_undo_audits', function (Blueprint $table) {
            $table->dropForeign(['payment_request_id']);
            $table->dropForeign(['payment_request_item_id']);
        });
    }
};
