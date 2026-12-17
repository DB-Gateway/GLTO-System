<?php

namespace App\Http\Controllers;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ImportedRegistrationController extends Controller
{
    public function __construct(private readonly ImportedRegistrationWorkflow $workflow) {}

    public function store(Request $request, LtoRecord $record): Response
    {
        abort_unless($this->isActive($request) && ($request->user()->isLTOStaff() || $request->user()->isLTOSupervisor()), 403);
        $this->authorizeRecordViewer($request, $record);
        $returnRoute = $request->boolean('return_to_edit')
            ? route('lto.edit', $record)
            : route('lto.show', $record);

        try {
            $request->validate([
                'official_receipt' => ['nullable', 'required_without:certificate_of_registration', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                'certificate_of_registration' => ['nullable', 'required_without:official_receipt', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                'validation_only' => ['sometimes', 'boolean'],
                'mismatch_acknowledged' => ['sometimes', 'boolean'],
            ]);
            $files = array_intersect_key($request->allFiles(), ImportedRegistrationDocument::TYPES);
            app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'uploading registration documents', function () use ($record, $files, $request) {
                if ($request->boolean('validation_only')) {
                    \App\Services\UserActivityLogger::skipRequest($request);
                    $this->workflow->checkDocuments($record, $files, $request->user(), $request->boolean('mismatch_acknowledged'));

                    return;
                }
                $uploadedTypes = array_keys($files);
                $previousDocs = [];
                foreach ($record->importedRegistrationDocuments()->whereIn('document_type', $uploadedTypes)->get() as $existingDoc) {
                    $previousDocs[] = [
                        'row' => $existingDoc->getAttributes(),
                        'archive' => \App\Services\UserActivityLogger::archiveFile($existingDoc->disk, $existingDoc->path),
                    ];
                }
                $recordBefore = $record->only(['status', 'has_physical_plate', 'model', 'color', 'address', 'mv_file_no', 'plate_assignment', 'updated_by']);
                $this->workflow->replace($record, $files, $request->user(), $request->boolean('mismatch_acknowledged'));

                $savedDocs = $record->importedRegistrationDocuments()->whereIn('document_type', $uploadedTypes)->get();
                $docNames = $savedDocs->map(fn ($d) => (ImportedRegistrationDocument::TYPES[$d->document_type] ?? $d->document_type)." ({$d->original_name})")->implode(' & ');
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'imported_registration.uploaded',
                    description: "Uploaded imported registration document(s) {$docNames} for vehicle CS #{$record->cs_no}.",
                    subject: $record,
                    subjectLabel: (string) $record->cs_no,
                    beforeState: $previousDocs !== [] ? ['replaced' => count($previousDocs)] : null,
                    afterState: ['documents' => $savedDocs->pluck('original_name', 'document_type')->all()],
                    undoHandler: 'undo_imported_document_uploaded',
                    undoPayload: [
                        'document_ids' => $savedDocs->pluck('id')->all(),
                        'previous_documents' => $previousDocs,
                        'record_id' => $record->id,
                        'record_before' => $recordBefore,
                    ],
                    actor: $request->user(),
                    request: $request,
                );
            });
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            throw $exception->redirectTo($returnRoute);
        }

        if ($request->boolean('validation_only')) {
            return response()->json([
                'success' => true,
                'validated' => true,
                'message' => 'The documents passed validation and are ready to upload.',
            ]);
        }

        $message = 'OR/CR documents saved for this vehicle imported as registered. No RFP or supervisor approval is required.';
        if ($request->expectsJson()) {
            $documents = $record->importedRegistrationDocuments()->get()->mapWithKeys(fn (ImportedRegistrationDocument $document) => [
                $document->document_type => [
                    'original_name' => $document->original_name,
                    'undo_url' => route('lto.imported-registration.undo', [$record, $document]),
                ],
            ])->all();

            return response()->json(['success' => true, 'message' => $message, 'documents' => $documents,
                'values' => $record->fresh()->only(['model', 'color', 'address', 'mv_file_no', 'plate_assignment'])]);
        }

        return redirect($returnRoute)->with('success', $message);
    }

    public function undo(Request $request, LtoRecord $record, ImportedRegistrationDocument $document): Response
    {
        abort_unless($this->isActive($request) && ($request->user()->isLTOStaff() || $request->user()->isLTOSupervisor()), 403);
        $this->authorizeDocumentViewer($request, $record, $document);
        $returnRoute = $request->boolean('return_to_edit')
            ? route('lto.edit', $record)
            : route('lto.show', $record);

        try {
            app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'removing registration document', function () use ($record, $document, $request) {
                $docRow = $document->getAttributes();
                $archive = \App\Services\UserActivityLogger::archiveFile($document->disk, $document->path);
                $recordBefore = $record->only(['status', 'has_physical_plate']);
                $this->workflow->undo($record, $document, $request->user());
                \App\Services\UserActivityLogger::record(
                    module: 'Registration',
                    action: 'imported_registration.undone',
                    description: "Removed imported registration document ({$docRow['original_name']}) for vehicle CS #{$record->cs_no}.",
                    subject: $record,
                    subjectLabel: (string) $record->cs_no,
                    beforeState: ['document_type' => $docRow['document_type'], 'original_name' => $docRow['original_name']],
                    afterState: null,
                    undoHandler: 'undo_imported_document_undone',
                    undoPayload: ['document_row' => $docRow, 'archive' => $archive, 'record_id' => $record->id, 'record_before' => $recordBefore],
                    actor: $request->user(),
                    request: $request,
                );
            });
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            throw $exception->redirectTo($returnRoute);
        }

        $message = 'The uploaded document was removed. You can now choose a replacement.';
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect($returnRoute)->with('success', $message);
    }

    public function download(Request $request, LtoRecord $record, ImportedRegistrationDocument $document): Response
    {
        $this->authorizeDocumentViewer($request, $record, $document);

        try {
            $stream = $this->readStream($document);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('lto.show', $record)
                ->with('error', 'This document could not be retrieved. The LTO team should check storage or upload it again.');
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

    public function preview(Request $request, LtoRecord $record, ImportedRegistrationDocument $document): Response
    {
        $this->authorizeDocumentViewer($request, $record, $document);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        try {
            $stream = $this->readStream($document);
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

    private function authorizeRecordViewer(Request $request, LtoRecord $record): void
    {
        abort_unless($this->isActive($request), 403);
        abort_unless(app(LtoRequestWorkflow::class)->visibleRecords($request->user())->whereKey($record->id)->exists(), 403);
        abort_unless($record->wasImportedClosed(), 404);
    }

    private function authorizeDocumentViewer(Request $request, LtoRecord $record, ImportedRegistrationDocument $document): void
    {
        $this->authorizeRecordViewer($request, $record);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);
    }

    /** @return resource */
    private function readStream(ImportedRegistrationDocument $document)
    {
        $stream = Storage::disk($document->disk)->readStream($document->path);
        if (! is_resource($stream)) {
            throw new \RuntimeException('Imported registration document is unavailable.');
        }

        return $stream;
    }

    private function isActive(Request $request): bool
    {
        return $request->user() !== null && strtolower(trim((string) $request->user()->status)) === 'active';
    }
}
