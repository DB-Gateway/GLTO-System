<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DatabaseBackup;
use App\Services\EmergencyUploadBackup;
use App\Services\RecoveryBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class RecoveryBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['local', 'public', 'registration_documents', 'recovery_backups'] as $name) {
            Storage::set($name, Storage::fake('recovery_test_'.$name.'_'.getmypid()));
        }
    }

    public function test_database_and_upload_snapshots_reuse_unchanged_files_and_restore_earlier_versions(): void
    {
        $user = User::factory()->create(['name' => 'First snapshot owner', 'profile_photo_path' => 'profile-photos/owner.png']);
        Storage::disk('public')->put('profile-photos/owner.png', 'photo data');
        Storage::disk('local')->put('transfer-documents/legacy.pdf', 'older transfer file');
        Storage::disk('registration_documents')->put('requests/vehicle/or.pdf', 'receipt data');

        $uploads = app(EmergencyUploadBackup::class);
        $uploads->capture(UploadedFile::fake()->createWithContent('receipt.pdf', 'receipt data'), 'vehicle-registrations', 'registration_documents', 'requests/vehicle/or.pdf');
        $uploads->capture(UploadedFile::fake()->createWithContent('source.xlsx', 'import workbook'), 'vehicle-imports');

        $backup = app(RecoveryBackup::class);
        $this->assertSame(2, $backup->pendingUploadCount());
        $this->inspectZip($backup->downloadPendingUploads(), function (ZipArchive $archive): void {
            $manifest = json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(2, $manifest['uploads']);
            foreach ($manifest['uploads'] as $upload) {
                $name = 'uploads/'.$upload['area'].'/'.$upload['id'].'/'.$upload['filename'];
                $this->assertSame($upload['area'] === 'vehicle-imports' ? 'import workbook' : 'receipt data', $archive->getFromName($name));
            }
        });

        $this->artisan('backup:run')->expectsOutputToContain('3 files and 2 upload copies')->assertSuccessful();
        $first = $backup->snapshots()[0];
        $this->assertSame(5, $first['new_object_count']);
        $this->assertSame(0, $first['missing_file_count']);
        $this->assertSame(0, $backup->pendingUploadCount());
        $this->assertNull($backup->downloadPendingUploads());

        $second = $backup->create();
        $this->assertSame(0, $second['new_object_count']);
        $this->assertSame(0, $second['upload_count']);

        $user->update(['name' => 'New snapshot owner']);
        Storage::disk('local')->put('transfer-documents/legacy.pdf', 'updated transfer file');
        Storage::disk('public')->delete('profile-photos/owner.png');
        $third = $backup->create();
        $this->assertSame(2, $third['new_object_count']);
        $this->assertSame(0, $third['missing_file_count']);
        $this->assertCount(7, Storage::disk('recovery_backups')->allFiles('objects'));
        $this->assertSame([$third['id'], $second['id'], $first['id']], array_column($backup->snapshots(), 'id'));

        $this->inspectZip($backup->download($first['id']), function (ZipArchive $archive): void {
            $manifest = json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('older transfer file', $archive->getFromName('files/local/transfer-documents/legacy.pdf'));
            $this->assertSame('photo data', $archive->getFromName('files/public/profile-photos/owner.png'));
            $this->assertSame('receipt data', $archive->getFromName('files/registration_documents/requests/vehicle/or.pdf'));
            $this->assertCount(2, $manifest['uploads']);
            $sql = $archive->getFromName('database.sql');
            $this->assertSame($manifest['database']['sha256'], hash('sha256', $sql));
            $restored = new PDO('sqlite::memory:');
            $restored->exec($sql);
            $this->assertSame('First snapshot owner', $restored->query('SELECT name FROM users')->fetchColumn());
        });
        $this->inspectZip($backup->download($third['id']), function (ZipArchive $archive): void {
            $this->assertSame('updated transfer file', $archive->getFromName('files/local/transfer-documents/legacy.pdf'));
            $this->assertSame('photo data', $archive->getFromName('files/public/profile-photos/owner.png'));
        });
        $this->assertNull($backup->download('../manifest'));
    }

    public function test_a_failed_snapshot_keeps_upload_copies_available_for_recovery(): void
    {
        app(EmergencyUploadBackup::class)->capture(UploadedFile::fake()->createWithContent('source.xlsx', 'import workbook'), 'vehicle-imports');
        $this->mock(DatabaseBackup::class, function ($mock): void {
            $mock->shouldReceive('create')->once()->andThrow(new RuntimeException('Database unavailable.'));
        });
        $backup = app(RecoveryBackup::class);

        try {
            $backup->create();
            $this->fail('The snapshot should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Database unavailable.', $exception->getMessage());
        }

        $this->assertSame([], $backup->snapshots());
        $this->assertSame(1, $backup->pendingUploadCount());
    }

    public function test_recovery_storage_rejects_a_path_inside_the_web_root(): void
    {
        config(['filesystems.disks.recovery_backups.root' => public_path('recovery')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Recovery backups must be stored outside publicly served directories.');

        app(EmergencyUploadBackup::class)->capture(UploadedFile::fake()->createWithContent('source.xlsx', 'import workbook'), 'vehicle-imports');
    }

    public function test_an_interrupted_snapshot_is_hidden_until_its_commit_marker_exists(): void
    {
        $id = '20261203T000000000000Z-6556e5a9-4298-4318-94f2-4d964f486192';
        Storage::disk('recovery_backups')->put("snapshots/{$id}/manifest.json", '{}');
        Storage::disk('recovery_backups')->put("snapshots/{$id}/summary.tmp", '{}');

        $backup = app(RecoveryBackup::class);
        $this->assertSame([], $backup->snapshots());
        $this->assertNull($backup->download($id));
    }

    private function inspectZip(?array $download, callable $inspect): void
    {
        $this->assertNotNull($download);
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($download['path']));

        try {
            $inspect($archive);
        } finally {
            $archive->close();
            unlink($download['path']);
        }
    }
}
