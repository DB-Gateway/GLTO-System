<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_request_items') && Schema::hasColumn('payment_request_items', 'plate_number')) {
            Schema::table('payment_request_items', function (Blueprint $table) {
                $table->string('plate_number', 255)->nullable()->change();
            });
        }

        if (Schema::hasTable('payment_requests') && ! Schema::hasColumn('payment_requests', 'request_series_code_canonical')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                $table->string('request_series_code_canonical', 120)->nullable()->after('request_series_code');
            });

            $seen = [];
            DB::table('payment_requests')
                ->select('id', 'request_series_code')
                ->whereNotNull('request_series_code')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use (&$seen): void {
                    foreach ($rows as $row) {
                        $normalized = strtoupper(preg_replace('/\s+/', '', trim((string) $row->request_series_code)) ?? '');
                        $normalized = preg_replace('/^RSC-/i', '', $normalized) ?? $normalized;
                        if ($normalized === '' || isset($seen[$normalized])) {
                            continue;
                        }
                        $seen[$normalized] = true;
                        DB::table('payment_requests')
                            ->where('id', $row->id)
                            ->update(['request_series_code_canonical' => substr($normalized, 0, 120)]);
                    }
                });

            Schema::table('payment_requests', function (Blueprint $table) {
                $table->unique('request_series_code_canonical', 'uq_payment_requests_series_canonical');
            });
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (Schema::hasTable('payment_request_sequences') && Schema::hasColumn('payment_request_sequences', 'value')) {
                Schema::table('payment_request_sequences', function (Blueprint $table) {
                    $table->unsignedBigInteger('value')->default(0)->change();
                });
            }
            if (Schema::hasTable('staff_code_sequences') && Schema::hasColumn('staff_code_sequences', 'last_number')) {
                Schema::table('staff_code_sequences', function (Blueprint $table) {
                    $table->unsignedBigInteger('last_number')->default(0)->change();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_requests') && Schema::hasColumn('payment_requests', 'request_series_code_canonical')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                $table->dropUnique('uq_payment_requests_series_canonical');
                $table->dropColumn('request_series_code_canonical');
            });
        }
    }
};
