<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->foreignId('source_rfp_id')->nullable()->after('source_reference')->constrained('payment_requests')->nullOnDelete();
            $table->string('short_payment_decision', 30)->nullable()->after('source_rfp_id'); // 'allowed', 'none'
            $table->foreignId('short_payment_decided_by')->nullable()->after('short_payment_decision')->constrained('users')->nullOnDelete();
            $table->dateTime('short_payment_decided_at')->nullable()->after('short_payment_decided_by');
            $table->text('short_payment_decision_notes')->nullable()->after('short_payment_decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropForeign(['source_rfp_id']);
            $table->dropForeign(['short_payment_decided_by']);
            $table->dropColumn([
                'source_rfp_id',
                'short_payment_decision',
                'short_payment_decided_by',
                'short_payment_decided_at',
                'short_payment_decision_notes',
            ]);
        });
    }
};
