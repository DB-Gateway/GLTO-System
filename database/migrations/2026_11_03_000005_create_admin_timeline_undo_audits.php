<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_timeline_undo_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_request_id')->index();
            $table->unsignedBigInteger('payment_request_item_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('action');
            $table->json('previous_state');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_timeline_undo_audits');
    }
};
