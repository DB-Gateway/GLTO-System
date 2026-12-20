<?php

namespace App\Services;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\ManualVehicleDocument;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\VehicleImportDraft;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ResetLtoData
{
    public const TARGET_ALL = 'all';

    public const TARGET_RECORDS = 'records';

    public const TARGET_PAYMENT_REQUESTS = 'payment_requests';

    public const TARGET_IMPORT_DRAFTS = 'import_drafts';

    public const TARGET_DOCUMENTS = 'documents';

    public const TARGET_TRANSFER_HISTORY = 'transfer_history';

    public const TARGET_NOTIFICATIONS = 'notifications';

    public const TARGET_CANCELLED_UPLOADS = 'cancelled_uploads';

    public const TARGET_RFP_SEQUENCES = 'rfp_sequences';

    public const TARGET_ACTIVITY_LOGS = 'activity_logs';

    private const NUMBERED_TABLES = [
        'lto_records', 'payment_requests', 'payment_request_items', 'area_transfer_requests',
        'customer_transmittals', 'vehicle_import_drafts', 'vehicle_registration_documents',
        'imported_registration_documents', 'manual_vehicle_documents', 'dealer_receipt_documents',
        'area_transfer_documents', 'admin_timeline_undo_audits', 'imported_timeline_undo_audits',
        'cancelled_registration_upload_records', 'short_payment_drafts', 'short_payment_draft_records',
        'lto_record_edit_histories', 'user_activity_logs',
    ];

    /** @return array<string, array{title: string, description: string}> */
    public static function targetOptions(): array
    {
        return [
            self::TARGET_ALL => [
                'title' => 'All operational LTO data',
                'description' => 'Clear records, RFPs, drafts, documents, upload and transfer history, activity logs, and notifications for all users. Restart request numbers, transaction series numbers, and operational database IDs at 1.',
            ],
            self::TARGET_RECORDS => [
                'title' => 'Vehicle and customer processing records',
                'description' => 'Clear LTO records plus their customer transmittals, imported registrations, dealer receipts, and record-linked transfer history. Also resets unused transaction series numbers and restarts empty table IDs at 1.',
            ],
            self::TARGET_PAYMENT_REQUESTS => [
                'title' => 'Payment requests (RFPs)',
                'description' => 'Clear payment requests, their items, attached registration documents, and payment timeline undo history. Also resets transaction series numbers and restarts empty table IDs at 1.',
            ],
            self::TARGET_IMPORT_DRAFTS => [
                'title' => 'Saved import drafts',
                'description' => 'Clear all saved vehicle import drafts and their staged upload files.',
            ],
            self::TARGET_DOCUMENTS => [
                'title' => 'Uploaded registration and transfer documents',
                'description' => 'Clear OR/CR files, signed customer transmittals, imported registration documents, dealer receipts, transfer attachments, and their document records.',
            ],
            self::TARGET_TRANSFER_HISTORY => [
                'title' => 'Transfer history',
                'description' => 'Clear transfer requests, assignments, and transfer attachments while keeping vehicles and RFPs. Also resets unused transaction series numbers and restarts empty transfer IDs at 1.',
            ],
            self::TARGET_NOTIFICATIONS => [
                'title' => 'LTO notifications',
                'description' => 'Clear read and unread LTO notifications for all users. Users keep their browser notification subscriptions.',
            ],
            self::TARGET_CANCELLED_UPLOADS => [
                'title' => 'Cancelled registration upload history',
                'description' => 'Clear all saved cancelled OR/CR upload history entries across payment requests and vehicle records.',
            ],
            self::TARGET_RFP_SEQUENCES => [
                'title' => 'Request numbering and database IDs',
                'description' => 'Restart transaction series numbers, RFP numbers, and database IDs at 1 on empty LTO tables. Vehicle and payment item IDs with retained upload history stay reserved. RFP and series numbers start at 1 or follow the highest number still in use.',
            ],
            self::TARGET_ACTIVITY_LOGS => [
                'title' => 'Activity logs',
                'description' => 'Clear all user activity and IT Admin undo logs. User accounts and system settings are kept.',
            ],
        ];
    }

