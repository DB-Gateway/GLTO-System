<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_code_sequences', function (Blueprint $table) {
            $table->string('region')->primary();
            $table->unsignedInteger('last_number')->default(0);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('staff_code', 32)->nullable();
            $table->unique(['region', 'staff_code']);
        });

        DB::transaction(function () {
            $counters = [];
            foreach (DB::table('users')->where('role', 'LTO Staff')->orderBy('id')->get(['id', 'region']) as $staff) {
                $region = (string) $staff->region;
                $counters[$region] = ($counters[$region] ?? 0) + 1;
                DB::table('users')->where('id', $staff->id)->update(['staff_code' => 'S'.$counters[$region]]);
            }
            foreach ($counters as $region => $number) {
                DB::table('staff_code_sequences')->insert(['region' => $region, 'last_number' => $number]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['region', 'staff_code']);
            $table->dropColumn('staff_code');
        });
        Schema::dropIfExists('staff_code_sequences');
    }
};
