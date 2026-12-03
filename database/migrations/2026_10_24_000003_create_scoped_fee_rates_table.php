<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scoped_fee_rates', function (Blueprint $table) {
            $table->id();
            $table->string('area', 80);
            $table->string('brand', 80);
            $table->string('branch', 160)->default('');
            $table->decimal('pnp_fee', 10, 2)->default(0);
            $table->decimal('misc_fee', 10, 2)->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['area', 'brand', 'branch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scoped_fee_rates');
    }
};
