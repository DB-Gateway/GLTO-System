<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RecoveryUploadInventory
{
    /** @return iterable<array{disk: string, path: string}> */
    public function references(): iterable
    {
        $connection = DB::connection();
        $schema = $connection->getDriverName() === 'sqlite' ? 'main' : $connection->getDatabaseName();
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, false);
        $documentTables = [
            'area_transfer_documents', 'customer_transmittals', 'dealer_receipt_documents',
            'imported_registration_documents', 'manual_vehicle_documents', 'vehicle_registration_documents',
        ];

        foreach (array_intersect($documentTables, $tables) as $table) {
            foreach (DB::table($table)->whereNotNull('disk')->whereNotNull('path')->select('disk', 'path')->cursor() as $row) {
                if (filled($row->disk) && filled($row->path)) {
                    yield ['disk' => $row->disk, 'path' => $row->path];
                }
            }
        }

        foreach (array_intersect(['admin_timeline_undo_audits', 'imported_timeline_undo_audits'], $tables) as $table) {
            foreach (DB::table($table)->whereNotNull('previous_state')->select('previous_state')->cursor() as $row) {
                $previous = is_string($row->previous_state) ? json_decode($row->previous_state, true) : $row->previous_state;
                $document = $previous['document'] ?? null;
                if (filled($document['disk'] ?? null) && filled($document['path'] ?? null)) {
                    yield ['disk' => $document['disk'], 'path' => $document['path']];
                }
            }
        }

        if (in_array('users', $tables, true) && DB::getSchemaBuilder()->hasColumn('users', 'profile_photo_path')) {
            foreach (DB::table('users')->whereNotNull('profile_photo_path')->select('profile_photo_path')->cursor() as $row) {
                $path = ltrim(str_replace('\\', '/', $row->profile_photo_path), '/');
                $path = preg_replace('#^(public|storage)/+#i', '', $path);
                if ($path !== '') {
                    yield ['disk' => 'public', 'path' => $path];
                }
            }
        }

        if (in_array('vehicle_import_drafts', $tables, true)) {
            foreach (DB::table('vehicle_import_drafts')->where('expires_at', '>', now())->select('token')->cursor() as $row) {
                yield ['disk' => 'local', 'path' => 'vehicle-imports/'.$row->token.'.json'];
            }
        }
    }

    /** @return iterable<array{disk: string, path: string}> */
    public function storedFiles(): iterable
    {
        $directories = [
            'local' => ['registration-documents', 'transfer-documents', 'vehicle-imports', 'dealer-receipts', 'customer-transmittals'],
            'public' => ['profile-photos'],
        ];

        $registrationFolders = [
            'requests', 'imported-registrations', 'dealer-receipts', 'customer-transmittals', 'manual-entries', 'manual-drafts',
        ];
        $registrationDisks = array_unique(['local', 'registration_documents', config('registration-documents.disk', 'registration_documents')]);
        foreach ($registrationDisks as $name) {
            $directories[$name] = array_unique([...($directories[$name] ?? []), ...$registrationFolders]);
        }

        foreach ($directories as $name => $folders) {
            $disk = Storage::disk($name);
            foreach ($folders as $folder) {
                foreach ($disk->allFiles($folder) as $path) {
                    // Pending import writes publish their JSON through temporary files and locks.
                    if (! in_array(pathinfo($path, PATHINFO_EXTENSION), ['tmp', 'lock'], true)
                        && ! str_starts_with(basename($path), '.')) {
                        yield ['disk' => $name, 'path' => $path];
                    }
                }
            }
        }
    }
}