    /** @return list<string> */
    public static function targetValues(): array
    {
        return array_keys(self::targetOptions());
    }

    /** @return list<string> */
    public static function targetTitles(array $targets): array
    {
        $options = self::targetOptions();

        return array_values(array_map(
            static fn (string $target): string => $options[$target]['title'],
            array_values(array_filter($targets, static fn (string $target): bool => isset($options[$target]))),
        ));
    }

    /** @return array<string, int> */
    public function reset(array $targets = [self::TARGET_ALL]): array
    {
        $targets = array_values(array_unique($targets));
        $all = in_array(self::TARGET_ALL, $targets, true);
        if ($all) {
            $targets = [self::TARGET_ALL];
        }

        $failedFileDeletions = 0;
        $failedIdResets = 0;
        $counts = DB::transaction(function () use ($targets, $all, &$failedFileDeletions, &$failedIdResets): array {
            $counts = array_fill_keys([...self::NUMBERED_TABLES, 'lto_notifications', 'payment_request_sequences'], 0);
            if ($targets === [self::TARGET_NOTIFICATIONS]) {
                $counts['lto_notifications'] = LtoNotification::query()->delete();

                return $counts;
            }
            if ($targets === [self::TARGET_CANCELLED_UPLOADS]) {
                $counts['cancelled_registration_upload_records'] = DB::table('cancelled_registration_upload_records')->delete();

                return $counts;
            }

            // Match document writes: lock parent requests before their vehicle lines.
            PaymentRequest::query()->orderBy('id')->lockForUpdate()->get(['id']);
            PaymentRequestItem::query()->orderBy('id')->lockForUpdate()->get(['id']);
            LtoRecord::query()->orderBy('id')->lockForUpdate()->get(['id']);

            $resetRecords = $all || in_array(self::TARGET_RECORDS, $targets, true);
            $resetPayments = $all || in_array(self::TARGET_PAYMENT_REQUESTS, $targets, true);
            $resetDrafts = $all || in_array(self::TARGET_IMPORT_DRAFTS, $targets, true);
            $resetDocuments = $all || in_array(self::TARGET_DOCUMENTS, $targets, true);
            $resetTransfers = $all || in_array(self::TARGET_TRANSFER_HISTORY, $targets, true);
            $resetActivityLogs = $all || in_array(self::TARGET_ACTIVITY_LOGS, $targets, true);
            $resetSequences = $all
                || in_array(self::TARGET_RFP_SEQUENCES, $targets, true)
                || $resetPayments
                || $resetRecords
                || $resetTransfers
                || $resetActivityLogs;

            if ($resetRecords) {
                // Preserve dropdown values entered only on old vehicle records.
                LtoReferenceOption::preserveRecordOptions();
            }

            // Snapshot paths before deletion; if the transaction rolls back, no file is touched.
            $documents = $this->filesToDelete($all, $resetRecords, $resetPayments, $resetDrafts, $resetDocuments, $resetTransfers);

            if ($all || in_array(self::TARGET_NOTIFICATIONS, $targets, true)) {
                // Count the notifications before deleting subjects cascades to their inbox entries.
                $counts['lto_notifications'] = LtoNotification::query()->delete();
            }
            if ($all || in_array(self::TARGET_CANCELLED_UPLOADS, $targets, true)) {
                $counts['cancelled_registration_upload_records'] = DB::table('cancelled_registration_upload_records')->delete();
            }
            if ($resetActivityLogs && Schema::hasTable('user_activity_logs')) {
                $counts['user_activity_logs'] = DB::table('user_activity_logs')->delete();
            }

            if ($resetDrafts) {
                $counts['vehicle_import_drafts'] = VehicleImportDraft::query()->delete();
            }

            // A document-only reset keeps all processing records and request statuses.
            if ($resetDocuments) {
                $counts['vehicle_registration_documents'] = VehicleRegistrationDocument::query()->delete();
                $counts['imported_registration_documents'] = ImportedRegistrationDocument::query()->delete();
                $counts['manual_vehicle_documents'] = ManualVehicleDocument::query()->delete();
                $counts['dealer_receipt_documents'] = DealerReceiptDocument::query()->delete();
                $counts['area_transfer_documents'] = AreaTransferDocument::query()->delete();
            }

            if ($resetDocuments || $resetRecords) {
                $counts['customer_transmittals'] = CustomerTransmittal::query()->delete();
                if (! $resetRecords) {
                    LtoRecord::query()
                        ->whereNotNull('customer_transmittal_includes_plate')
                        ->update(['customer_transmittal_includes_plate' => null]);
                }
            }

            if ($resetTransfers) {
                if (! $resetDocuments) {
                    $counts['area_transfer_documents'] = AreaTransferDocument::query()->delete();
                }
                $counts['area_transfer_requests'] = AreaTransferRequest::query()->delete();
            }

            if ($resetPayments) {
                if (! $resetDocuments) {
                    $counts['vehicle_registration_documents'] = VehicleRegistrationDocument::query()
                        ->whereIn('payment_request_item_id', PaymentRequestItem::query()->select('id'))
                        ->delete();
                }
                if (! $resetRecords) {
                    $deletedSeriesCodes = PaymentRequest::query()
                        ->whereNotNull('request_series_code')
                        ->pluck('request_series_code')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();
                    $linkedRecordIds = PaymentRequestItem::query()
                        ->whereNotNull('lto_record_id')
                        ->pluck('lto_record_id')
                        ->unique()
                        ->values()
                        ->all();
                    if ($linkedRecordIds !== [] || $deletedSeriesCodes !== []) {
                        LtoRecord::query()
                            ->where(function ($query) use ($linkedRecordIds, $deletedSeriesCodes): void {
                                if ($linkedRecordIds !== []) {
                                    $query->whereIn('id', $linkedRecordIds);
                                }
                                if ($deletedSeriesCodes !== []) {
                                    $query->orWhereIn('request_series_code', $deletedSeriesCodes);
                                }
                            })
                            ->update(['request_series_code' => null]);
                    }
                }
                if (Schema::hasTable('short_payment_draft_records')) {
                    $counts['short_payment_draft_records'] = DB::table('short_payment_draft_records')->delete();
                }
                if (Schema::hasTable('short_payment_drafts')) {
                    $counts['short_payment_drafts'] = DB::table('short_payment_drafts')->delete();
                }
                $counts['admin_timeline_undo_audits'] = DB::table('admin_timeline_undo_audits')->delete();
                $counts['payment_request_items'] = PaymentRequestItem::query()->delete();
                $counts['payment_requests'] = PaymentRequest::query()->delete();
            }

            if ($resetRecords) {
                if (! $resetDocuments) {
                    $counts['imported_registration_documents'] = ImportedRegistrationDocument::query()->delete();
                    $counts['manual_vehicle_documents'] = ManualVehicleDocument::query()->delete();
                    $counts['dealer_receipt_documents'] = DealerReceiptDocument::query()->delete();
                }
                if (! $resetTransfers) {
                    $transferIds = AreaTransferRequest::query()->whereNotNull('lto_record_id')->select('id');
                    if (! $resetDocuments) {
                        $counts['area_transfer_documents'] += AreaTransferDocument::query()
                            ->whereIn('area_transfer_request_id', $transferIds)
                            ->delete();
                    }
                    $counts['area_transfer_requests'] += AreaTransferRequest::query()
                        ->whereNotNull('lto_record_id')
                        ->delete();
                }
                if (Schema::hasTable('lto_record_edit_histories')) {
                    $counts['lto_record_edit_histories'] = DB::table('lto_record_edit_histories')->delete();
                }
                if (Schema::hasTable('short_payment_draft_records')) {
                    $counts['short_payment_draft_records'] += DB::table('short_payment_draft_records')->delete();
                }
                if (Schema::hasTable('short_payment_drafts')) {
                    $counts['short_payment_drafts'] += DB::table('short_payment_drafts')->delete();
                }
                $counts['imported_timeline_undo_audits'] = DB::table('imported_timeline_undo_audits')->delete();
                $counts['lto_records'] = LtoRecord::query()->delete();
            }

            if ($resetSequences) {
                $counts['payment_request_sequences'] = DB::table('payment_request_sequences')->delete();
                $this->restartEmptyTableIds($failedIdResets);
            }

            DB::afterCommit(function () use ($documents, &$failedFileDeletions): void {
                foreach ($documents as $document) {
                    try {
                        if (! Storage::disk($document['disk'])->delete($document['path'])) {
                            throw new \RuntimeException('Document storage did not delete the file.');
                        }
                    } catch (\Throwable $exception) {
                        $failedFileDeletions++;
                        report(new \RuntimeException(
                            "An uploaded file could not be removed during LTO reset ({$document['disk']}: {$document['path']}).",
                            0,
                            $exception,
                        ));
                    }
                }
            });

            return $counts;
        });

        return [...$counts, 'failed_file_deletions' => $failedFileDeletions, 'failed_id_resets' => $failedIdResets];
    }

