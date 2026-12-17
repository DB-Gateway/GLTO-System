<?php

namespace Tests;

use App\Support\VehicleBranches;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        VehicleBranches::clearCache();

        if (config('database.default') !== 'sqlite') {
            throw new \RuntimeException('Tests must only run on SQLite to protect the development database.');
        }

        // Cleanup services scan disks beyond the rows in the test database.
        // Keep every configured local disk away from live uploads, even when
        // a feature test only fakes the disk it directly writes to.
        foreach (config('filesystems.disks', []) as $name => $configuration) {
            if (($configuration['driver'] ?? null) === 'local') {
                Storage::fake($name);
            }
        }
    }
}
