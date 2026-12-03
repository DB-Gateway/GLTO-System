<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_model_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 80);
            $table->string('model');
            $table->string('description');
            $table->string('normalized_description');
            $table->timestamps();
            $table->unique(['brand', 'normalized_description'], 'fee_model_alias_brand_description_unique');
            $table->index(['brand', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_model_aliases');
    }
};
