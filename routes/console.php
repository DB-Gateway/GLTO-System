<?php

use App\Services\DatabaseBackup;
use App\Services\PendingVehicleImport;
use App\Services\ProcessingNotificationReminders;
use App\Services\RecoveryBackup;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('db:backup', function (DatabaseBackup $backup) {
    $this->info('Creating database backup snapshot...');
    $result = $backup->create([], true);
    $targetPath = dirname($result['path']).DIRECTORY_SEPARATOR.$result['filename'];
    if (! @rename($result['path'], $targetPath)) {
        @unlink($result['path']);
        $this->error('Could not save the database backup.');

        return 1;
    }

    $this->info("Backup successfully created: {$result['filename']}");
})->purpose('Create a full snapshot backup of the current database');

Artisan::command('backup:run', function (RecoveryBackup $backup) {
    try {
        $snapshot = $backup->create();
    } catch (Throwable $exception) {
        report($exception);
        $this->error('Could not create a recovery backup. See the application logs.');

        return 1;
    }

    $this->info("Recovery snapshot {$snapshot['id']} saved with {$snapshot['file_count']} files and {$snapshot['upload_count']} upload copies.");

    if ($snapshot['missing_file_count'] > 0) {
        $this->warn("{$snapshot['missing_file_count']} referenced files were unavailable. See the snapshot manifest.");
        Log::warning('A recovery snapshot has unavailable upload files.', [
            'snapshot_id' => $snapshot['id'],
            'missing_file_count' => $snapshot['missing_file_count'],
        ]);
    }
})->purpose('Save a recovery snapshot of the database and uploaded files');

Schedule::command('backup:run')->everyFourHours()->timezone('Asia/Manila')
    ->name('recovery-backup')->withoutOverlapping(240)->runInBackground();

Schedule::call(fn () => app(PendingVehicleImport::class)->pruneExpired())
    ->name('prune-vehicle-imports')->hourly()->withoutOverlapping();

Artisan::command('notifications:remind', function (ProcessingNotificationReminders $reminders) {
    $reminders->run();
})->purpose('Send scoped reminders for pending LTO work');

Schedule::command('notifications:remind')->everyMinute()->withoutOverlapping();
