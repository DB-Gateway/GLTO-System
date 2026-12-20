<?php

namespace App\Http\Controllers;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\VehicleRegistrationWorkflow;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class VehicleRegistrationController extends Controller
{
    public function __construct(
        private readonly VehicleRegistrationWorkflow $workflow,
        private readonly RequestActivityLock $activityLock = new RequestActivityLock
    ) {}

    public function activityStatus(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeActivityViewer($request, $rfp);
        $conflict = $this->activityLock->checkRequest($rfp, $request->user());

        return response()->json([
            'in_conflict' => $conflict !== null,
            'conflict' => $conflict,
        ]);
    }

    public function acquireActivity(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeActivityViewer($request, $rfp);
        $conflict = $this->activityLock->checkRequest($rfp, $request->user());
        if ($conflict !== null) {
            return response()->json([
                'success' => false,
                'in_conflict' => true,
                'conflict' => $conflict,
            ], 422);
        }

        $this->authorizeProcessor($request, $rfp);
        $action = (string) $request->input('action', 'uploading registration documents');
        $conflict = $this->activityLock->acquireRequest($rfp, $request->user(), $action);

        return response()->json([
            'success' => $conflict === null,
            'in_conflict' => $conflict !== null,
            'conflict' => $conflict,
        ], $conflict !== null ? 422 : 200);
    }

    public function releaseActivity(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->activityLock->releaseRequest($rfp, $request->user());

        return response()->json(['success' => true]);
    }

