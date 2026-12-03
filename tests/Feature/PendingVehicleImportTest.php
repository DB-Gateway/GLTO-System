<?php

namespace Tests\Feature;

use App\Services\PendingVehicleImport;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PendingVehicleImportTest extends TestCase
{
    public function test_pruning_removes_expired_uploads_and_keeps_active_uploads_and_other_files(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $disk = Storage::fake('local');
        $files = [
            'vehicle-imports/abandoned.json' => now()->subMinutes(31)->timestamp,
            'vehicle-imports/expired.json' => now()->subMinutes(30)->timestamp,
            'vehicle-imports/active.json' => now()->subMinutes(29)->timestamp,
            'other-private-document.json' => now()->subDays(2)->timestamp,
        ];
        foreach ($files as $path => $modifiedAt) {
            $disk->put($path, '{}');
            $this->assertTrue(touch($disk->path($path), $modifiedAt));
        }
        clearstatcache();

        app(PendingVehicleImport::class)->pruneExpired();

        $disk->assertMissing('vehicle-imports/abandoned.json');
        $disk->assertMissing('vehicle-imports/expired.json');
        $disk->assertExists('vehicle-imports/active.json');
        $disk->assertExists('other-private-document.json');
    }
}
