<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const AREAS = ['PALAWAN', 'CAMARINES SUR'];

    public function up(): void
    {
        if (! Schema::hasTable('account_area_access')) {
            return;
        }

        DB::table('account_area_access')
            ->whereIn('area', self::AREAS)
            ->update(['cnc_groups' => json_encode(['LUZON'], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('account_area_access')) {
            return;
        }

        DB::table('account_area_access')
            ->whereIn('area', self::AREAS)
            ->update(['cnc_groups' => json_encode(['VISMIN'], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }
};
