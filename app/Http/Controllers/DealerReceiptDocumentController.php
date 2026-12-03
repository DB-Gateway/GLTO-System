<?php

namespace App\Http\Controllers;

use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\VehicleReceipt;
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
        abort_unless($request->user()?->isDealers(), 403);
        $this->authorizeRecord($request, $record);
        $stage = app(DealerReceivingStage::class)->resolve($record, $request->input('transmittal_stage'));
        app(DealerReceivingStage::class)->assertAvailable($record, $stage);
        abort_if(app(DealerReceivingStage::class)->saved($record, $stage), 409, 'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
        abort_unless(app(VehicleReceipt::class)->eligible($record), 404, 'Vehicle receipt is not available.');

        $validated = $request->validateWithBag('dealerReceiptDocuments', [
            'document_type' => ['required', Rule::in([DealerReceiptDocument::SIGNED_RECEIPT, DealerReceiptDocument::AUTHORIZATION_LETTER])],
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png',
                'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], ['document' => 'document']);
        $validated['document_type'] = app(DealerReceivingStage::class)->documentType($validated['document_type'], $stage);

        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $newFiles = [];
        try {
            app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'uploading dealer receipt document', function () use ($request, $record, $validated, $disk, &$newFiles) {
                DB::transaction(function () use ($request, $record, $validated, $disk, &$newFiles) {
                    $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
                    $this->authorizeRecord($request, $current);
                    $stages = app(DealerReceivingStage::class);
                    $stage = $stages->resolve($current, $request->input('transmittal_stage'));
                    $stages->assertAvailable($current, $stage);
                    abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before uploading or replacing receipt documents.');
                    abort_unless(app(VehicleReceipt::class)->eligible($current), 404, 'Vehicle receipt is not available.');
                    abort_if($current->dealerReceiptDocuments()->where('document_type', $validated['document_type'])->exists(),
                        409, 'Undo the uploaded document before choosing a replacement.');
                    $file = $request->file('document');
                    $path = $file->store('dealer-receipts/'.$current->id, $disk);
                    if (! is_string($path) || $path === '') {
                        throw new \RuntimeException('The document could not be saved.');
                    }
                    $newFiles[] = ['disk' => $disk, 'path' => $path];
                    $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'document.'.$file->extension();
                    $current->dealerReceiptDocuments()->create([
                        'document_type' => $validated['document_type'],
                        'disk' => $disk, 'path' => $path, 'original_name' => $name,
                        'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id,
                    ]);

                    if ($request->filled('dealer_received_by') && in_array($request->input('dealer_received_by'), [LtoRecord::RECEIVED_BY_CUSTOMER, LtoRecord::RECEIVED_BY_REPRESENTATIVE], true)) {
                        $states = $current->dealer_receiving_stages ?? [];
                        $states[$stage] = [...$stages->state($current, $stage), 'dealer_received_by' => $request->input('dealer_received_by')];
                        $current->dealer_receiving_stages = $states;
                        if ($stage !== 'plate' || $current->hasDealerPlateOnlyReceipt()) {
                            $current->dealer_received_by = $request->input('dealer_received_by');
                        }
                        $current->save();
                    }
                });
            });
        } catch (Throwable $exception) {
            app(ImportedRegistrationWorkflow::class)->cleanup($newFiles);
            throw $exception;
        }

        return redirect(route('lto.show', ['record' => $record, 'transmittal_stage' => $request->input('transmittal_stage'), ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
            ->with('success', (DealerReceiptDocument::TYPES + DealerReceiptDocument::PLATE_TYPES + DealerReceiptDocument::ORIGINAL_CR_TYPES)[$validated['document_type']].' uploaded successfully.');
    }

    public function undo(Request $request, LtoRecord $record, DealerReceiptDocument $document): Response
    {
        abort_unless($request->user()?->isDealers(), 403);
        $this->authorizeRecord($request, $record);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);

        DB::transaction(function () use ($request, $record, $document) {
            $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
            $this->authorizeRecord($request, $current);
            $stages = app(DealerReceivingStage::class);
            $stage = $stages->resolve($current, $request->input('transmittal_stage'));
            $stages->assertAvailable($current, $stage);
            abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before undoing receipt documents.');
            abort_unless($stages->documents($current, $stage)->contains('id', $document->id), 404);
            abort_unless(app(VehicleReceipt::class)->eligible($current), 404, 'Vehicle receipt is not available.');
            $currentDocument = $current->dealerReceiptDocuments()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $file = $currentDocument->only(['disk', 'path']);
            $currentDocument->delete();

            DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup([$file]));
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
        abort_unless($request->user()?->isDealerPortalViewer(), 403);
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
        abort_if($record->paymentRequests()->whereNotIn('payment_requests.id',
            $workflow->visibleRequests($user)->select('payment_requests.id'))->exists(), 404);
    }
}
