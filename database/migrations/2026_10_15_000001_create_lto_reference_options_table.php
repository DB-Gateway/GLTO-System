<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lto_reference_options', function (Blueprint $table) {
            $table->id();
            $table->string('field', 20);
            $table->string('value');
            $table->unique(['field', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lto_reference_options');
    }
};
