<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AdminRegistrationUndo
{
    public function undo(PaymentRequest $rfp, PaymentRequestItem $item, User $actor, string $token, string $action, ?VehicleRegistrationDocument $document = null): void
    {
        Gate::forUser($actor)->authorize('administer-processing-records');
        DB::transaction(function () use ($rfp, $item, $actor, $token, $action, $document) {
            $request = PaymentRequest::whereKey($rfp->id)->lockForUpdate()->firstOrFail();
            $items = $request->items()->orderBy('id')->lockForUpdate()->get();
            $item = $items->firstWhere('id', $item->id);
            abort_unless($item, 404);
            if (! hash_equals(app(AdminRecordMaintenance::class)->stateToken($request), $token)) {
                throw ValidationException::withMessages(['maintenance' => 'This request changed. Refresh the page before undoing a step.']);
            }
            $records = LtoRecord::whereKey($items->pluck('lto_record_id')->filter()->all())->orderBy('id')->lockForUpdate()->get();
            $record = $records->firstWhere('id', $item->lto_record_id);
            if ($request->request_type !== LtoRequestWorkflow::REGISTRATION || ! $record
                || ! in_array($request->status, ['For Approval', 'Approved', 'Paid', 'Accomplished', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true)
                || $records->contains(fn ($unit) => $unit->isAwaitingTransfer())
                || $record->paymentRequests()->where('payment_requests.id', '<>', $request->id)->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->exists()
                || $request->shortPaymentRfps()->whereNotIn('status', ['Cancelled', 'Rejected'])->exists()) {
                throw ValidationException::withMessages(['maintenance' => 'Resolve related transfers and short payments before undoing this registration step.']);
            }

            $previous = ['request' => $request->getAttributes(), 'item' => $item->getAttributes(), 'vehicle' => $record->getAttributes()];
            if ($action === 'document') {
                $doc = $item->registrationDocuments()->whereKey($document?->id)->lockForUpdate()->firstOrFail();
                $previous['document'] = $doc->getAttributes();
                // Archive metadata; the original file remains in private storage.
                $doc->delete();
                $item->update(['registration_verified_by' => null, 'registration_verified_at' => null,
                    'has_physical_plate' => false]);
                $record->update(['has_physical_plate' => false, 'updated_by' => $actor->id]);
            } elseif ($action === 'plate') {
                if (! $record->has_physical_plate) {
                    throw ValidationException::withMessages(['maintenance' => 'Physical plate availability is already not confirmed.']);
                }
                $record->update(['has_physical_plate' => false, 'updated_by' => $actor->id]);
                $item->update(['has_physical_plate' => false]);
            } elseif ($action === 'verification') {
                if (! $item->registration_verified_at) {
                    throw ValidationException::withMessages(['maintenance' => 'This vehicle has no verification to undo.']);
                }
                $item->update(['registration_verified_by' => null, 'registration_verified_at' => null]);
            } elseif ($action === 'original_cr') {
                if (! $record->has_original_cr && ! $item->has_original_cr) {
                    throw ValidationException::withMessages(['maintenance' => 'Original CR confirmation is already not set.']);
                }
                $record->update([
                    'has_original_cr' => false,
                    'original_cr_confirmed_at' => null,
                    'original_cr_confirmed_by' => null,
                    'updated_by' => $actor->id,
                ]);
                $item->update(['has_original_cr' => false]);
            } else {
                abort(404);
            }
            DB::table('admin_timeline_undo_audits')->insert([
                'payment_request_id' => $request->id, 'payment_request_item_id' => $item->id,
                'user_id' => $actor->id, 'action' => $action,
                'previous_state' => json_encode($previous, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (in_array($request->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $request->update(['status' => 'Processing', 'closed_by' => null, 'closed_at' => null,
                    'finished_by' => null, 'finished_at' => null,
                    'notes' => trim(($request->notes ? $request->notes."\n" : '')."Registration {$action} undone by {$actor->name} on ".now('Asia/Manila')->format('M d, Y g:i A'))]);
                foreach ($records as $unit) {
                    if (! $unit->wasImportedClosed() && in_array($unit->status, ['Closed', 'Completed', 'Registered'], true)
                        && ! $unit->paymentRequests()->where('payment_requests.id', '<>', $request->id)
                            ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->exists()) {
                        $unit->update(['status' => 'Under Registration', 'yana_status' => 'For Request', 'updated_by' => $actor->id]);
                    }
                }
            }
        });
    }
}
