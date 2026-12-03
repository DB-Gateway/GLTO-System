<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->string('bu')->nullable();
            $table->string('site')->nullable();
            $table->string('financing_company')->nullable();
            $table->string('business_unit')->nullable();
            $table->decimal('outstanding_balance', 15, 2)->default(0);
            $table->string('transmittal_type', 20)->default('Cash');
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropColumn(['bu', 'site', 'financing_company', 'business_unit', 'outstanding_balance', 'transmittal_type']);
        });
    }
};
