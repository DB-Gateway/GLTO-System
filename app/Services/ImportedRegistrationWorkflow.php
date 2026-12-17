<?php

namespace App\Services;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequestItem;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportedRegistrationWorkflow
{
    public function __construct(private readonly RegistrationDocumentVerification $verification) {}

    /**
     * Validate supplied files and optionally require both documents for every Closed row.
     *
     * @param  array<int, array{row: int, values: array}>  $closedRows
     * @param  array<int, array<string, UploadedFile>>  $documents
     */
    public function validate(array $closedRows, array $documents, bool $requirePair = true, array $physicalPlates = [], bool $mismatchAcknowledged = false, bool $requirePhysicalPlate = true, array $mismatchAcknowledgements = []): array
    {
        $rules = [];
        $attributes = [];
        foreach ($closedRows as $row) {
            $worksheetRow = (int) $row['row'];
            $csNo = trim((string) ($row['values']['cs_no'] ?? ''));
            $rowLabel = "Row {$worksheetRow}".($csNo !== '' ? " (CS No. {$csNo})" : '');
            foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
                if (! $requirePair && ! array_key_exists($type, $documents[$worksheetRow] ?? [])) {
                    continue;
                }
                $key = "closed_documents.{$worksheetRow}.{$type}";
                $rules[$key] = $this->fileRules(required: true);
                $attributes[$key] = "{$rowLabel}: {$label}";
            }
            if ($requirePhysicalPlate && isset($documents[$worksheetRow]['certificate_of_registration'])) {
                $key = "closed_physical_plates.{$worksheetRow}";
                $rules[$key] = ['required', 'boolean'];
                $attributes[$key] = "{$rowLabel}: physical plate availability";
            }
        }

        Validator::make(['closed_documents' => $documents, 'closed_physical_plates' => $physicalPlates], $rules, [
            'closed_physical_plates.*.required' => ':attribute is required. Select Yes or No when uploading the CR; if the CR is already saved in this import, undo it and upload it again.',
            'required' => ':attribute is required for an entry imported as Closed.',
            'file' => ':attribute must be an uploaded file.',
            'mimes' => ':attribute must be a PDF, JPG, JPEG, or PNG file.',
            'mimetypes' => ':attribute must contain a valid PDF, JPG, JPEG, or PNG document.',
            'extensions' => ':attribute must use a .pdf, .jpg, .jpeg, or .png filename extension.',
            'max' => ':attribute must be no larger than 10 MB.',
        ], $attributes)->validate();

        foreach ($closedRows as $row) {
            $worksheetRow = (int) $row['row'];
            $files = array_intersect_key($documents[$worksheetRow] ?? [], ImportedRegistrationDocument::TYPES);
            // Importing without documents remains available; a supplied upload always needs its counterpart.
            if ($files !== [] || $requirePair) {
                $this->verification->validateFiles($files, app(RegistrationDocumentContext::class)->forImportValues($row['values']),
                    "closed_documents.{$worksheetRow}.", $mismatchAcknowledged || ($mismatchAcknowledgements[$worksheetRow] ?? false));
            }
        }

