<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('model_fee_references', function (Blueprint $table) {
            $table->id();
            $table->string('brand')->index();
            $table->string('model')->index();
            $table->string('region')->default('NCR')->index();
            $table->decimal('lto_fee', 10, 2)->default(0);
            $table->decimal('pnp_fee', 10, 2)->default(200.00);
            $table->decimal('misc_fee', 10, 2)->default(670.00);
            $table->decimal('total_fee', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['brand', 'model', 'region']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('model_fee_references');
    }
};