    public function store(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeActivityViewer($request, $rfp);
        $this->assertRequestActivityAvailable($rfp, $request);
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        abort_if($item->record?->isDestinationReturnedTransferViewer($request->user()) || $rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');

        $keepActivityLock = $request->boolean('keep_activity_lock');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'uploading registration documents', function () use ($request, $rfp, $item) {
            return $this->mutate($rfp, function () use ($request, $rfp, $item) {
                $request->validate([
                    'official_receipt' => ['nullable', 'required_without:certificate_of_registration', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                    'certificate_of_registration' => ['nullable', 'required_without:official_receipt', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                    'validation_only' => ['sometimes', 'boolean'],
                    'has_physical_plate' => ['nullable', 'boolean'],
                    'physical_plate_confirmed' => ['nullable', 'boolean'],
                    'mismatch_acknowledged' => ['sometimes', 'boolean'],
                    'keep_activity_lock' => ['sometimes', 'boolean'],
                ]);
                $files = [];
                foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
                    if ($request->hasFile($type)) {
                        $files[$type] = $request->file($type);
                    }
                }
                if ($request->boolean('validation_only')) {
                    \App\Services\UserActivityLogger::skipRequest($request);
                    $this->workflow->checkDocuments($rfp, $item, $files, $request->user(), $request->boolean('mismatch_acknowledged'));

                    return;
                }
                $hasPhysicalPlate = $request->has('has_physical_plate') ? $request->boolean('has_physical_plate') : null;
                $uploadedTypes = array_keys($files);
                $previousDocs = [];
                foreach ($item->registrationDocuments()->whereIn('document_type', $uploadedTypes)->get() as $existingDoc) {
                    $previousDocs[] = [
                        'row' => $existingDoc->getAttributes(),
                        'archive' => \App\Services\UserActivityLogger::archiveFile($existingDoc->disk, $existingDoc->path),
                    ];
                }
                $itemBefore = $item->only([
                    'has_physical_plate',
                    'registration_verified_by',
                    'registration_verified_at',
                    'registration_review_notes',
                    'registration_correction_requested_at',
                ]);
                $itemBefore['unit_snapshot'] = $item->getRawOriginal('unit_snapshot');
                $recordBefore = $item->record?->only([
                    'status',
                    'yana_status',
                    'has_physical_plate',
                    'model',
                    'color',
                    'address',
                    'mv_file_no',
                    'plate_assignment',
                    'updated_by',
                ]);
                $rfpBefore = $rfp->only(['status', 'closed_by', 'closed_at', 'finished_by', 'finished_at']);

                $this->workflow->store($rfp, $item, $files, $request->user(),
                    $request->hasFile('certificate_of_registration') ? $hasPhysicalPlate : null,
                    $request->boolean('mismatch_acknowledged'),
                    $request->boolean('physical_plate_confirmed'));

                $savedDocs = $item->registrationDocuments()->whereIn('document_type', $uploadedTypes)->get();
                $docNames = $savedDocs->map(fn ($d) => (\App\Models\VehicleRegistrationDocument::TYPES[$d->document_type] ?? $d->document_type)." ({$d->original_name})")->implode(' & ');
                $rfpRef = $rfp->request_series_code ?: $rfp->rfp_number;
                $csLabel = $item->record?->cs_no ?: $rfpRef;
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.document.uploaded',
                    description: "Uploaded {$docNames} for CS #{$csLabel} on {$rfpRef}.",
                    subject: $rfp,
                    subjectLabel: $csLabel,
                    beforeState: $previousDocs !== [] ? ['replaced' => count($previousDocs)] : null,
                    afterState: ['documents' => $savedDocs->pluck('original_name', 'document_type')->all()],
                    undoHandler: 'undo_registration_document_uploaded',
                    undoPayload: [
                        'document_ids' => $savedDocs->pluck('id')->all(),
                        'previous_documents' => $previousDocs,
                        'item_id' => $item->id,
                        'item_before' => $itemBefore,
                        'record_id' => $item->lto_record_id,
                        'record_before' => $recordBefore,
                        'rfp_id' => $rfp->id,
                        'rfp_before' => $rfpBefore,
                    ],
                    actor: $request->user(),
                    request: $request,
                    paymentRequestId: $rfp->id,
                );
            }, $request->boolean('validation_only')
                ? 'OR and CR checked. The documents are ready to upload.'
                : 'Vehicle registration documents saved. Requests without a confirmed physical plate are Partially Registered.',
                function () use ($item, $request) {
                    if ($request->boolean('validation_only')) {
                        return ['validated' => true];
                    }
                    $savedItem = $item->fresh('record');

                    return ['values' => $savedItem->record?->only(['model', 'color', 'address', 'mv_file_no', 'plate_assignment'])
                        ?? array_intersect_key($savedItem->unit_snapshot ?? [], array_flip(['model', 'color', 'address', 'mv_file_no', 'plate_assignment']))];
                });
        }, releaseOnFinish: ! $keepActivityLock);
    }

    public function updatePhysicalPlate(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        abort_if($item->record?->isReadOnlyReturnedTransferFor($request->user()) || $rfp->isReadOnlyReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');
        $request->validate([
            'has_physical_plate' => ['required', 'boolean'],
            'physical_plate_confirmed' => ['accepted'],
        ], [
            'physical_plate_confirmed.accepted' => 'Confirm whether this vehicle has a physical plate before saving the change.',
        ]);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'confirming physical plate', function () use ($request, $rfp, $item) {
            return $this->mutate($rfp, function () use ($rfp, $item, $request) {
                $itemBefore = $item->only(['has_physical_plate']);
                $recordBefore = $item->record?->only(['has_physical_plate', 'status', 'updated_by']);
                $rfpBefore = $rfp->only(['status', 'closed_at', 'closed_by']);
                $newVal = $request->boolean('has_physical_plate');
                $this->workflow->updatePhysicalPlate($rfp, $item, $request->user(), $newVal);
                if ($item->record) {
                    \App\Services\LtoRecordEditHistoryService::recordChanges(
                        $item->record,
                        ['has_physical_plate' => (bool) ($recordBefore['has_physical_plate'] ?? false)],
                        ['has_physical_plate' => $newVal],
                        $request->user(),
                        'inline_update',
                        ['has_physical_plate'],
                    );
                }
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.physical_plate.updated',
                    description: ($newVal ? 'Confirmed' : 'Unchecked').' physical plate on request '.($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $item->record ?? $rfp,
                    subjectLabel: $item->record?->cs_no ?: ($rfp->request_series_code ?: $rfp->rfp_number),
                    beforeState: $itemBefore,
                    afterState: ['has_physical_plate' => $newVal],
                    undoHandler: 'undo_registration_item_state',
                    undoPayload: [
                        'item_id' => $item->id, 'item_before' => $itemBefore,
                        'record_id' => $item->lto_record_id, 'record_before' => $recordBefore,
                        'rfp_id' => $rfp->id, 'rfp_before' => $rfpBefore,
                    ],
                    actor: $request->user(),
                    request: $request,
                    paymentRequestId: $rfp->id,
                );
            },
                'Physical plate availability saved.',
                fn () => ['has_physical_plate' => (bool) $item->fresh()->has_physical_plate]);
        });
    }

