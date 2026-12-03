<?php

use Database\Seeders\ScheduledFeesSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            (new ScheduledFeesSeeder)->run();
        }
    }

    public function down(): void
    {
        // Preserves current scheduled fee data.
    }
};
