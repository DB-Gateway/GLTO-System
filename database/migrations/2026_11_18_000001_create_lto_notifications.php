<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lto_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_request_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('area_transfer_request_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('lto_record_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_transmittal_id')->nullable()->constrained()->cascadeOnDelete();
            $table->char('account_scope', 64);
            $table->string('region', 48);
            $table->string('kind', 32);
            $table->string('title');
            $table->text('message');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'account_scope', 'read_at', 'created_at']);
            $table->index(['user_id', 'region']);
        });

        Schema::create('web_push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->string('public_key', 100);
            $table->string('auth_token', 32);
            $table->char('device_token_hash', 64)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_subscriptions');
        Schema::dropIfExists('lto_notifications');
    }
};
