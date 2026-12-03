<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->timestamp('dealer_cr_acknowledged_at')->nullable();
            $table->foreignId('dealer_cr_acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('dealer_cr_acknowledged_name')->nullable();
            $table->boolean('dealer_cr_acknowledged_photocopy')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dealer_cr_acknowledged_by');
            $table->dropColumn([
                'dealer_cr_acknowledged_at', 'dealer_cr_acknowledged_name', 'dealer_cr_acknowledged_photocopy',
            ]);
        });
    }
};
