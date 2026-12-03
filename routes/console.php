<?php

use App\Services\DatabaseBackup;
use App\Services\PendingVehicleImport;
use App\Services\ProcessingNotificationReminders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('db:backup', function (DatabaseBackup $backup) {
    $this->info('Creating database backup snapshot...');
    $result = $backup->create([], true);
    $targetPath = storage_path('app/private/database-backups/' . $result['filename']);
    if (file_exists($result['path']) && $result['path'] !== $targetPath) {
        copy($result['path'], $targetPath);
    }
    $this->info("Backup successfully created: {$result['filename']}");
})->purpose('Create a full snapshot backup of the current database');

Schedule::command('db:backup')->daily()->at('02:00')->name('daily-database-backup');

Schedule::call(fn () => app(PendingVehicleImport::class)->pruneExpired())
    ->name('prune-vehicle-imports')->hourly()->withoutOverlapping();

Artisan::command('notifications:remind', function (ProcessingNotificationReminders $reminders) {
    $reminders->run();
})->purpose('Send scoped reminders for pending LTO work');

Schedule::command('notifications:remind')->everyMinute()->withoutOverlapping();
