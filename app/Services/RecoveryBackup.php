<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use Throwable;
use ZipArchive;

class RecoveryBackup
{
    public function __construct(
        private DatabaseBackup $database,
        private EmergencyUploadBackup $uploads,
        private RecoveryUploadInventory $inventory,
        private RecoveryBackupStorage $storage,
    ) {}

    public function create(): array
    {
        $disk = $this->storage->disk();

        return $this->withLock($disk, LOCK_EX, function () use ($disk): array {
            $startedAt = now('UTC');
            $id = $startedAt->format('Ymd\THisu\Z').'-'.Str::uuid();
            $newObjects = 0;

            // Bracket the SQL dump with reference scans so a concurrent delete or replacement
            // can still be resolved to a staged copy or to the preceding snapshot.
            $references = iterator_to_array($this->inventory->references(), false);
            $database = $this->database->create();
            try {
                $databaseObject = $this->saveObject($disk, @fopen($database['path'], 'rb'), $newObjects);
            } finally {
                @unlink($database['path']);
            }
            $references = array_merge($references, iterator_to_array($this->inventory->references(), false));

            $captured = [];
            $saved = [];
            foreach ($this->uploads->pending($disk) as $directory => $upload) {
                $upload += $this->saveObject($disk, $disk->readStream($directory.'/file'), $newObjects);
                $captured[$directory] = $upload;
                if ($upload['disk'] !== null && $upload['path'] !== null) {
                    $key = $this->fileKey($upload);
                    if (! isset($saved[$key]) || $upload['created_at'] > $saved[$key]['created_at']) {
                        $saved[$key] = $upload;
                    }
                }
            }

            $lastSnapshot = $this->snapshotIds($disk)[0] ?? null;
            $previous = [];
            if ($lastSnapshot !== null) {
                foreach ($this->manifest($disk, $lastSnapshot)['files'] as $file) {
                    $previous[$this->fileKey($file)] = $file;
                }
            }

            $files = [];
            foreach ($this->inventory->storedFiles() as $file) {
                $files[$this->fileKey($file)] = $file;
            }
            $referenced = [];
            foreach ($references as $file) {
                $key = $this->fileKey($file);
                $referenced[$key] = true;
                $files[$key] = $file;
            }
            ksort($files, SORT_STRING);

            $available = [];
            $missing = [];
            foreach ($files as $key => $file) {
                $stream = $this->openStoredFile($file);
                if (is_resource($stream)) {
                    $available[] = $file + $this->saveObject($disk, $stream, $newObjects);
                } elseif (isset($saved[$key]) || isset($previous[$key])) {
                    $object = $saved[$key] ?? $previous[$key];
                    $available[] = $file + ['sha256' => $object['sha256'], 'bytes' => $object['bytes']];
                } elseif (isset($referenced[$key])) {
                    $missing[] = $file;
                }
            }

            $summary = [
                'id' => $id,
                'created_at' => $startedAt->toIso8601String(),
                'file_count' => count($available),
                'upload_count' => count($captured),
                'new_object_count' => $newObjects,
                'missing_file_count' => count($missing),
            ];
            $manifest = [
                'version' => 1,
                ...$summary,
                'database' => $databaseObject + ['filename' => $database['filename']],
                'files' => $available,
                'uploads' => array_values($captured),
                'missing_files' => $missing,
            ];

            $this->publish($disk, $id, $summary, $manifest);

            foreach (array_keys($captured) as $directory) {
                try {
                    $disk->deleteDirectory($directory);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            return $summary;
        });
    }

    public function snapshots(): array
    {
        $disk = $this->storage->disk();

        return array_map(
            fn (string $id): array => json_decode($disk->get("snapshots/{$id}/summary.json"), true, 512, JSON_THROW_ON_ERROR),
            $this->snapshotIds($disk),
        );
    }

    public function pendingUploadCount(): int
    {
        return count(array_filter(
            $this->storage->disk()->allFiles('temporary-uploads'),
            fn (string $path): bool => basename($path) === 'metadata.json',
        ));
    }

    /** @return array{path: string, filename: string}|null */
    public function download(string $id): ?array
    {
        $disk = $this->storage->disk();
        if (! $this->validId($id) || ! $disk->fileExists("snapshots/{$id}/summary.json")) {
            return null;
        }

        $manifest = $this->manifest($disk, $id);

        return $this->zip($disk, "recovery-{$id}.zip", function (ZipArchive $archive) use ($disk, $manifest): void {
            $this->addToZip($archive, $disk->path($this->objectPath($manifest['database']['sha256'])), 'database.sql');
            foreach ($manifest['files'] as $file) {
                $this->addToZip($archive, $disk->path($this->objectPath($file['sha256'])), 'files/'.$file['disk'].'/'.$file['path']);
            }
            foreach ($manifest['uploads'] as $upload) {
                $this->addToZip($archive, $disk->path($this->objectPath($upload['sha256'])), $this->uploadEntry($upload));
            }
            $this->addManifest($archive, $manifest);
        });
    }

    /** @return array{path: string, filename: string}|null */
    public function downloadPendingUploads(): ?array
    {
        $disk = $this->storage->disk();

        return $this->withLock($disk, LOCK_SH, function () use ($disk): ?array {
            $pending = iterator_to_array($this->uploads->pending($disk));
            if ($pending === []) {
                return null;
            }

            $date = now('UTC')->format('Ymd-His');

            return $this->zip($disk, "pending-uploads-{$date}.zip", function (ZipArchive $archive) use ($disk, $pending): void {
                foreach ($pending as $directory => $upload) {
                    $this->addToZip($archive, $disk->path($directory.'/file'), $this->uploadEntry($upload));
                }
                $this->addManifest($archive, ['version' => 1, 'uploads' => array_values($pending)]);
            });
        });
    }

    private function withLock(FilesystemAdapter $disk, int $operation, callable $callback): mixed
    {
        $lock = @fopen($disk->path('.backup.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the private recovery backup lock.');
        }

        try {
            if (! flock($lock, $operation | LOCK_NB)) {
                throw new RuntimeException('A recovery backup operation is already in progress.');
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }

    private function publish(FilesystemAdapter $disk, string $id, array $summary, array $manifest): void
    {
        $directory = 'snapshots/'.$id;
        $committed = false;
        try {
            if (! $disk->put($directory.'/manifest.json', $this->storage->json($manifest))
                || ! $disk->put($directory.'/summary.tmp', $this->storage->json($summary))) {
                throw new RuntimeException('Could not publish the completed recovery backup.');
            }
            $this->storage->publishFile($disk->path($directory.'/summary.tmp'), $disk->path($directory.'/summary.json'));
            $committed = true;
        } finally {
            if (! $committed && is_dir($disk->path($directory))) {
                $disk->deleteDirectory($directory);
            }
        }
    }

    private function snapshotIds(FilesystemAdapter $disk): array
    {
        $ids = array_filter(array_map('basename', $disk->directories('snapshots')),
            fn (string $id): bool => $this->validId($id) && $disk->fileExists("snapshots/{$id}/summary.json"));
        rsort($ids, SORT_STRING);

        return $ids;
    }

    private function validId(string $id): bool
    {
        return (bool) preg_match('/\A[0-9]{8}T[0-9]{12}Z-[0-9a-f-]{36}\z/', $id);
    }

    private function manifest(FilesystemAdapter $disk, string $id): array
    {
        return json_decode($disk->get("snapshots/{$id}/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    private function fileKey(array $file): string
    {
        return $file['disk']."\0".str_replace('\\', '/', $file['path']);
    }

    private function openStoredFile(array $file): mixed
    {
        try {
            $disk = Storage::disk($file['disk']);
        } catch (InvalidArgumentException) {
            return null;
        }

        try {
            $stream = $disk->readStream($file['path']);
            if (is_resource($stream)) {
                return $stream;
            }
        } catch (UnableToReadFile $exception) {
            if ($disk->fileExists($file['path'])) {
                throw $exception;
            }
        }

        if ($disk->fileExists($file['path'])) {
            throw new RuntimeException('Could not read a stored upload for its recovery backup.');
        }

        return null;
    }

    /** @return array{sha256: string, bytes: int} */
    private function saveObject(FilesystemAdapter $disk, mixed $stream, int &$newObjects): array
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not read a recovery backup file.');
        }

        $temporary = null;
        try {
            $temporary = $this->storage->temporaryFile($disk, 'working');
            $target = @fopen($temporary, 'wb');
            if ($target === false) {
                throw new RuntimeException('Could not open a temporary recovery object.');
            }
            try {
                $bytes = stream_copy_to_stream($stream, $target);
            } finally {
                fclose($target);
            }
            $hash = hash_file('sha256', $temporary);
            if ($bytes === false || $hash === false) {
                throw new RuntimeException('Could not finish copying a recovery backup file.');
            }

            $object = $disk->path($this->objectPath($hash));
            if (! is_file($object) || filesize($object) !== $bytes) {
                $this->storage->ensureDirectory(dirname($object));
                $this->storage->publishFile($temporary, $object);
                $newObjects++;
            }

            return ['sha256' => $hash, 'bytes' => $bytes];
        } finally {
            fclose($stream);
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function objectPath(string $hash): string
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            throw new RuntimeException('The recovery backup contains an invalid object reference.');
        }

        return 'objects/'.substr($hash, 0, 2).'/'.$hash;
    }

    private function uploadEntry(array $upload): string
    {
        return 'uploads/'.$upload['area'].'/'.$upload['id'].'/'.$upload['filename'];
    }

    private function addToZip(ZipArchive $archive, string $path, string $entry): void
    {
        $entry = str_replace('\\', '/', $entry);
        if (preg_match('#(?:^|/)\.{1,2}(?:/|$)|[:\x00-\x1f]#', $entry)
            || str_contains($entry, '//') || ! $archive->addFile($path, $entry)) {
            throw new RuntimeException('Could not add a file to the recovery backup ZIP.');
        }
    }

    private function addManifest(ZipArchive $archive, array $manifest): void
    {
        if (! $archive->addFromString('manifest.json', $this->storage->json($manifest))) {
            throw new RuntimeException('Could not add the manifest to the recovery backup ZIP.');
        }
    }

    /** @return array{path: string, filename: string} */
    private function zip(FilesystemAdapter $disk, string $filename, callable $addFiles): array
    {
        $path = $this->storage->temporaryFile($disk, 'downloads');
        $archive = new ZipArchive;

        try {
            if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open a temporary recovery backup ZIP.');
            }

            $addFiles($archive);
            if (! $archive->close()) {
                throw new RuntimeException('Could not finish the recovery backup ZIP.');
            }

            return ['path' => $path, 'filename' => $filename];
        } catch (Throwable $exception) {
            unset($archive);
            @unlink($path);
            throw $exception;
        }
    }
}