    public function updateOriginalCr(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        abort_if($item->record?->isReadOnlyReturnedTransferFor($request->user()) || $rfp->isReadOnlyReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');
        $request->validate([
            'has_original_cr' => ['required', 'boolean'],
            'original_cr_confirmed' => ['accepted'],
        ], [
            'original_cr_confirmed.accepted' => 'Confirm whether this vehicle has an Original CR copy before saving the change.',
        ]);

        $hasOriginalCr = $request->boolean('has_original_cr');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'confirming original CR copy', function () use ($request, $rfp, $item, $hasOriginalCr) {
            return $this->mutate($rfp, function () use ($rfp, $item, $request, $hasOriginalCr) {
                $itemBefore = $item->only(['has_original_cr']);
                $recordBefore = $item->record ? [
                    'has_original_cr' => (bool) $item->record->has_original_cr,
                    'original_cr_confirmed_at' => $item->record->original_cr_confirmed_at?->toDateTimeString(),
                    'original_cr_confirmed_by' => $item->record->original_cr_confirmed_by,
                ] : null;
                $this->workflow->updateOriginalCr($rfp, $item, $request->user(), $hasOriginalCr);
                if ($item->record) {
                    \App\Services\LtoRecordEditHistoryService::recordChanges(
                        $item->record,
                        ['has_original_cr' => (bool) ($recordBefore['has_original_cr'] ?? false)],
                        ['has_original_cr' => $hasOriginalCr],
                        $request->user(),
                        'inline_update',
                        ['has_original_cr'],
                    );
                }
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.original_cr.updated',
                    description: ($hasOriginalCr ? 'Confirmed' : 'Undid').' Original CR copy on request '.($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $item->record ?? $rfp,
                    subjectLabel: $item->record?->cs_no ?: ($rfp->request_series_code ?: $rfp->rfp_number),
                    beforeState: $recordBefore ?? $itemBefore,
                    afterState: ['has_original_cr' => $hasOriginalCr],
                    undoHandler: 'undo_registration_item_state',
                    undoPayload: [
                        'item_id' => $item->id, 'item_before' => $itemBefore,
                        'record_id' => $item->lto_record_id, 'record_before' => $recordBefore,
                        'rfp_id' => $rfp->id,
                    ],
                    actor: $request->user(),
                    request: $request,
                    paymentRequestId: $rfp->id,
                );
            },
                $hasOriginalCr ? 'Original CR copy confirmed.' : 'Original CR copy confirmation undone.',
                fn () => ['has_original_cr' => $hasOriginalCr]);
        });
    }

    public function reopenRequest(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        return $this->saveRequestState($request, $rfp, $item, true);
    }

    public function saveRequest(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        return $this->saveRequestState($request, $rfp, $item, false);
    }

