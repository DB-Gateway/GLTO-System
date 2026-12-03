<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->timestamp('dealer_received_or_at')->nullable();
            $table->timestamp('dealer_received_cr_at')->nullable();
            $table->timestamp('dealer_received_plate_at')->nullable();
            $table->timestamp('dealer_receipt_completed_at')->nullable()->index();
            $table->foreignId('dealer_receipt_updated_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dealer_receipt_updated_by');
            $table->dropIndex(['dealer_receipt_completed_at']);
            $table->dropColumn([
                'dealer_received_or_at', 'dealer_received_cr_at', 'dealer_received_plate_at',
                'dealer_receipt_completed_at',
            ]);
        });
    }
};
