<?php

namespace App\Services;

use App\Exceptions\RegistrationOverrideRequired;
use App\Exceptions\RegistrationValidationFailed;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class VehicleRegistrationWorkflow
{
    public function __construct(private readonly RegistrationDocumentVerification $verification) {}

    /** Check selected documents without saving files or changing vehicle/request details. */
    public function checkDocuments(PaymentRequest $rfp, PaymentRequestItem $item, array $files, User $user, bool $mismatchAcknowledged = false): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);

        // Read-only precheck: avoid holding exclusive row locks on payment_requests
        // while PDF parsing / OCR runs, so multiple vehicles can be checked concurrently.
        $freshRequest = PaymentRequest::query()->findOrFail($rfp->id);
        $this->authorizeScopedRequest($freshRequest, $user);
        $freshItem = $freshRequest->items()->with('registrationDocuments', 'record')->findOrFail($item->id);
        $this->validateUpload(
            $freshRequest,
            $freshItem,
            array_intersect_key($files, VehicleRegistrationDocument::TYPES),
            $mismatchAcknowledged,
            requireDocumentPair: false,
        );
    }

    /** @param array<string, UploadedFile> $files */
    public function store(PaymentRequest $rfp, PaymentRequestItem $item, array $files, User $user, ?bool $hasPhysicalPlate = null, bool $mismatchAcknowledged = false, bool $physicalPlateConfirmed = false): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);
        $files = array_intersect_key($files, VehicleRegistrationDocument::TYPES);
        if ($files === []) {
            throw ValidationException::withMessages(['official_receipt' => 'Choose an Official Receipt or Certificate of Registration to upload.']);
        }
        $newFiles = [];

        try {
            // Phase 1 (outside DB lock): run CPU-heavy PDF/OCR verification, attribute extraction,
            // and UUID-named file storage in parallel across concurrent vehicle uploads.
            $snapshotRequest = PaymentRequest::query()->findOrFail($rfp->id);
            $this->authorizeScopedRequest($snapshotRequest, $user);
            $snapshotItem = $snapshotRequest->items()->with('registrationDocuments', 'record')->findOrFail($item->id);
            $snapshotDocIds = $snapshotItem->registrationDocuments->pluck('id')->sort()->values()->all();

            $this->validateUpload($snapshotRequest, $snapshotItem, $files, $mismatchAcknowledged);
            if ($hasPhysicalPlate === true && ! $physicalPlateConfirmed) {
                throw ValidationException::withMessages([
                    'physical_plate_confirmed' => 'Confirm that the physical plate is available before recording its availability.',
                ]);
            }

            $snapshotVehicle = $this->verification->vehicleForItem($snapshotItem);
            $mismatches = $mismatchAcknowledged
                ? $this->verification->mismatchesForFiles($files, $snapshotVehicle, storedDocuments: $snapshotItem->registrationDocuments->all()) : [];
            $extracted = $this->verification->extractedVehicleAttributes(
                $files,
                $snapshotItem->registrationDocuments->all(),
                $snapshotVehicle
            );

            $disk = (string) config('registration-documents.disk', 'registration_documents');
            $stagedUploads = [];
            foreach ($files as $type => $file) {
                $directory = "requests/{$snapshotRequest->id}/vehicles/{$snapshotItem->id}";
                $filename = Str::uuid().'.'.$file->extension();
                $path = $directory.'/'.$filename;
                // Track the intended path before writing, so a partial write can be cleaned too.
                $newFiles[] = ['disk' => $disk, 'path' => $path];
                $storedPath = $file->storeAs($directory, $filename, $disk);
                if (! is_string($storedPath) || $storedPath !== $path) {
                    throw new \RuntimeException('Registration document storage did not return a path.');
                }
                app(EmergencyUploadBackup::class)->capture($file, 'vehicle-registrations', $disk, $path);
                $stagedUploads[$type] = [
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $this->safeFilename($file->getClientOriginalName()),
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ];
            }

            // Phase 2 (short DB transaction): acquire locks only for fast state checks and SQL commits.
            // Use one attempt: retrying a database transaction would also repeat side effects.
            DB::transaction(function () use ($rfp, $item, $files, $user, $hasPhysicalPlate, $mismatchAcknowledged, $physicalPlateConfirmed, $snapshotDocIds, $mismatches, $extracted, $stagedUploads) {
                [$lockedRequest, $lockedItem] = $this->lockRequest($rfp, $user, $item);
                $this->assertUploadState($lockedRequest, $lockedItem, $files, requireDocumentPair: true);
                if ($hasPhysicalPlate === true && ! $physicalPlateConfirmed) {
                    throw ValidationException::withMessages([
                        'physical_plate_confirmed' => 'Confirm that the physical plate is available before recording its availability.',
                    ]);
                }

                $lockedDocIds = $lockedItem->registrationDocuments->pluck('id')->sort()->values()->all();
                $vehicle = $this->verification->vehicleForItem($lockedItem);
                if ($lockedDocIds !== $snapshotDocIds) {
                    $this->verification->validateFiles($files, $vehicle,
                        mismatchAcknowledged: $mismatchAcknowledged, storedDocuments: $lockedItem->registrationDocuments->all());
                    $mismatches = $mismatchAcknowledged
                        ? $this->verification->mismatchesForFiles($files, $vehicle, storedDocuments: $lockedItem->registrationDocuments->all()) : [];
                    $extracted = $this->verification->extractedVehicleAttributes(
                        $files,
                        $lockedItem->registrationDocuments->all(),
                        $vehicle
                    );
                }

                $acceptance = app(RegistrationDocumentAcceptance::class);
                if ($extracted !== []) {
                    if (is_array($lockedItem->unit_snapshot) || $lockedItem->lto_record_id === null) {
                        $lockedItem->update([
                            'unit_snapshot' => array_replace($lockedItem->unit_snapshot ?? [], $extracted),
                        ]);
                    }
                    if ($lockedItem->lto_record_id !== null) {
                        foreach ($lockedRequest->items as $sibling) {
                            if ($sibling->id !== $lockedItem->id
                                && (int) $sibling->lto_record_id === (int) $lockedItem->lto_record_id
                                && is_array($sibling->unit_snapshot)) {
                                $sibling->update([
                                    'unit_snapshot' => array_replace($sibling->unit_snapshot, $extracted),
                                ]);
                            }
                        }
                        $this->lockItemRecord($lockedItem)?->update([
                            ...$extracted,
                            'updated_by' => $user->id,
                        ]);
                    }
                    $lockedItem->unsetRelation('record');
                    $vehicle = $this->verification->vehicleForItem($lockedItem);
                }

                foreach ($files as $type => $file) {
                    $stored = $stagedUploads[$type];
                    $lockedItem->registrationDocuments()->updateOrCreate(['document_type' => $type], [
                        'disk' => $stored['disk'],
                        'path' => $stored['path'],
                        'original_name' => $stored['original_name'],
                        'mime_type' => $stored['mime_type'],
                        'size' => $stored['size'],
                        'uploaded_by' => $user->id,
                        'mismatch_accepted_signature' => $mismatchAcknowledged ? $acceptance->forUpload($file, $vehicle) : null,
                        'accepted_mismatches' => $acceptance->forDocument($mismatches, $type),
                    ]);
                }

                if ($mismatchAcknowledged) {
                    foreach ($lockedItem->registrationDocuments as $document) {
                        if (! isset($files[$document->document_type])) {
                            $document->update([
                                'mismatch_accepted_signature' => $acceptance->forStored($document, $vehicle),
                                'accepted_mismatches' => $acceptance->forDocument($mismatches, $document->document_type),
                            ]);
                        }
                    }
                } elseif ($extracted !== []) {
                    foreach ($lockedItem->registrationDocuments as $document) {
                        if (! isset($files[$document->document_type]) && is_string($document->mismatch_accepted_signature) && $document->mismatch_accepted_signature !== '') {
                            $document->update([
                                'mismatch_accepted_signature' => $acceptance->forStored($document, $vehicle),
                            ]);
                        }
                    }
                }

                // Save a supplied plate answer with CR; otherwise retain the current value.
                $physicalPlateAnswer = isset($files['certificate_of_registration'])
                    ? ($hasPhysicalPlate ?? $lockedItem->hasPhysicalPlateAvailable())
                    : $lockedItem->hasPhysicalPlateAvailable();
                $lockedItem->update([
                    'registration_correction_requested_at' => null,
                    ...(isset($files['certificate_of_registration']) ? ['has_physical_plate' => $physicalPlateAnswer] : []),
                ]);
                if (isset($files['certificate_of_registration']) && $lockedItem->lto_record_id !== null) {
                    $this->lockItemRecord($lockedItem)?->update([
                        'has_physical_plate' => $physicalPlateAnswer,
                        'updated_by' => $user->id,
                    ]);
                }
                $lockedItem->load('registrationDocuments');
                $lockedRequest->load('items.record', 'items.registrationDocuments');

                if ($lockedItem->registrationRequirementsComplete()) {
                    $lockedItem->update([
                        'registration_verified_by' => $user->id,
                        'registration_verified_at' => now(),
                    ]);
                } else {
                    $lockedItem->update([
                        'registration_verified_by' => null,
                        'registration_verified_at' => null,
                    ]);
                }

                if ($lockedRequest->registrationRequirementsComplete()) {
                    // Another vehicle's entered information may have changed since its upload.
                    $this->assertDocumentsAvailable($lockedRequest);
                    $lockedRequest->update([
                        'status' => 'Registered',
                        'closed_by' => $user->id,
                        'closed_at' => now(),
                    ]);
                } else {
                    $lockedRequest->update([
                        'status' => 'Processing',
                        'closed_by' => null,
                        'closed_at' => null,
                    ]);
                    if ($lockedItem->registrationDocumentsComplete()) {
                        app(ProcessingNotifications::class)->registrationDocumentsReady($lockedRequest, $user);
                    }
                }

            });
        } catch (Throwable $exception) {
            $this->deleteFiles($newFiles);
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);

            throw ValidationException::withMessages(['registration' => 'The documents could not be saved. Please try again; existing documents have been kept.']);
        }
    }

    public function updatePhysicalPlate(PaymentRequest $rfp, PaymentRequestItem $item, User $user, bool $hasPhysicalPlate): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);

        DB::transaction(function () use ($rfp, $item, $user, $hasPhysicalPlate) {
            [$lockedRequest, $lockedItem] = $this->lockRequest($rfp, $user, $item);
            $record = $this->lockItemRecord($lockedItem);
            if ($lockedRequest->request_type !== LtoRequestWorkflow::REGISTRATION
                || in_array($lockedRequest->status, ['Cancelled', 'Rejected'], true)
                || $lockedRequest->isAwaitingTransfer()
                || ($record?->isAwaitingTransfer() ?? false)) {
                throw ValidationException::withMessages(['registration' => 'Physical plate availability cannot be updated for this registration request.']);
            }

            if (! $hasPhysicalPlate && $record && ($record->physical_plate_transmittal_id !== null || $record->dealer_received_plate_at !== null
                || ($record->usesDocumentScopedTransmittal() && $record->step1TransmittalIncludedPlate())
                || $record->activeTransferReturnForms()->contains(fn ($form) => $form->isTransmitted() && $form->coversTransferredDocument('physical_plate', $record)))) {
                throw ValidationException::withMessages(['registration' => '']);
            }

            $lockedItem->update(['has_physical_plate' => $hasPhysicalPlate]);
            $record?->update([
                'has_physical_plate' => $hasPhysicalPlate,
                'updated_by' => $user->id,
            ]);
            if ($record) {
                $this->syncRegistrationCompletion($record, $user);
            }

            $lockedRequest->load('items.record', 'items.registrationDocuments');
            $requirementsComplete = $lockedRequest->registrationRequirementsComplete();
            if ($requirementsComplete) {
                $this->assertDocumentsAvailable($lockedRequest);
                $lockedRequest->update([
                    'status' => 'Registered',
                    'closed_by' => $user->id,
                    'closed_at' => now(),
                ]);
            } else {
                $lockedRequest->update([
                    'status' => 'Processing',
                    'closed_by' => null,
                    'closed_at' => null,
                    'finished_by' => null,
                    'finished_at' => null,
                ]);
            }
        });
    }

    public function updateOriginalCr(PaymentRequest $rfp, PaymentRequestItem $item, User $user, bool $hasOriginalCr): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);

        DB::transaction(function () use ($rfp, $item, $user, $hasOriginalCr) {
            [$lockedRequest, $lockedItem] = $this->lockRequest($rfp, $user, $item);
            $record = $lockedItem->lto_record_id === null ? null : $this->lockVisibleRecord($user, (int) $lockedItem->lto_record_id);

            if ($lockedRequest->request_type !== LtoRequestWorkflow::REGISTRATION
                || in_array($lockedRequest->status, ['Cancelled', 'Rejected'], true)
                || $lockedRequest->isAwaitingTransfer()
                || $record?->isAwaitingTransfer()) {
                throw ValidationException::withMessages(['has_original_cr' => 'Original CR copy confirmation cannot be updated for this registration request.']);
            }

            if ($record) {
                $this->setOriginalCrAvailability($record, $user, $hasOriginalCr);
            } else {
                $lockedItem->update(['has_original_cr' => $hasOriginalCr]);
            }
        }, 3);
    }

    /** Update the vehicle and its request items within the caller's locked transaction. */
    public function setOriginalCrAvailability(LtoRecord $record, User $user, bool $hasOriginalCr): void
    {
        if (! $hasOriginalCr && (
            ($record->usesDocumentScopedTransmittal()
                && ($record->original_cr_transmittal_id !== null || ($record->customerTransmittal?->includesDocumentFor('original_cr', $record) ?? false)
                    || ($record->physicalPlateTransmittal?->includesDocumentFor('original_cr', $record) ?? false)))
            || $record->activeTransferReturnForms()->contains(fn ($form) => $form->isTransmitted() && $form->coversTransferredDocument('original_cr', $record))
        )) {
            throw ValidationException::withMessages([
                'has_original_cr' => 'Undo the transmittal that includes Original CR before undoing its availability.',
            ]);
        }
        if (! $hasOriginalCr && $record->hasBankTransmittalCompleted()) {
            throw ValidationException::withMessages([
                'has_original_cr' => 'Undo the Bank/Company Transmittal completion before undoing Original CR copy confirmation.',
            ]);
        }

        $record->update([
            'has_original_cr' => $hasOriginalCr,
            'original_cr_confirmed_at' => $hasOriginalCr ? now() : null,
            'original_cr_confirmed_by' => $hasOriginalCr ? $user->id : null,
            'updated_by' => $user->id,
        ]);
        $record->paymentRequestItems()->update(['has_original_cr' => $hasOriginalCr]);
        $this->syncRegistrationCompletion($record, $user);
    }

    public function setRequestReopened(PaymentRequest $rfp, PaymentRequestItem $item, User $user, bool $reopen): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);
        DB::transaction(function () use ($rfp, $item, $user, $reopen) {
            [$request, $vehicle] = $this->lockRequest($rfp, $user, $item);
            if ($request->request_type !== LtoRequestWorkflow::REGISTRATION
                || ! in_array($request->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered'], true)
                || $request->isAwaitingTransfer() || $vehicle->record?->isAwaitingTransfer()) {
                throw ValidationException::withMessages(['registration' => 'This request cannot be reopened or saved in its current state.']);
            }
            if ($reopen && $vehicle->record?->customer_transmittal_id) {
                throw ValidationException::withMessages(['registration' => 'Undo the vehicle transmittal before reopening its registration request.']);
            }
            $types = $vehicle->registrationDocuments->pluck('document_type');
            if (! collect(array_keys(VehicleRegistrationDocument::TYPES))->every(fn ($type) => $types->contains($type))) {
                throw ValidationException::withMessages(['registration' => 'Both OR and CR must be uploaded before saving or reopening this request.']);
            }
            $vehicle->update([
                'registration_correction_requested_at' => $reopen ? now() : null,
                'registration_verified_by' => null, 'registration_verified_at' => null,
            ]);
            $complete = $request->registrationRequirementsComplete();
            if (! $reopen && $complete) $this->assertDocumentsAvailable($request);
            $request->update([
                'status' => $complete ? 'Registered' : 'Processing',
                'closed_by' => $complete ? $user->id : null,
                'closed_at' => $complete ? now() : null,
                'finished_by' => null, 'finished_at' => null,
            ]);
        });
    }

    public function undo(PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document, User $user): void
    {
        $this->authorize($user);
        $this->authorizeScopedRequest($rfp, $user);

        DB::transaction(function () use ($rfp, $item, $document, $user) {
            [$lockedRequest, $lockedItem] = $this->lockRequest($rfp, $user, $item);
            if ($lockedRequest->request_type !== 'LTO Registration Fees'
                || $lockedRequest->isAwaitingTransfer()
                || ($lockedItem->record?->isAwaitingTransfer() ?? false)
                || ! in_array($lockedRequest->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered'], true)) {
                throw ValidationException::withMessages(['registration' => 'Documents can only be undone while the registration request is in progress.']);
            }

            $lockedDocument = $lockedItem->registrationDocuments->firstWhere('id', $document->id);
            abort_unless($lockedDocument, 404);
            $disk = $lockedDocument->disk;
            $path = $lockedDocument->path;
            $lockedDocument->delete();

            $lockedItem->update([
                'registration_verified_by' => null,
                'registration_verified_at' => null,
            ]);
            $lockedRequest->update([
                'status' => 'Processing',
                'closed_by' => null,
                'closed_at' => null,
            ]);

            DB::afterCommit(fn () => $this->deleteFiles([['disk' => $disk, 'path' => $path]]));
        });
    }

    public function verify(PaymentRequest $rfp, PaymentRequestItem $item, User $user): void
    {
        $this->authorize($user, supervisor: true);
        $this->authorizeScopedRequest($rfp, $user);
        DB::transaction(function () use ($rfp, $item, $user) {
            [$lockedRequest, $lockedItem] = $this->lockRequest($rfp, $user, $item);
            $this->assertAwaitingVerification($lockedRequest);
            $this->assertDocumentsAvailable($lockedRequest);

            $lockedItem->update([
                'registration_verified_by' => $user->id,
                'registration_verified_at' => now(),
                'registration_correction_requested_at' => null,
            ]);
        });
    }

    public function close(PaymentRequest $rfp, User $user): void
    {
        $this->authorize($user, supervisor: true);
        $this->authorizeScopedRequest($rfp, $user);
        DB::transaction(function () use ($rfp, $user) {
            [$lockedRequest] = $this->lockRequest($rfp, $user);
            $this->assertAwaitingVerification($lockedRequest);
            if (! $lockedRequest->registrationDocumentsVerified()) {
                throw ValidationException::withMessages(['registration' => 'Verify the Official Receipt and Certificate of Registration for every vehicle before closing this request.']);
            }
            $this->assertDocumentsAvailable($lockedRequest);
            $lockedRequest->update(['status' => 'Registered', 'closed_by' => $user->id, 'closed_at' => now()]);
        });
    }

    /** Final sign-off: stores a documented registration request as Finished (displayed as REGISTERED). */
    public function finish(PaymentRequest $rfp, User $user): void
    {
        abort_unless(strtolower(trim((string) $user->status)) === 'active'
            && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
        $this->authorizeScopedRequest($rfp, $user);
        DB::transaction(function () use ($rfp, $user) {
            [$lockedRequest] = $this->lockRequest($rfp, $user);
            if ($lockedRequest->request_type !== 'LTO Registration Fees'
                || ! in_array($lockedRequest->status, ['To be verified', 'Closed', 'Completed', 'Registered', 'Processing'], true)) {
                throw ValidationException::withMessages(['registration' => 'Only a registration request that is To be verified, Processing or Registered can be finished.']);
            }
            $this->assertDocumentsAvailable($lockedRequest);
            $lockedRequest->update(['status' => 'Finished', 'finished_by' => $user->id, 'finished_at' => now()]);
            foreach ($lockedRequest->items as $item) {
                if (! $item->registration_verified_at) {
                    $item->update([
                        'registration_verified_by' => $user->id,
                        'registration_verified_at' => now(),
                        'registration_correction_requested_at' => null,
                    ]);
                }
            }
        });
    }

    public function syncRegistrationCompletion(LtoRecord $record, User $user): void
    {
        $requests = $record->paymentRequests()->where('request_type', LtoRequestWorkflow::REGISTRATION)
            ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->orderBy('payment_requests.id')->lockForUpdate()->get();

        foreach ($requests as $request) {
            $complete = $request->registrationRequirementsComplete();
            if ($complete && ! in_array($request->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $request->update(['status' => 'Registered', 'closed_by' => $user->id, 'closed_at' => now()]);
            } elseif (! $complete && in_array($request->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $request->update(['status' => 'Processing', 'closed_by' => null, 'closed_at' => null,
                    'finished_by' => null, 'finished_at' => null]);
            }
        }
    }

    private function assertUploadState(PaymentRequest $rfp, PaymentRequestItem $item, array $files, bool $requireDocumentPair = true): void
    {
        if (! $rfp->canUploadRegistrationDocuments() || ($item->record?->isAwaitingTransfer() ?? false)) {
            throw ValidationException::withMessages(['registration' => 'Registration documents can only be uploaded for an active registration request.']);
        }
        if ($files === []) {
            throw ValidationException::withMessages(['official_receipt' => 'Choose an Official Receipt or Certificate of Registration to upload.']);
        }
        foreach (array_keys($files) as $type) {
            if ($item->registrationDocuments->contains('document_type', $type)) {
                $label = VehicleRegistrationDocument::TYPES[$type];
                throw ValidationException::withMessages([$type => "The {$label} is already uploaded. Undo it before uploading a replacement."]);
            }
        }

        if ($requireDocumentPair) {
            $includedTypes = array_unique([
                ...$item->registrationDocuments->pluck('document_type')->all(),
                ...array_keys($files),
            ]);
            if (array_diff(array_keys(VehicleRegistrationDocument::TYPES), $includedTypes) !== []) {
                throw ValidationException::withMessages([
                    'registration' => 'Save Request requires both the Official Receipt (OR) and Certificate of Registration (CR). A physical plate cannot be saved with only one document.',
                ]);
            }
        }
    }

    /** @return array<string, string> */
    private function validateUpload(PaymentRequest $rfp, PaymentRequestItem $item, array $files, bool $mismatchAcknowledged, bool $requireDocumentPair = true): array
    {
        $this->assertUploadState($rfp, $item, $files, $requireDocumentPair);

        return $this->verification->validateFiles($files, $this->verification->vehicleForItem($item),
            mismatchAcknowledged: $mismatchAcknowledged, storedDocuments: $item->registrationDocuments->all());
    }

    /** @return array{PaymentRequest, ?PaymentRequestItem} */
    private function lockRequest(PaymentRequest $rfp, User $user, ?PaymentRequestItem $item = null): array
    {
        $lockedRequest = PaymentRequest::query()->lockForUpdate()->findOrFail($rfp->id);
        $this->authorizeScopedRequest($lockedRequest, $user);
        // Every writer acquires the same locks in the same order, including closure.
        $items = $lockedRequest->items()->orderBy('id')->lockForUpdate()->get();
        $items->load('registrationDocuments');
        $lockedRequest->setRelation('items', $items);
        $lockedItem = $item ? $items->firstWhere('id', $item->id) : null;
        abort_if($item && ! $lockedItem, 404);

        return [$lockedRequest, $lockedItem];
    }

    private function assertAwaitingVerification(PaymentRequest $rfp): void
    {
        if ($rfp->request_type !== 'LTO Registration Fees' || ! in_array($rfp->status, ['To be verified', 'Closed', 'Completed', 'Registered', 'Processing'], true)) {
            throw ValidationException::withMessages(['registration' => 'This registration request must be in progress before verification or closure.']);
        }
    }

    private function authorize(User $user, bool $supervisor = false): void
    {
        abort_unless(strtolower(trim((string) $user->status)) === 'active'
            && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
    }

    private function authorizeScopedRequest(PaymentRequest $rfp, User $user): void
    {
        if ($user->isDealers() || $user->isLTOStaff() || $user->isLTOSupervisor()) {
            abort_unless(app(LtoRequestWorkflow::class)->visibleRequests($user)->whereKey($rfp->id)->exists(), 403);
        }
    }

    private function assertDocumentsAvailable(PaymentRequest $rfp): void
    {
        if (! $rfp->registrationRequirementsComplete()) {
            throw ValidationException::withMessages(['registration' => 'Every vehicle must have the Official Receipt (OR), Certificate of Registration (CR), confirmed Original CR Copy, and confirmed Physical Plate before this request can be completed.']);
        }

        try {
            foreach ($rfp->items as $item) {
                $vehicle = $this->verification->vehicleForItem($item);
                foreach ($item->registrationDocuments as $document) {
                    if (! Storage::disk($document->disk)->exists($document->path)) {
                        throw ValidationException::withMessages(['registration' => 'A registration document is missing from storage. Upload the missing document again before verification or closure.']);
                    }
                }
                try {
                    $documents = $item->registrationDocuments->all();
                    $this->verification->validatePair($documents, $vehicle, mismatchAcknowledged: app(RegistrationDocumentAcceptance::class)->storedPairAcknowledged($documents, $vehicle));
                } catch (RegistrationOverrideRequired $exception) {
                    // New differences require a fresh upload confirmation before sign-off.
                    throw new RegistrationValidationFailed($exception->errors(), $exception->mismatches);
                }
            }
        } catch (Throwable $exception) {
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);

            throw ValidationException::withMessages(['registration' => 'Document storage could not be checked. Try again when storage is available.']);
        }
    }

    /** @param array<int, array{disk: string, path: string}> $files */
    private function deleteFiles(array $files): void
    {
        foreach ($files as $file) {
            try {
                $disk = $file['disk'];
                if (! Storage::disk($disk)->delete($file['path'])) {
                    report(new \RuntimeException('A superseded or uncommitted registration document could not be removed.'));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function lockItemRecord(PaymentRequestItem $item): ?LtoRecord
    {
        /** @var ?LtoRecord $record */
        $record = $item->record()->lockForUpdate()->first();

        return $record;
    }

    private function lockVisibleRecord(User $user, int $recordId): LtoRecord
    {
        /** @var LtoRecord $record */
        $record = app(LtoRequestWorkflow::class)->visibleRecords($user)
            ->whereKey($recordId)->lockForUpdate()->firstOrFail();

        return $record;
    }

    private function safeFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? '';

        return mb_substr($filename ?: 'registration-document', 0, 255);
    }
}