        return [];
    }

    /**
     * Attach private OR/CR files inside the caller's database transaction.
     * The caller owns rollback cleanup for all newly written files in its batch.
     *
     * @param  array<string, UploadedFile>  $files
     * @param  array<int, array{disk: string, path: string}>  $newFiles
     */
    public function attach(LtoRecord $record, array $files, User $user, array &$newFiles, ?bool $hasPhysicalPlate = null, bool $mismatchAcknowledged = false): void
    {
        $this->authorize($user);
        if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
            abort_unless(app(LtoRequestWorkflow::class)->visibleRecords($user)->whereKey($record->id)->exists(), 403);
        }
        $this->assertImportedRegistration($record);
        $files = array_intersect_key($files, ImportedRegistrationDocument::TYPES);
        $existingDocuments = $record->importedRegistrationDocuments()->get();

        if ($files === []) {
            throw ValidationException::withMessages([
                'registration' => 'Choose an Official Receipt or Certificate of Registration to upload.',
            ]);
        }
        if (isset($files['certificate_of_registration']) && $hasPhysicalPlate === null) {
            throw ValidationException::withMessages(['has_physical_plate' => 'Select Yes or No to indicate whether this vehicle has a physical plate.']);
        }

        $this->validateFiles($files);
        $vehicle = app(RegistrationDocumentContext::class)->forRecord($record);
        $this->verification->validateFiles($files, $vehicle,
            mismatchAcknowledged: $mismatchAcknowledged, storedDocuments: $existingDocuments->all());
        $acceptance = app(RegistrationDocumentAcceptance::class);
        $mismatches = $mismatchAcknowledged
            ? $this->verification->mismatchesForFiles($files, $vehicle, storedDocuments: $existingDocuments->all()) : [];
        $extracted = $this->verification->extractedVehicleAttributes($files, $existingDocuments->all(), $vehicle);
        if ($extracted !== []) {
            $record->update($extracted);
            foreach (PaymentRequestItem::where('lto_record_id', $record->id)->get() as $linkedItem) {
                if (is_array($linkedItem->unit_snapshot)) {
                    $linkedItem->update([
                        'unit_snapshot' => array_replace($linkedItem->unit_snapshot, $extracted),
                    ]);
                }
            }
            $vehicle = app(RegistrationDocumentContext::class)->forRecord($record->fresh());
        }

        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $replacedFiles = [];
        foreach ($files as $type => $file) {
            $directory = "imported-registrations/{$record->id}";
            $filename = Str::uuid().'.'.$file->extension();
            $path = $directory.'/'.$filename;
            // Track the intended path first, so a partial write can also be removed.
            $newFiles[] = ['disk' => $disk, 'path' => $path];
            $storedPath = $file->storeAs($directory, $filename, ['disk' => $disk, 'visibility' => 'private']);
            if (! is_string($storedPath) || $storedPath !== $path) {
                throw new \RuntimeException('Imported registration document storage did not return a path.');
            }
            app(EmergencyUploadBackup::class)->capture($file, 'imported-registrations', $disk, $path);

            $previous = $existingDocuments->firstWhere('document_type', $type);
            if ($previous) {
                $replacedFiles[] = ['disk' => $previous->disk, 'path' => $previous->path];
            }

            $record->importedRegistrationDocuments()->updateOrCreate(['document_type' => $type], [
                'disk' => $disk,
                'path' => $path,
                'original_name' => $this->safeFilename($file->getClientOriginalName()),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => $user->id,
                'mismatch_accepted_signature' => $mismatchAcknowledged ? $acceptance->forUpload($file, $vehicle) : null,
                'accepted_mismatches' => $acceptance->forDocument($mismatches, $type),
            ]);
        }

        if ($mismatchAcknowledged) {
            foreach ($existingDocuments as $document) {
                if (! isset($files[$document->document_type])) {
                    $document->update([
                        'mismatch_accepted_signature' => $acceptance->forStored($document, $vehicle),
                        'accepted_mismatches' => $acceptance->forDocument($mismatches, $document->document_type),
                    ]);
                }
            }
        } elseif ($extracted !== []) {
            foreach ($existingDocuments as $document) {
                if (! isset($files[$document->document_type]) && is_string($document->mismatch_accepted_signature) && $document->mismatch_accepted_signature !== '') {
                    $document->update([
                        'mismatch_accepted_signature' => $acceptance->forStored($document, $vehicle),
                    ]);
                }
            }
        }

        $record->unsetRelation('importedRegistrationDocuments');
        if (isset($files['certificate_of_registration'])) {
            $record->update(['has_physical_plate' => $hasPhysicalPlate]);
        }
        $isComplete = $record->importedRegistrationDocumentsComplete() && (bool) $record->has_physical_plate;
        $record->update(['status' => $isComplete ? 'Registered' : 'On Going']);
        // Existing copies stay available until the complete import/replacement commits.
        DB::afterCommit(fn () => $this->cleanup($replacedFiles));
    }

    /** Check selected files against saved vehicle details and counterparts without storing them. */
    public function checkDocuments(LtoRecord $record, array $files, User $user, bool $mismatchAcknowledged = false): void
    {
        $this->authorize($user);
        if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
            abort_unless(app(LtoRequestWorkflow::class)->visibleRecords($user)->whereKey($record->id)->exists(), 403);
        }
        $this->assertImportedRegistration($record);
        $files = array_intersect_key($files, ImportedRegistrationDocument::TYPES);

        if ($files === []) {
            throw ValidationException::withMessages([
                'registration' => 'Choose an Official Receipt or Certificate of Registration to check.',
            ]);
        }

        $this->validateFiles($files);
        $existingDocuments = $record->importedRegistrationDocuments()->get();
        $vehicle = app(RegistrationDocumentContext::class)->forRecord($record);
        $this->verification->validateFiles($files, $vehicle,
            mismatchAcknowledged: $mismatchAcknowledged, storedDocuments: $existingDocuments->all());
    }

    /** @param array<string, UploadedFile> $files */
    public function replace(LtoRecord $record, array $files, User $user, bool $mismatchAcknowledged = false): void
    {
        $this->authorize($user);
        $newFiles = [];

        try {
            // A retry would repeat file writes, so use one transaction attempt.
            DB::transaction(function () use ($record, $files, $user, $mismatchAcknowledged, &$newFiles) {
                $lockedRecord = app(LtoRequestWorkflow::class)->visibleRecords($user)
                    ->whereKey($record->id)->lockForUpdate()->firstOrFail();
                // The edit page's saved availability remains authoritative during replacements.
                $this->attach($lockedRecord, $files, $user, $newFiles, (bool) $lockedRecord->has_physical_plate, $mismatchAcknowledged);
                $lockedRecord->update(['updated_by' => $user->id]);
            });
        } catch (Throwable $exception) {
            $this->cleanup($newFiles);
            if ($exception instanceof ValidationException || $exception instanceof ModelNotFoundException) {
                throw $exception;
            }
            report($exception);

            throw ValidationException::withMessages([
                'registration' => 'The documents could not be saved. Please try again; existing documents have been kept.',
            ]);
        }
    }

    public function undo(LtoRecord $record, ImportedRegistrationDocument $document, User $user): void
    {
        $this->authorize($user);

        DB::transaction(function () use ($record, $document, $user) {
            $lockedRecord = app(LtoRequestWorkflow::class)->visibleRecords($user)
                ->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $this->assertImportedRegistration($lockedRecord);
            $lockedDocument = $lockedRecord->importedRegistrationDocuments()
                ->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $file = ['disk' => $lockedDocument->disk, 'path' => $lockedDocument->path];
            $lockedDocument->delete();
            $lockedRecord->update(['status' => 'On Going', 'updated_by' => $user->id]);

            DB::afterCommit(fn () => $this->cleanup([$file]));
        });
    }

    /** @param array<int, array{disk: string, path: string}> $files */
    public function cleanup(array $files): void
    {
        foreach ($files as $file) {
            try {
                Storage::disk($file['disk'])->delete($file['path']);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function fileRules(bool $required): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'file',
            'mimes:pdf,jpg,jpeg,png',
            'mimetypes:application/pdf,image/jpeg,image/png',
            'extensions:pdf,jpg,jpeg,png',
            'max:10240',
        ];
    }

    /** @param array<string, UploadedFile> $files */
    private function validateFiles(array $files): void
    {
        $rules = [];
        $attributes = [];
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $rules[$type] = $this->fileRules(required: false);
            $attributes[$type] = $label;
        }

        Validator::make($files, $rules, [], $attributes)->validate();
    }

    private function authorize(User $user): void
    {
        abort_unless(strtolower(trim((string) $user->status)) === 'active' && ($user->isLTOStaff() || $user->isLTOSupervisor()), 403);
    }

    private function assertImportedRegistration(LtoRecord $record): void
    {
        if ($record->isAwaitingTransfer()
            || ! $record->wasImportedClosed()
            || ! in_array(strtoupper(trim((string) $record->status)), ['CLOSED', 'COMPLETED', 'REGISTERED', 'ON GOING', 'ONGOING'], true)
            || ! in_array(strtoupper(trim((string) $record->yana_status)), ['CLOSED', 'COMPLETED', 'REGISTERED'], true)) {
            throw ValidationException::withMessages([
                'registration' => 'Direct OR/CR uploads are available only for vehicles imported as registered with Closed status.',
            ]);
        }
    }

    private function safeFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?: 'registration-document';

        return mb_substr($filename, 0, 255);
    }
}
