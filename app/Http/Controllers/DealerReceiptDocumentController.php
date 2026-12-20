<?php

namespace App\Http\Controllers;

use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\EmergencyUploadBackup;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\DealerReceiptWorkflow;
use App\Support\NavigationContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DealerReceiptDocumentController extends Controller
{
    public function store(Request $request, LtoRecord $record): Response
    {
        abort_unless($request->user()?->can('handle-customer-receipts'), 403);
        $this->authorizeRecord($request, $record);
        $stagesService = app(DealerReceivingStage::class);
        $rawSyncStages = $request->input('sync_stages');
        // A saved receiving confirmation is a workflow lock. Check it before
        // validating upload fields so replacement attempts cannot be masked by
        // an unrelated missing/invalid file error.
        if (! is_array($rawSyncStages) || $rawSyncStages === []) {
            $preflightStage = $stagesService->resolve($record, $request->input('transmittal_stage'));
            $stagesService->assertAvailable($record, $preflightStage);
            abort_if($stagesService->saved($record, $preflightStage), 409,
                'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
        }
        $validated = $request->validateWithBag('dealerReceiptDocuments', [
            'document_type' => ['required', Rule::in([DealerReceiptDocument::SIGNED_RECEIPT, DealerReceiptDocument::AUTHORIZATION_LETTER])],
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png',
                'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], ['document' => 'document']);

        $isCombinedAuthUpload = $validated['document_type'] === DealerReceiptDocument::AUTHORIZATION_LETTER
            && is_array($rawSyncStages) && $rawSyncStages !== [];
        if ($isCombinedAuthUpload) {
            $resolvedTargets = array_values(array_unique(array_map(fn ($st) => $stagesService->resolve($record, (string) $st), $rawSyncStages)));
            $targetStages = [];
            foreach ($resolvedTargets as $st) {
                $stagesService->assertAvailable($record, $st);
                if (! $stagesService->saved($record, $st)) {
                    $targetStages[] = $st;
                }
            }
            abort_if($targetStages === [], 409, 'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
            $stage = $targetStages[0];
        } else {
            $stage = $stagesService->resolve($record, $request->input('transmittal_stage'));
            $stagesService->assertAvailable($record, $stage);
            abort_if($stagesService->saved($record, $stage), 409, 'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
            $targetStages = [$stage];
        }
        abort_unless(app(DealerReceiptWorkflow::class)->eligible($record, $request->user()), 404, 'Dealer receiving is not available.');
        $baseDocumentType = $validated['document_type'];
        $validated['document_type'] = $stagesService->documentType($baseDocumentType, $stage);

        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $newFiles = [];
        try {
            app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'uploading dealer receipt document', function () use ($request, $record, $validated, $baseDocumentType, $isCombinedAuthUpload, $rawSyncStages, $disk, &$newFiles) {
                DB::transaction(function () use ($request, $record, $validated, $baseDocumentType, $isCombinedAuthUpload, $rawSyncStages, $disk, &$newFiles) {
                    $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
                    $this->authorizeRecord($request, $current);
                    $stages = app(DealerReceivingStage::class);
                    if ($isCombinedAuthUpload) {
                        $lockedResolved = array_values(array_unique(array_map(fn ($st) => $stages->resolve($current, (string) $st), $rawSyncStages)));
                        $stagesToUpload = [];
                        foreach ($lockedResolved as $lockedStage) {
                            $stages->assertAvailable($current, $lockedStage);
                            if (! $stages->saved($current, $lockedStage)) {
                                $docTypeForStage = $stages->documentType($baseDocumentType, $lockedStage);
                                if (! $current->dealerReceiptDocuments()->where('document_type', $docTypeForStage)->exists()) {
                                    $stagesToUpload[] = $lockedStage;
                                }
                            }
                        }
                        abort_if($stagesToUpload === [], 409, 'Undo the uploaded document before choosing a replacement.');
                    } else {
                        $stage = $stages->resolve($current, $request->input('transmittal_stage'));
                        $stages->assertAvailable($current, $stage);
                        abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
                        abort_if($current->dealerReceiptDocuments()->where('document_type', $validated['document_type'])->exists(),
                            409, 'Undo the uploaded document before choosing a replacement.');
                        $stagesToUpload = [$stage];
                    }
                    abort_unless(app(DealerReceiptWorkflow::class)->eligible($current, $request->user()), 404, 'Dealer receiving is not available.');
                    $file = $request->file('document');
                    $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'document.'.$file->extension();
                    $beforeRecState = [
                        'dealer_received_by' => $current->dealer_received_by,
                        'dealer_receiving_stages' => $current->getRawOriginal('dealer_receiving_stages'),
                    ];
                    $createdDocs = [];
                    foreach ($stagesToUpload as $idx => $uploadStage) {
                        $path = $file->store('dealer-receipts/'.$current->id, $disk);
                        if (! is_string($path) || $path === '') {
                            throw new \RuntimeException('The document could not be saved.');
                        }
                        $newFiles[] = ['disk' => $disk, 'path' => $path];
                        if ($idx === 0) {
                            app(EmergencyUploadBackup::class)->capture($file, 'dealer-receipts', $disk, $path);
                        }
                        $stageDocType = $stages->documentType($baseDocumentType, $uploadStage);
                        $createdDocs[] = $current->dealerReceiptDocuments()->create([
                            'document_type' => $stageDocType,
                            'disk' => $disk, 'path' => $path, 'original_name' => $name,
                            'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id,
                        ]);
                    }

                    if ($request->filled('dealer_received_by') && in_array($request->input('dealer_received_by'), [LtoRecord::RECEIVED_BY_CUSTOMER, LtoRecord::RECEIVED_BY_REPRESENTATIVE], true)) {
                        $states = $current->dealer_receiving_stages ?? [];
                        $recipientStages = $isCombinedAuthUpload
                            ? array_values(array_filter(
                                array_unique(array_map(fn ($st) => $stages->resolve($current, (string) $st), $rawSyncStages)),
                                fn ($st) => ! $stages->saved($current, $st)
                            ))
                            : $stagesToUpload;
                        foreach ($recipientStages as $recStage) {
                            $states[$recStage] = [...$stages->state($current, $recStage), 'dealer_received_by' => $request->input('dealer_received_by')];
                            if ($recStage !== 'plate' || $current->hasDealerPlateOnlyReceipt()) {
                                $current->dealer_received_by = $request->input('dealer_received_by');
                            }
                        }
                        $current->dealer_receiving_stages = $states;
                        $current->save();
                    }

                    $createdDoc = $createdDocs[0];
                    \App\Services\UserActivityLogger::record(
                        module: 'Dealer Receipt',
                        action: 'dealer_receipt.document.uploaded',
                        description: "Uploaded dealer receipt document ({$name}) for vehicle CS #{$current->cs_no}.",
                        subject: $current,
                        subjectLabel: (string) $current->cs_no,
                        beforeState: null,
                        afterState: ['document_id' => $createdDoc->id, 'document_type' => $createdDoc->document_type, 'original_name' => $name],
                        undoHandler: 'undo_dealer_receipt_document_uploaded',
                        undoPayload: ['document_id' => $createdDoc->id, 'record_id' => $current->id, 'record_before' => $beforeRecState],
                        actor: $request->user(),
                        request: $request,
                    );
                });
            });
        } catch (Throwable $exception) {
            app(ImportedRegistrationWorkflow::class)->cleanup($newFiles);
            throw $exception;
        }

        $redirectUrl = route('lto.show', ['record' => $record, 'transmittal_stage' => $request->input('transmittal_stage'), ...$this->returnQueryParams($request)]).'#dealer-receipt-documents';
        $successMessage = (DealerReceiptDocument::TYPES + DealerReceiptDocument::PLATE_TYPES + DealerReceiptDocument::ORIGINAL_CR_TYPES)[$validated['document_type']].' uploaded successfully.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $successMessage,
                'redirect_url' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)
            ->with('success', $successMessage);
    }

    public function undo(Request $request, LtoRecord $record, DealerReceiptDocument $document): Response
    {
        abort_unless($request->user()?->can('handle-customer-receipts'), 403);
        $this->authorizeRecord($request, $record);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);

        DB::transaction(function () use ($request, $record, $document) {
            $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
            $this->authorizeRecord($request, $current);
            $stages = app(DealerReceivingStage::class);
            $rawSyncStages = $request->input('sync_stages');
            $isAuthUndo = in_array($document->document_type, [
                DealerReceiptDocument::AUTHORIZATION_LETTER,
                DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER,
                DealerReceiptDocument::ORIGINAL_CR_AUTHORIZATION_LETTER,
            ], true);

            if ($isAuthUndo && is_array($rawSyncStages) && $rawSyncStages !== []) {
                $lockedResolved = array_values(array_unique(array_map(fn ($st) => $stages->resolve($current, (string) $st), $rawSyncStages)));
                $docsToDelete = collect();
                foreach ($lockedResolved as $lockedStage) {
                    $stages->assertAvailable($current, $lockedStage);
                    if ($stages->saved($current, $lockedStage)) {
                        continue;
                    }
                    $authType = $stages->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $lockedStage);
                    $stageDoc = $current->dealerReceiptDocuments()->where('document_type', $authType)->lockForUpdate()->first();
                    if ($stageDoc) {
                        $docsToDelete->push($stageDoc);
                    }
                }
                abort_if($docsToDelete->isEmpty(), 409, 'Undo the saved receiving confirmation before undoing receipt documents.');
            } else {
                $stage = $stages->resolve($current, $request->input('transmittal_stage'));
                $stages->assertAvailable($current, $stage);
                abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before undoing receipt documents.');
                abort_unless($stages->documents($current, $stage)->contains('id', $document->id), 404);
                $docsToDelete = collect([$current->dealerReceiptDocuments()->whereKey($document->id)->lockForUpdate()->firstOrFail()]);
            }

            abort_unless(app(DealerReceiptWorkflow::class)->eligible($current, $request->user()), 404, 'Dealer receiving is not available.');
            $files = [];
            foreach ($docsToDelete as $currentDocument) {
                $docRow = $currentDocument->getAttributes();
                $archive = \App\Services\UserActivityLogger::archiveFile($currentDocument->disk, $currentDocument->path);
                $files[] = $currentDocument->only(['disk', 'path']);
                $currentDocument->delete();

                \App\Services\UserActivityLogger::record(
                    module: 'Dealer Receipt',
                    action: 'dealer_receipt.document.undone',
                    description: "Removed dealer receipt document ({$docRow['original_name']}) for vehicle CS #{$current->cs_no}.",
                    subject: $current,
                    subjectLabel: (string) $current->cs_no,
                    beforeState: ['document_type' => $docRow['document_type'], 'original_name' => $docRow['original_name']],
                    afterState: null,
                    undoHandler: 'undo_dealer_receipt_document_undone',
                    undoPayload: ['document_row' => $docRow, 'archive' => $archive],
                    actor: $request->user(),
                    request: $request,
                );
            }

            DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup($files));
        });

        return redirect(route('lto.show', ['record' => $record, 'transmittal_stage' => $request->input('transmittal_stage'), ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
            ->with('success', 'The uploaded document was removed. You can now choose a replacement.');
    }

    private function returnQueryParams(Request $request): array
    {
        return [
            ...NavigationContext::queryParams($request, $request->user()),
            ...($request->boolean('modal') ? ['section' => 'vehicle', 'modal' => 1] : []),
        ];
    }

    public function download(Request $request, LtoRecord $record, DealerReceiptDocument $document): Response
    {
        $this->authorizeRecord($request, $record);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);
        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Document is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);
            abort(404, 'This document could not be retrieved.');
        }

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function preview(Request $request, LtoRecord $record, DealerReceiptDocument $document): Response
    {
        abort_unless($request->user()?->isDealerPortalViewer() || $request->user()?->isLTOAdmin(), 403);
        $this->authorizeRecord($request, $record);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Document is unavailable.');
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
            'Content-Disposition' => 'inline; filename="dealer-receipt-document"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function authorizeRecord(Request $request, LtoRecord $record): void
    {
        $user = $request->user();
        abort_unless($user && strtolower(trim((string) $user->status)) === 'active'
            && ($user->isDealers() || $user->isGM() || $user->isCNC() || $user->isDealerGM() || $user->isCentralAdmin() || $user->isLTOAdmin()), 403);
        $workflow = app(LtoRequestWorkflow::class);
        abort_unless($workflow->visibleRecords($user)->whereKey($record->id)->exists(), 404);
        abort_if($workflow->hasInaccessiblePaymentRequests($record, $user), 404);
    }
}
