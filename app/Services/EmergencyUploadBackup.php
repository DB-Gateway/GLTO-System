<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class EmergencyUploadBackup
{
    public function __construct(private RecoveryBackupStorage $storage) {}

    public function capture(UploadedFile $file, string $area, ?string $disk = null, ?string $path = null): void
    {
        $stream = @fopen($file->getPathname(), 'rb');
        $this->stage($stream, $area, $file->getClientOriginalName(), $disk, $path);
    }

    public function copyStored(string $disk, string $path, string $area): void
    {
        $stream = Storage::disk($disk)->readStream($path);
        $this->stage($stream, $area, basename($path), $disk, $path);
    }

    public function pending(FilesystemAdapter $disk): iterable
    {
        foreach ($disk->allFiles('temporary-uploads') as $path) {
            if (basename($path) === 'metadata.json') {
                $metadata = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);
                yield dirname($path) => $metadata;
            }
        }
    }

    private function stage(mixed $stream, string $area, string $name, ?string $disk, ?string $path): void
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not read the uploaded file for its emergency copy.');
        }

        try {
            $area = Str::slug($area) ?: 'uploads';
            $id = (string) Str::uuid();
            $backup = $this->storage->disk();
            $directory = "temporary-uploads/{$area}/{$id}";

            try {
                $name = basename(str_replace('\\', '/', $name));
                $filename = trim(preg_replace('/[\x00-\x1F\x7F<>:"|?*]/', '_', $name), ' .');
                $filename = mb_strcut($filename, 0, 200, 'UTF-8') ?: 'upload';
                $metadata = $this->storage->json([
                    'id' => $id,
                    'area' => $area,
                    'created_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                    'filename' => $filename,
                    'original_name' => $name,
                    'disk' => $disk,
                    'path' => $path,
                ]);

                if (! $backup->put($directory.'/file', $stream)
                    || ! $backup->put($directory.'/metadata.tmp', $metadata)) {
                    throw new RuntimeException('Could not save an emergency copy of the uploaded file.');
                }
                $this->storage->publishFile($backup->path($directory.'/metadata.tmp'), $backup->path($directory.'/metadata.json'));
            } catch (Throwable $exception) {
                $backup->deleteDirectory($directory);
                throw $exception;
            }
        } finally {
            fclose($stream);
        }
    }
}
