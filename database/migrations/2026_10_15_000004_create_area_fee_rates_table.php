<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('area_fee_rates', function (Blueprint $table) {
            $table->id();
            $table->string('area', 80)->unique();
            $table->decimal('lto_fee', 10, 2)->default(0);
            $table->decimal('pnp_fee', 10, 2)->default(0);
            $table->decimal('misc_fee', 10, 2)->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Keep migration seeds independent of application services and future rate edits.
        $defaults = [
            'NCR' => [450, 200, 150],
            'SOUTH LUZON' => [600, 200, 0],
            'NORTH LUZON' => [500, 200, 0],
            'PALAWAN' => [1300, 200, 200],
            'NEGROS' => [400, 200, 0],
            'ISABELA' => [700, 200, 0],
            'CAGAYAN DE ORO' => [550, 200, 0],
            'DAVAO' => [650, 200, 150],
            'CEBU' => [300, 200, 280],
            'CAMARINES SUR' => [300, 200, 0],
        ];
        $timestamp = now();
        $rows = [];
        foreach ($defaults as $area => [$lto, $pnp, $misc]) {
            $rows[] = ['area' => $area, 'lto_fee' => $lto, 'pnp_fee' => $pnp, 'misc_fee' => $misc,
                'created_at' => $timestamp, 'updated_at' => $timestamp];
        }
        DB::table('area_fee_rates')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('area_fee_rates');
    }
};