    private function restartEmptyTableIds(int &$failures): void
    {
        $connection = DB::connection();
        $tables = array_filter(
            self::NUMBERED_TABLES,
            fn (string $table) => Schema::hasTable($table) && $connection->table($table)->doesntExist(),
        );
        // Cancelled uploads store a vehicle or payment item ID without a foreign key or subject type.
        if (! in_array('cancelled_registration_upload_records', $tables, true)) {
            $tables = array_diff($tables, ['lto_records', 'payment_request_items']);
        }

        if ($connection->getDriverName() === 'sqlite') {
            $connection->table('sqlite_sequence')->whereIn('name', $tables)->delete();

            return;
        }

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new \RuntimeException('Restarting LTO database IDs requires SQLite, MySQL, or MariaDB.');
        }

        // ALTER TABLE implicitly commits on MySQL and MariaDB. Run it only after the deletions commit.
        $connection->afterCommit(function () use ($connection, $tables, &$failures): void {
            foreach ($tables as $table) {
                try {
                    $name = $connection->getQueryGrammar()->wrapTable($table);
                    $connection->statement("ALTER TABLE {$name} AUTO_INCREMENT = 1");
                    if ($connection->table($table)->min('id') > 1) {
                        throw new \RuntimeException('A new row was inserted before numbering restarted.');
                    }
                } catch (\Throwable $exception) {
                    $failures++;
                    report(new \RuntimeException("Could not restart database IDs for {$table}.", 0, $exception));
                }
            }
        });
    }

    /** @return Collection<int, array{disk: string, path: string}> */
    private function filesToDelete(bool $all, bool $records, bool $payments, bool $drafts, bool $documents, bool $transfers): Collection
    {
        $files = collect();
        $append = static function (Collection $files, $query): Collection {
            return $files->concat($query->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path'])));
        };

        if ($all || $documents || $records) {
            $files = $append($files, ManualVehicleDocument::query());
            $files = $append($files, CustomerTransmittal::query()->whereNotNull('disk')->whereNotNull('path'));
            $files = $files->concat(
                CustomerTransmittal::query()
                    ->whereNotNull('bank_receipt_disk')
                    ->whereNotNull('bank_receipt_path')
                    ->get(['bank_receipt_disk', 'bank_receipt_path'])
                    ->map(fn ($transmittal) => [
                        'disk' => $transmittal->bank_receipt_disk,
                        'path' => $transmittal->bank_receipt_path,
                    ])
            );
        }

        if ($all || $documents) {
            $files = $append($files, VehicleRegistrationDocument::query());
            $files = $append($files, ImportedRegistrationDocument::query());
            $files = $append($files, DealerReceiptDocument::query());
            $files = $append($files, AreaTransferDocument::query());
        } else {
            if ($payments) {
                $files = $append($files, VehicleRegistrationDocument::query()
                    ->whereIn('payment_request_item_id', PaymentRequestItem::query()->select('id')));
            }
            if ($records) {
                $files = $append($files, ImportedRegistrationDocument::query());
                $files = $append($files, DealerReceiptDocument::query());
                $files = $append($files, AreaTransferDocument::query()->whereIn(
                    'area_transfer_request_id',
                    AreaTransferRequest::query()->whereNotNull('lto_record_id')->select('id'),
                ));
            }
            if ($transfers) {
                $files = $append($files, AreaTransferDocument::query());
            }
        }

        // Undo archives can retain a document path after the active row is removed.
        if ($all || $payments) {
            $files = $this->appendAuditFiles($files, 'admin_timeline_undo_audits');
        }
        if ($all || $records) {
            $files = $this->appendAuditFiles($files, 'imported_timeline_undo_audits');
        }

        if ($all || $documents) {
            $files = $this->appendDirectoryFiles($files, false);
        }
        if ($all || $drafts) {
            $files = $this->appendDirectoryFiles($files, true);
        }

        return $files->unique(fn (array $file): string => $file['disk']."\0".$file['path'])->values();
    }

    /** @param Collection<int, array{disk: string, path: string}> $files
     *  @return Collection<int, array{disk: string, path: string}>
     */
    private function appendAuditFiles(Collection $files, string $table): Collection
    {
        foreach (DB::table($table)->whereNotNull('previous_state')->pluck('previous_state') as $state) {
            $state = is_string($state) ? json_decode($state, true) : $state;
            $document = is_array($state) ? ($state['document'] ?? null) : null;
            if (is_array($document) && ! empty($document['disk']) && ! empty($document['path'])) {
                $files->push(['disk' => $document['disk'], 'path' => $document['path']]);
            }
        }

        return $files;
    }

    /** @param Collection<int, array{disk: string, path: string}> $files
     *  @return Collection<int, array{disk: string, path: string}>
     */
    private function appendDirectoryFiles(Collection $files, bool $includeImportDrafts): Collection
    {
        if ($includeImportDrafts) {
            // Import drafts always live on the private local disk. Do not sweep
            // document folders when the administrator selected drafts only.
            $directories = ['local' => ['vehicle-imports']];
        } else {
            $directories = ['local' => ['registration-documents', 'transfer-documents', 'dealer-receipts', 'customer-transmittals']];
        }

        if ($includeImportDrafts) {
            foreach ($directories['local'] as $path) {
                $files = $files->concat(collect(Storage::disk('local')->allFiles($path))
                    ->map(fn (string $file): array => ['disk' => 'local', 'path' => $file]));
            }

            return $files;
        }

        $disks = $files->pluck('disk')
            ->push((string) config('registration-documents.disk', 'registration_documents'))
            ->push('registration_documents')
            ->unique();
        foreach ($disks as $disk) {
            $directories[$disk] = [...($directories[$disk] ?? []), 'requests', 'imported-registrations', 'dealer-receipts', 'transfer-documents', 'customer-transmittals', 'manual-entries', 'manual-drafts'];
        }

        foreach ($directories as $disk => $paths) {
            foreach (array_unique($paths) as $path) {
                $files = $files->concat(collect(Storage::disk($disk)->allFiles($path))
                    ->map(fn (string $file): array => ['disk' => $disk, 'path' => $file]));
            }
        }

        return $files;
    }
}
