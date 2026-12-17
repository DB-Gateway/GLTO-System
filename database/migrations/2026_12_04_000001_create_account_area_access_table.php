<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Seeded from the "Role Access" sheet (Active_Business_Units). */
    private const SEED = [
        'NCR' => ['LUZON'],
        'SOUTH LUZON' => ['LUZON', 'SOUTH LUZON'],
        'NORTH LUZON' => ['LUZON', 'NORTH LUZON'],
        'PALAWAN' => ['VISMIN'],
        'NEGROS' => ['VISMIN'],
        'ISABELA' => ['LUZON', 'NORTH LUZON'],
        'CAGAYAN DE ORO' => ['VISMIN'],
        'DAVAO' => ['VISMIN'],
        'CEBU' => ['VISMIN'],
        'CAMARINES SUR' => ['VISMIN'],
    ];

    public function up(): void
    {
        Schema::create('account_area_access', function (Blueprint $table) {
            $table->id();
            $table->string('area', 50)->unique();
            $table->boolean('lto_admin')->default(true);
            $table->boolean('central_admin')->default(true);
            $table->json('cnc_groups')->nullable();
            $table->timestamps();
        });

        $now = now();
        foreach (self::SEED as $area => $groups) {
            DB::table('account_area_access')->insert([
                'area' => $area,
                'lto_admin' => true,
                'central_admin' => true,
                'cnc_groups' => json_encode($groups),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_area_access');
    }
};
