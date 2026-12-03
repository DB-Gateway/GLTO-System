<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminArchivedDocumentCleanup
{
    /** Delete a removed request's files only if no remaining document or undo archive uses them. */
    public function cleanup(array $files): void
    {
        $files = collect($files)->filter(fn ($file) => ! empty($file['disk']) && ! empty($file['path']))
            ->unique(fn ($file) => $file['disk']."\0".$file['path']);
        foreach ($files as $file) {
            $referenced = false;
            foreach (['vehicle_registration_documents', 'imported_registration_documents', 'dealer_receipt_documents', 'area_transfer_documents'] as $table) {
                if (DB::table($table)->where('disk', $file['disk'])->where('path', $file['path'])->exists()) {
                    $referenced = true;
                    break;
                }
            }
            if (! $referenced) {
                foreach (['admin_timeline_undo_audits', 'imported_timeline_undo_audits'] as $table) {
                    foreach (DB::table($table)->whereNotNull('previous_state')->pluck('previous_state') as $state) {
                        $document = json_decode($state, true)['document'] ?? [];
                        if (($document['disk'] ?? null) === $file['disk'] && ($document['path'] ?? null) === $file['path']) {
                            $referenced = true;
                            break 2;
                        }
                    }
                }
            }
            if (! $referenced) {
                try {
                    Storage::disk($file['disk'])->delete($file['path']);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        }
    }
}
