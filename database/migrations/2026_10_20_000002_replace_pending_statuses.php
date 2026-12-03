<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('payment_requests')->whereRaw("UPPER(TRIM(status)) = 'PENDING'")
            ->update(['status' => 'For Approval']);
        DB::table('area_transfer_requests')->whereRaw("UPPER(TRIM(status)) = 'PENDING'")
            ->update(['status' => 'Awaiting Approval']);
        DB::table('lto_records')->whereRaw("UPPER(TRIM(short_payment_status)) = 'PENDING'")
            ->update(['short_payment_status' => 'For Approval']);
        DB::table('lto_records')->whereRaw("UPPER(TRIM(transfer_status)) = 'PENDING'")
            ->update(['transfer_status' => 'Awaiting Approval']);
        DB::table('payment_requests')->whereRaw("UPPER(TRIM(transfer_status)) = 'PENDING'")
            ->update(['transfer_status' => 'Awaiting Approval']);

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->string('status')->default('For Approval')->change();
        });
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->string('status')->default('Awaiting Approval')->change();
        });
    }

    public function down(): void
    {
        DB::table('payment_requests')->whereRaw("UPPER(TRIM(status)) = 'FOR APPROVAL'")
            ->update(['status' => 'Pending']);
        DB::table('area_transfer_requests')->whereRaw("UPPER(TRIM(status)) = 'AWAITING APPROVAL'")
            ->update(['status' => 'Pending']);
        DB::table('lto_records')->whereRaw("UPPER(TRIM(short_payment_status)) = 'FOR APPROVAL'")
            ->update(['short_payment_status' => 'Pending']);
        DB::table('lto_records')->whereRaw("UPPER(TRIM(transfer_status)) = 'AWAITING APPROVAL'")
            ->update(['transfer_status' => 'Pending']);
        DB::table('payment_requests')->whereRaw("UPPER(TRIM(transfer_status)) = 'AWAITING APPROVAL'")
            ->update(['transfer_status' => 'Pending']);

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->string('status')->default('Pending')->change();
        });
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->string('status')->default('Pending')->change();
        });
    }
};
