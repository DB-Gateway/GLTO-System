<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealership_branches', function (Blueprint $table) {
            $table->id();
            $table->string('branch')->unique();
            $table->string('region', 50);
            $table->string('brand', 100);
            $table->string('label')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealership_branches');
    }
};
