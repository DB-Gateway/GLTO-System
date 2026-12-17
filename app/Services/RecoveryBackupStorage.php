<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RecoveryBackupStorage
{
    public function disk(): FilesystemAdapter
    {
        $configuredRoot = (string) config('filesystems.disks.recovery_backups.root');
        $this->requirePrivatePath($configuredRoot);

        $disk = Storage::disk('recovery_backups');
        $root = $disk->path('');
        $this->requirePrivatePath($root);
        $this->ensureDirectory($root);

        $accessFile = $disk->path('.htaccess');
        if (! is_file($accessFile) && ! $disk->put('.htaccess', "Require all denied\n")) {
            throw new RuntimeException('Could not protect the recovery backup directory.');
        }

        return $disk;
    }

    private function requirePrivatePath(string $root): void
    {
        $normalized = $this->normalizePath($root);
        if (! preg_match('#^(?:[a-z]:/|/)#i', $normalized)
            || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $normalized)) {
            throw new RuntimeException('Recovery backups require an absolute private directory path.');
        }
        $privatePath = $this->canonicalPath($root);

        foreach ([public_path(), (string) config('filesystems.disks.public.root')] as $publicPath) {
            if ($this->pathsOverlap($normalized, $this->normalizePath($publicPath))
                || $this->pathsOverlap($privatePath, $this->canonicalPath($publicPath))) {
                throw new RuntimeException('Recovery backups must be stored outside publicly served directories.');
            }
        }
    }

    public function ensureDirectory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Could not create a private recovery backup directory.');
        }
    }

    public function temporaryFile(FilesystemAdapter $disk, string $directory): string
    {
        $directory = $disk->path($directory);
        $this->ensureDirectory($directory);
        $path = @tempnam($directory, 'backup-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary recovery backup file.');
        }
        if ($this->canonicalPath(dirname($path)) !== $this->canonicalPath($directory)) {
            @unlink($path);
            throw new RuntimeException('Could not create a temporary file in private recovery backup storage.');
        }

        return $path;
    }

    public function publishFile(string $source, string $target): void
    {
        // Windows antivirus or indexing can briefly hold a new file open.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rename($source, $target)) {
                return;
            }
            usleep(50000);
        }

        throw new RuntimeException('Could not publish a recovery backup file.');
    }

    public function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    }

    private function canonicalPath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false && ($parent = dirname($path)) !== $path) {
            $resolved = rtrim($this->canonicalPath($parent), '/').'/'.basename($path);
        }

        return $this->normalizePath($resolved ?: $path);
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($normalized) : $normalized;
    }

    private function pathsOverlap(string $first, string $second): bool
    {
        $first = rtrim($first, '/').'/';
        $second = rtrim($second, '/').'/';

        return str_starts_with($first, $second) || str_starts_with($second, $first);
    }
}
