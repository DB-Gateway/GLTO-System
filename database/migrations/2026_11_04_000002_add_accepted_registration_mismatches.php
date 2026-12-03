<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['vehicle_registration_documents', 'imported_registration_documents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('accepted_mismatches')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['vehicle_registration_documents', 'imported_registration_documents'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('accepted_mismatches'));
        }
    }
};