    private function saveRequestState(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, bool $reopen): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        abort_if($item->record?->isDestinationReturnedTransferViewer($request->user()) || $rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');
        return $this->activityLock->runWithRequestLock($rfp, $request->user(), $reopen ? 'reopening registration request' : 'saving registration request', function () use ($request, $rfp, $item, $reopen) {
            return $this->mutate($rfp, function () use ($rfp, $item, $request, $reopen) {
                $itemBefore = ['registration_correction_requested_at' => $item->registration_correction_requested_at?->toDateTimeString()];
                $this->workflow->setRequestReopened($rfp, $item, $request->user(), $reopen);
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: $reopen ? 'registration.reopened' : 'registration.saved',
                    description: ($reopen ? 'Reopened' : 'Saved').' registration request on '.($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $rfp,
                    subjectLabel: $item->record?->cs_no ?: ($rfp->request_series_code ?: $rfp->rfp_number),
                    beforeState: $itemBefore,
                    afterState: ['reopened' => $reopen],
                    undoHandler: 'undo_registration_item_state',
                    undoPayload: ['item_id' => $item->id, 'item_before' => $itemBefore],
                    actor: $request->user(),
                    request: $request,
                );
            },
                $reopen ? 'Registration request reopened and is in progress.' : 'Registration request saved.');
        });
    }

