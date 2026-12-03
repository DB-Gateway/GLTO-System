<?php

namespace Tests\Feature;

use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TestFilesystemIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = parent::createApplication();
        $app['config']->set('filesystems.disks.isolation_probe', [
            'driver' => 'local',
            'root' => storage_path('app/private/test-isolation-probe'),
            'throw' => true,
        ]);

        return $app;
    }

    public function test_reset_storage_scans_are_confined_to_testing_disks(): void
    {
        $testingRoot = str_replace('\\', '/', storage_path('framework/testing/disks')).'/';
        foreach (config('filesystems.disks') as $name => $configuration) {
            if (($configuration['driver'] ?? null) === 'local') {
                // Check before writes or cleanup, so a failed isolation guard
                // cannot cause this regression test to touch live storage.
                $this->assertStringStartsWith(
                    $testingRoot,
                    str_replace('\\', '/', Storage::disk($name)->path('')),
                    "The {$name} disk must be isolated before cleanup runs.",
                );
            }
        }

        config(['registration-documents.disk' => 'isolation_probe']);
        $uploads = [
            'local' => ['vehicle-imports/staged.json', 'registration-documents/legacy.png'],
            'registration_documents' => ['requests/orphan/or.png', 'imported-registrations/orphan/cr.pdf'],
            'isolation_probe' => ['requests/orphan/or.png'],
        ];
        foreach ($uploads as $disk => $paths) {
            foreach ($paths as $path) {
                Storage::disk($disk)->put($path, 'test document');
            }
            Storage::disk($disk)->put('unrelated/keep.txt', 'keep');
        }

        $counts = app(ResetLtoData::class)->reset();

        $this->assertSame(0, $counts['failed_file_deletions']);
        foreach ($uploads as $disk => $paths) {
            Storage::disk($disk)->assertMissing($paths);
            Storage::disk($disk)->assertExists('unrelated/keep.txt');
        }
    }
}
