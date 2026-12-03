<?php

namespace App\Services;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AdminImportedTimelineUndo
{
    public function stateToken(LtoRecord $record): string
    {
        $documents = $record->importedRegistrationDocuments()->orderBy('id')->get()->map(fn ($document) => $document->getAttributes())->all();

        return hash('sha256', json_encode([$record->getAttributes(), $documents], JSON_THROW_ON_ERROR));
    }

    public function undo(LtoRecord $record, User $actor, string $action, string $token): void
    {
        Gate::forUser($actor)->authorize('administer-processing-records');
        DB::transaction(function () use ($record, $actor, $action, $token) {
            $current = LtoRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $documents = $current->importedRegistrationDocuments()->orderBy('id')->lockForUpdate()->get();
            if (! $current->wasImportedClosed() || $current->paymentRequests()->exists() || $current->isAwaitingTransfer()) {
                throw ValidationException::withMessages(['undo' => 'This imported registration cannot be changed while it has a linked request or a pending transfer.']);
            }
            if (! hash_equals($this->stateToken($current), $token)) {
                throw ValidationException::withMessages(['undo' => 'This registration changed. Refresh the page and try again.']);
            }

            $previous = ['status' => $current->status, 'has_physical_plate' => $current->has_physical_plate];
            if ($action === 'physical_plate') {
                if (! $current->has_physical_plate) {
                    throw ValidationException::withMessages(['undo' => 'Physical plate availability is already not confirmed.']);
                }
                $current->has_physical_plate = false;
            } else {
                if (! array_key_exists($action, ImportedRegistrationDocument::TYPES)) {
                    throw ValidationException::withMessages(['undo' => 'Select a valid registration step.']);
                }
                $document = $documents->firstWhere('document_type', $action);
                if (! $document) {
                    throw ValidationException::withMessages(['undo' => 'This document is already absent.']);
                }
                // Keep the private file and its complete metadata in the audit record.
                $previous['document'] = $document->getAttributes();
                $document->delete();
            }
            $current->status = 'On Going';
            $current->updated_by = $actor->id;
            $current->save();
            DB::table('imported_timeline_undo_audits')->insert([
                'lto_record_id' => $current->id, 'user_id' => $actor->id, 'action' => $action,
                'previous_state' => json_encode($previous, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
}