    public function undo(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item, $document);
        abort_if($item->record?->isDestinationReturnedTransferViewer($request->user()) || $rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'removing a registration document', function () use ($request, $rfp, $item, $document) {
            return $this->mutate($rfp, function () use ($rfp, $item, $document, $request) {
                $docRow = $document->getAttributes();
                $archive = \App\Services\UserActivityLogger::archiveFile($document->disk, $document->path);
                $itemBefore = $item->only(['has_physical_plate', 'registration_verified_by', 'registration_verified_at', 'registration_review_notes']);
                $recordBefore = $item->record?->only(['status', 'has_physical_plate']);
                $rfpBefore = $rfp->only(['status', 'closed_by', 'closed_at']);
                $this->workflow->undo($rfp, $item, $document, $request->user());
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.document.undone',
                    description: "Removed {$docRow['document_type']} ({$docRow['original_name']}) on ".($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $rfp,
                    subjectLabel: $item->record?->cs_no ?: ($rfp->request_series_code ?: $rfp->rfp_number),
                    beforeState: ['document_type' => $docRow['document_type'], 'original_name' => $docRow['original_name']],
                    afterState: null,
                    undoHandler: 'undo_registration_document_undone',
                    undoPayload: [
                        'document_row' => $docRow, 'archive' => $archive,
                        'item_id' => $item->id, 'item_before' => $itemBefore,
                        'record_id' => $item->lto_record_id, 'record_before' => $recordBefore,
                        'rfp_id' => $rfp->id, 'rfp_before' => $rfpBefore,
                    ],
                    actor: $request->user(),
                    request: $request,
                );
            },
                'The uploaded document was removed. You can now choose a replacement.');
        });
    }

    public function download(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document)
    {
        $this->authorizeDocumentViewer($request, $rfp, $item);
        $this->assertOwnership($rfp, $item, $document);

        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Registration document is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);

            return redirect(\App\Support\UnifiedShowUrl::forRfp($rfp, user: $request->user()))->with('error', 'This document could not be retrieved. The LTO team should check storage or upload it again.');
        }

        $filename = basename(str_replace('\\', '/', $document->original_name));
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?: 'registration-document';

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Stream an uploaded OR/CR inline so authorized users can preview it inside the review or viewer modal. */
    public function preview(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document)
    {
        $this->authorizeDocumentViewer($request, $rfp, $item);
        $this->assertOwnership($rfp, $item, $document);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Registration document is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);
            abort(404, 'This document could not be retrieved.');
        }

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="registration-document"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function finish(Request $request, PaymentRequest $rfp): Response
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
        $this->ensureScopedRequestVisible($rfp, $request);
        abort_if($rfp->isDestinationReturnedTransferFor($user), 403, 'Returned transfer records are view-only for the destination area.');
        $request->validate(['verified' => 'accepted'], [
            'verified.accepted' => 'Confirm that you have verified all documents are accurate before finishing this request.',
        ]);

        return $this->activityLock->runWithRequestLock($rfp, $user, 'finalizing registration request', function () use ($rfp, $user, $request) {
            return $this->mutate($rfp, function () use ($rfp, $user, $request) {
                $rfpBefore = $rfp->only(['status', 'closed_by', 'closed_at', 'finished_by', 'finished_at']);
                $vehiclesBefore = [];
                foreach ($rfp->items()->with('record')->get() as $it) {
                    if ($it->record) {
                        $vehiclesBefore[$it->record->id] = $it->record->only(['status']);
                    }
                }
                $this->workflow->finish($rfp, $user);
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.finished',
                    description: 'Finalized registration request '.($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $rfp,
                    subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
                    beforeState: ['status' => $rfpBefore['status']],
                    afterState: ['status' => $rfp->fresh()->status],
                    undoHandler: 'undo_rfp_state',
                    undoPayload: ['rfp_id' => $rfp->id, 'before' => $rfpBefore, 'vehicles' => $vehiclesBefore],
                    actor: $user,
                    request: $request,
                );
            },
                'The registration request was finalized and marked REGISTERED.');
        });
    }

    public function verify(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeSupervisor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        abort_if($item->record?->isDestinationReturnedTransferViewer($request->user()) || $rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'verifying registration documents', function () use ($rfp, $item, $request) {
            return $this->mutate($rfp, function () use ($rfp, $item, $request) {
                $itemBefore = $item->only(['registration_verified_by', 'registration_verified_at', 'registration_review_notes']);
                $rfpBefore = $rfp->only(['status']);
                $this->workflow->verify($rfp, $item, $request->user());
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.verified',
                    description: 'Verified OR/CR documents for '.($item->record?->cs_no ?: "item #{$item->id}").' on '.($rfp->request_series_code ?: $rfp->rfp_number).'.',
                    subject: $rfp,
                    subjectLabel: $item->record?->cs_no ?: ($rfp->request_series_code ?: $rfp->rfp_number),
                    beforeState: $itemBefore,
                    afterState: ['verified' => true],
                    undoHandler: 'undo_registration_item_state',
                    undoPayload: ['item_id' => $item->id, 'item_before' => $itemBefore, 'rfp_id' => $rfp->id, 'rfp_before' => $rfpBefore],
                    actor: $request->user(),
                    request: $request,
                );
            },
                'The Official Receipt and Certificate of Registration for this vehicle have been verified.');
        });
    }

    public function close(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeSupervisor($request, $rfp);
        abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer records are view-only for the destination area.');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'closing registration request', function () use ($rfp, $request) {
            return $this->mutate($rfp, function () use ($rfp, $request) {
                $rfpBefore = $rfp->only(['status', 'closed_by', 'closed_at']);
                $vehiclesBefore = [];
                foreach ($rfp->items()->with('record')->get() as $it) {
                    if ($it->record) {
                        $vehiclesBefore[$it->record->id] = $it->record->only(['status']);
                    }
                }
                $this->workflow->close($rfp, $request->user());
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'registration.closed',
                    description: 'Marked registration request '.($rfp->request_series_code ?: $rfp->rfp_number).' as REGISTERED.',
                    subject: $rfp,
                    subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
                    beforeState: ['status' => $rfpBefore['status']],
                    afterState: ['status' => $rfp->fresh()->status],
                    undoHandler: 'undo_rfp_state',
                    undoPayload: ['rfp_id' => $rfp->id, 'before' => $rfpBefore, 'vehicles' => $vehiclesBefore],
                    actor: $request->user(),
                    request: $request,
                );
            },
                'The LTO registration request has been marked REGISTERED.');
        });
    }

    private function authorizeDocumentViewer(Request $request, PaymentRequest $rfp, ?PaymentRequestItem $item = null): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request)
            && ($user->canProcessLTO() || $user->isDealerPortalViewer() || $user->isDealerGM() || $user->isCNC() || $user->isLTOAdmin() || $user->isGM() || (int) $rfp->requested_by === (int) $user->id), 403);
        $this->ensureScopedRequestVisible($rfp, $request, $item);
    }

    /**
     * Activity polling is intentionally broader than document viewing for LTO
     * processors: every active processor in the request's area must be able to
     * see an existing lock held by a colleague, even when the request itself is
     * assigned to somebody else. Mutating endpoints continue to use the
     * narrower processor authorization below.
     */
    private function authorizeActivityViewer(Request $request, PaymentRequest $rfp): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request), 403);

        if ($user && ($user->isLTOStaff() || $user->isLTOSupervisor())) {
            abort_unless($user->canAccessArea((string) $rfp->from_region), 403);

            return;
        }

        $this->authorizeDocumentViewer($request, $rfp);
    }

    private function assertRequestActivityAvailable(PaymentRequest $rfp, Request $request): void
    {
        $conflict = $this->activityLock->checkRequest($rfp, $request->user());
        if ($conflict === null) {
            return;
        }

        $otherUser = $conflict['user_name'] ?? 'Another user';
        $otherAction = $conflict['action'] ?? 'updating';
        throw ValidationException::withMessages([
            'registration' => "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish to prevent conflicts.",
        ]);
    }

    private function authorizeProcessor(Request $request, PaymentRequest $rfp): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOStaff() || $user->isLTOSupervisor()), 403);
        $this->ensureScopedRequestVisible($rfp, $request);
    }

    private function authorizeSupervisor(Request $request, ?PaymentRequest $rfp = null): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
        if ($rfp) {
            $this->ensureScopedRequestVisible($rfp, $request);
        }
    }

    private function ensureScopedRequestVisible(PaymentRequest $rfp, Request $request, ?PaymentRequestItem $item = null): void
    {
        $user = $request->user();
        if ($user && ($user->isCNC() || $user->isDealerPortalViewer() || $user->isBrandScopedViewer() || $user->isDealerGM() || $user->isLTOStaff() || $user->isLTOSupervisor() || ! $user->hasAllAreaAccess())) {
            $workflow = app(LtoRequestWorkflow::class);
            if ($item && $item->lto_record_id && $workflow->visibleRecords($user)->whereKey($item->lto_record_id)->exists()) {
                if ($user->isCNC()) {
                    return;
                }
                if ($item->record && ($workflow->isReturnedTransferRegistrationRequest($rfp, $item->record)
                    || ($user->isDealers() && $workflow->isActiveTransferRegistrationRequest($rfp, $item->record)))) {
                    return;
                }
            }
            abort_unless($workflow->visibleRequests($user)->whereKey($rfp->id)->exists(), 403);
        }
    }

    private function isActive(Request $request): bool
    {
        return $request->user() !== null && strtolower(trim((string) $request->user()->status)) === 'active';
    }

    private function assertOwnership(PaymentRequest $rfp, PaymentRequestItem $item, ?VehicleRegistrationDocument $document = null): void
    {
        abort_unless((int) $item->payment_request_id === (int) $rfp->id, 404);
        abort_if($document && (int) $document->payment_request_item_id !== (int) $item->id, 404);
    }

    private function mutate(PaymentRequest $rfp, Closure $action, string $message, ?Closure $details = null): Response
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            if (request()->expectsJson()) {
                throw $exception;
            }
            throw $exception->redirectTo(\App\Support\UnifiedShowUrl::forRfp($rfp, user: request()->user()));
        }

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                ...($details ? $details() : []),
            ]);
        }

        return redirect(\App\Support\UnifiedShowUrl::forRfp($rfp, user: request()->user()))->with('success', $message);
    }
}
