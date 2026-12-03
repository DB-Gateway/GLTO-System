<?php

namespace App\Services;

use App\Exceptions\DuplicateVehicleImport;
use App\Models\ImportedRegistrationDocument;
use App\Models\VehicleImportDraft;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use Throwable;

/** Keep reviewed YANA workbooks privately, linked to the uploader's account. */
class PendingVehicleImport
{
    public function stage(Request $request, array $preview): string
    {
        $this->pruneExpired();
        $filename = $request->file('file')?->getClientOriginalName() ?? 'Vehicle import';
        // Import routes already serialize mutations across this account's sessions.
        if ($draft = $this->findByFilename($request, $filename)) {
            throw new DuplicateVehicleImport($draft);
        }
        $token = (string) Str::uuid();
        $expiresAt = now()->addDays(7);
        // Keep the original deadline even when document uploads replace the manifest.
        $preview['_import_expires_at'] = $expiresAt->timestamp;
        $preview['_filename'] = $this->safeFilename($filename);
        $this->writePreview($token, $preview);
        try {
            VehicleImportDraft::create([
                'user_id' => $request->user()->id,
                'token' => $token,
                'expires_at' => $expiresAt,
            ]);
        } catch (Throwable $exception) {
            $this->deletePendingFiles($token);
            throw $exception;
        }
        $this->current($request, $token);

        return $token;
    }

    public function findByFilename(Request $request, string $filename): ?array
    {
        // Recover session-only drafts before checking the account's saved imports.
        $this->current($request);
        $key = mb_strtolower(trim($this->safeFilename($filename)));
        foreach ($this->summaries($request) as $draft) {
            if (mb_strtolower(trim($draft['name'])) === $key) {
                return $draft;
            }
        }

        return null;
    }

    public function get(Request $request, string $token): array
    {
        $pending = $this->current($request, $token);
        if (! is_array($pending) || ! $this->validToken($token)
            || ! is_string($pending['token'] ?? null) || ! hash_equals($pending['token'], $token)
            || ($pending['user_id'] ?? null) !== $request->user()?->id
            || ($pending['path'] ?? null) !== 'vehicle-imports/'.$token.'.json'
            || ! is_int($pending['expires_at'] ?? null)) {
            throw ValidationException::withMessages(['token' => 'This import is no longer available. Upload the workbook again.']);
        }

        return $this->readPreview($request, $pending);
    }

    /** Recover the account's draft even after the original browser session ends. */
    public function current(Request $request, ?string $token = null): ?array
    {
        $query = VehicleImportDraft::where('user_id', $request->user()->id);
        $rememberedToken = $request->session()->get('lto_import.token');
        $draft = $token !== null
            ? (clone $query)->where('token', $token)->first()
            : ((is_string($rememberedToken) ? (clone $query)->where('token', $rememberedToken)->first() : null)
                ?? $query->latest('id')->first());
        if (! $draft) {
            // Preserve valid drafts created by the earlier, session-only workflow.
            $legacy = $request->session()->get('lto_import');
            if (is_array($legacy) && ($legacy['user_id'] ?? null) === $request->user()->id
                && ($token === null || ($legacy['token'] ?? null) === $token)
                && is_string($legacy['token'] ?? null) && $this->validToken($legacy['token'])
                && ($legacy['path'] ?? null) === 'vehicle-imports/'.$legacy['token'].'.json'
                && is_int($legacy['expires_at'] ?? null) && $legacy['expires_at'] > now()->timestamp
                && Storage::disk('local')->exists($legacy['path'])
                && ! VehicleImportDraft::where('token', $legacy['token'])->exists()) {
                $draft = VehicleImportDraft::create([
                    'user_id' => $request->user()->id, 'token' => $legacy['token'],
                    'expires_at' => Carbon::createFromTimestamp($legacy['expires_at']),
                ]);
            } else {
                if ($token === null && ($legacy['user_id'] ?? null) === $request->user()->id) {
                    $request->session()->forget('lto_import');
                }

                return null;
            }
        }
        $pending = $this->metadata($draft);
        $request->session()->put('lto_import', $pending);

        return $pending;
    }

    public function summary(Request $request, ?string $token = null): ?array
    {
        $pending = $this->current($request, $token);
        if (! $pending) {
            return null;
        }
        try {
            $preview = $this->get($request, $pending['token']);
        } catch (ValidationException $exception) {
            return null;
        }

        return $this->summarize($pending, $preview);
    }

    /** List this account's drafts without changing the draft open in another tab. */
    public function summaries(Request $request): array
    {
        $summaries = [];
        foreach (VehicleImportDraft::where('user_id', $request->user()->id)->latest('id')->get() as $draft) {
            $pending = $this->metadata($draft);
            try {
                $summaries[] = $this->summarize($pending, $this->readPreview($request, $pending));
            } catch (ValidationException $exception) {
                // Expired or missing drafts are removed individually.
            }
        }

        return $summaries;
    }

    private function metadata(VehicleImportDraft $draft): array
    {
        return [
            'id' => $draft->id, 'token' => $draft->token, 'user_id' => $draft->user_id,
            'path' => 'vehicle-imports/'.$draft->token.'.json',
            'expires_at' => $draft->expires_at->timestamp,
            'created_at' => $draft->created_at->timestamp,
        ];
    }

    private function readPreview(Request $request, array $pending): array
    {
        if ($pending['expires_at'] <= now()->timestamp || ! Storage::disk('local')->exists($pending['path'])) {
            $this->forget($request, $pending['token']);
            throw ValidationException::withMessages(['token' => 'This import has expired. Upload the workbook again.']);
        }

        $preview = json_decode(Storage::disk('local')->get($pending['path']), true, 512, JSON_THROW_ON_ERROR);
        if (($preview['_format'] ?? null) !== 'yana-released-report-v1') {
            throw ValidationException::withMessages(['token' => 'This draft uses the previous import format. Upload the original YANA Released Report to continue.']);
        }
        // Older drafts copied accepted document values into the workbook preview.
        // Restore their original entries before any review or final import.
        foreach ($preview['rows'] ?? [] as $index => $row) {
            foreach (['color', 'address'] as $field) {
                $evidence = $preview['registration_overrides'][$row['row']][$field] ?? null;
                if (is_array($evidence) && is_string($evidence['original'] ?? null)) {
                    $preview['rows'][$index]['values'][$field] = $evidence['original'];
                }
            }
        }
        unset($preview['registration_overrides']);

        return $preview;
    }

    private function summarize(array $pending, array $preview): array
    {
        return [...$pending,
            'name' => $preview['_filename'] ?? 'Vehicle import',
            'minimized' => (bool) ($preview['_dashboard_minimized'] ?? false),
            'row_count' => count($preview['rows']),
            'closed_count' => 0,
            'ready_count' => count($preview['rows']),
        ];
    }

    public function minimize(Request $request, string $token): void
    {
        $this->get($request, $token);
        $this->withTokenLock($token, function () use ($request, $token) {
            $preview = $this->get($request, $token);
            $preview['_dashboard_minimized'] = true;
            $this->writePreview($token, $preview);

            return $preview;
        });
    }

    /** Stage selected OR/CR documents without creating vehicle or RFP records. */
    public function storeDocuments(Request $request, string $token, int $row, array $documents, ?bool $hasPhysicalPlate = null, bool $mismatchAcknowledged = false, bool $validationOnly = false): array
    {
        // Validate ownership before opening a token-specific private lock file.
        $this->get($request, $token);

        return $this->withTokenLock($token, function () use ($request, $token, $row, $documents, $hasPhysicalPlate, $mismatchAcknowledged, $validationOnly) {
            // Re-read while locked so concurrent rows never overwrite each other's metadata.
            $preview = $this->get($request, $token);
            $closedRowIndex = null;
            $closedRow = null;
            foreach ($preview['rows'] ?? [] as $index => $entry) {
                if ((int) $entry['row'] === $row
                    && in_array(($entry['values']['yana_status'] ?? null), ['Completed', 'Registered', 'Closed'], true)) {
                    $closedRowIndex = $index;
                    $closedRow = $entry;
                    break;
                }
            }
            if (! $closedRow) {
                throw ValidationException::withMessages(['row' => 'Choose an existing worksheet row with Registered status from this import.']);
            }
            $staged = $preview['registration_documents'][$row] ?? [];
            $files = array_intersect_key($documents[$row] ?? [], ImportedRegistrationDocument::TYPES);
            if ($files === []) {
                if ($hasPhysicalPlate !== null) {
                    $preview['physical_plates'][$row] = $hasPhysicalPlate;
                    if (! empty($preview['registration_documents'][$row]['certificate_of_registration'])) {
                        $preview['registration_documents'][$row]['certificate_of_registration']['has_physical_plate'] = $hasPhysicalPlate;
                    }
                    $this->writePreview($token, $preview);

                    return $preview;
                }
                throw ValidationException::withMessages(['closed_documents' => 'Choose an OR or CR document to upload.']);
            }
            foreach (array_keys($files) as $type) {
                if (! empty($staged[$type])) {
                    $label = ImportedRegistrationDocument::TYPES[$type];
                    throw ValidationException::withMessages([
                        "closed_documents.{$row}.{$type}" => "The {$label} is already uploaded. Undo it before uploading a replacement.",
                    ]);
                }
            }
            $previousFiles = $this->documents($request, $token, $preview, $row);
            $combined = array_replace_recursive($previousFiles, [$row => $files]);
            $physicalPlates = $this->physicalPlates($preview);
            if ($hasPhysicalPlate !== null) {
                $physicalPlates[$row] = $hasPhysicalPlate;
                $preview['physical_plates'][$row] = $hasPhysicalPlate;
            } else {
                $physicalPlates[$row] = $preview['physical_plates'][$row]
                    ?? $preview['registration_documents'][$row]['certificate_of_registration']['has_physical_plate']
                    ?? ($physicalPlates[$row] ?? false);
                $preview['physical_plates'][$row] = $physicalPlates[$row];
            }
            app(ImportedRegistrationWorkflow::class)->validate([$closedRow], $combined,
                requirePair: false,
                physicalPlates: $physicalPlates, mismatchAcknowledged: $mismatchAcknowledged, requirePhysicalPlate: false);
            if ($validationOnly) {
                return $preview;
            }
            $verifier = app(RegistrationDocumentVerification::class);
            $extracted = array_replace(
                $verifier->extractedVehicleAttributes($previousFiles[$row] ?? [], [], $closedRow['values']),
                $verifier->extractedVehicleAttributes($files, [], $closedRow['values'])
            );
            if ($extracted !== []) {
                $closedRow['values'] = array_replace($closedRow['values'], $extracted);
                $preview['rows'][$closedRowIndex]['values'] = $closedRow['values'];
            }
            $disk = Storage::disk('local');
            $newFiles = [];
            $metadata = [];

            try {
                foreach ($files as $type => $file) {
                    $directory = "vehicle-imports/{$token}/{$row}";
                    $filename = Str::uuid().'.'.$file->extension();
                    $path = $directory.'/'.$filename;
                    $newFiles[] = $path;
                    $storedPath = $file->storeAs($directory, $filename, ['disk' => 'local', 'visibility' => 'private']);
                    if (! is_string($storedPath) || $storedPath !== $path) {
                        throw new \RuntimeException('Unable to stage the imported registration documents.');
                    }
                    $metadata[$type] = [
                        'path' => $path,
                        'original_name' => $this->safeFilename($file->getClientOriginalName()),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'mismatch_accepted_signature' => $mismatchAcknowledged
                            ? app(RegistrationDocumentAcceptance::class)->forUpload($file, app(RegistrationDocumentContext::class)->forImportValues($closedRow['values'])) : null,
                        ...($type === 'certificate_of_registration' ? ['has_physical_plate' => $physicalPlates[$row]] : []),
                    ];
                }
                $preview['registration_documents'][$row] = array_replace($preview['registration_documents'][$row] ?? [], $metadata);
                $acceptance = app(RegistrationDocumentAcceptance::class);
                $context = app(RegistrationDocumentContext::class)->forImportValues($closedRow['values']);
                foreach ($combined[$row] as $type => $file) {
                    if ($mismatchAcknowledged || ! empty($preview['registration_documents'][$row][$type]['mismatch_accepted_signature'])) {
                        $preview['registration_documents'][$row][$type]['mismatch_accepted_signature'] =
                            $acceptance->forUpload($file, $context);
                    }
                }
                $this->writePreview($token, $preview);
            } catch (Throwable $exception) {
                foreach ($newFiles as $path) {
                    try {
                        $disk->delete($path);
                    } catch (Throwable $cleanupException) {
                        report($cleanupException);
                    }
                }
                if ($exception instanceof ValidationException) {
                    throw $exception;
                }
                report($exception);

                throw ValidationException::withMessages([
                    'closed_documents' => 'The documents could not be saved. Existing uploads have been kept. Choose the files again to retry.',
                ]);
            }

            // Keep older copies until confirmation/cancellation, in case a concurrent
            // confirmation is already reading a previous committed manifest.
            return $preview;
        });
    }

    /** Remove one staged OR/CR file so the uploader can choose a replacement. */
    public function undoDocument(Request $request, string $token, int $row, string $type): array
    {
        $this->get($request, $token);
        if (! array_key_exists($type, ImportedRegistrationDocument::TYPES)) {
            throw ValidationException::withMessages(['document_type' => 'Choose an OR or CR document to undo.']);
        }

        return $this->withTokenLock($token, function () use ($request, $token, $row, $type) {
            $preview = $this->get($request, $token);
            $closedRow = collect($preview['rows'] ?? [])->first(fn ($entry) => (int) ($entry['row'] ?? 0) === $row
                && in_array(($entry['values']['yana_status'] ?? null), ['Completed', 'Registered', 'Closed'], true));
            if (! $closedRow) {
                throw ValidationException::withMessages(['row' => 'Choose a Registered record from this pending import.']);
            }

            $document = $preview['registration_documents'][$row][$type] ?? null;
            if (! is_array($document)) {
                throw ValidationException::withMessages(["closed_documents.{$row}.{$type}" => 'This document is no longer saved in the pending import.']);
            }

            unset($preview['registration_documents'][$row][$type]);
            if (empty($preview['registration_documents'][$row])) {
                unset($preview['registration_documents'][$row]);
            }
            $this->writePreview($token, $preview);

            $path = $document['path'] ?? null;
            $prefix = preg_quote("vehicle-imports/{$token}/{$row}/", '#');
            if (is_string($path) && preg_match('#\\A'.$prefix.'[a-f0-9-]{36}\\.(?:pdf|jpg|jpeg|png)\\z#D', $path)) {
                try {
                    Storage::disk('local')->delete($path);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            return ['row' => $row, 'document_type' => $type, 'original_name' => $document['original_name'] ?? ''];
        });
    }

    /** Remove one record and any staged OR/CR files from the pending import. */
    public function removeRecord(Request $request, string $token, int $row): array
    {
        $this->get($request, $token);

        return $this->withTokenLock($token, function () use ($request, $token, $row) {
            $preview = $this->get($request, $token);
            $record = collect($preview['rows'] ?? [])->first(fn ($entry) => (int) ($entry['row'] ?? 0) === $row);
            if (! $record) {
                throw ValidationException::withMessages(['row' => 'This record is no longer in the pending import.']);
            }
            if (count($preview['rows'] ?? []) <= 1) {
                throw ValidationException::withMessages(['row' => 'Keep at least one record in the pending import.']);
            }

            $preview['rows'] = array_values(array_filter($preview['rows'], fn ($entry) => (int) ($entry['row'] ?? 0) !== $row));
            foreach (['warnings', 'unrecognized', 'rejected'] as $list) {
                if (isset($preview[$list]) && is_array($preview[$list])) {
                    $preview[$list] = array_values(array_filter($preview[$list], fn ($entry) => (int) ($entry['row'] ?? 0) !== $row));
                }
            }
            unset($preview['registration_documents'][$row]);
            $preview['_removed_rows'] = array_values(array_unique([
                ...array_map('intval', $preview['_removed_rows'] ?? []),
                $row,
            ]));
            $this->writePreview($token, $preview);

            try {
                Storage::disk('local')->deleteDirectory("vehicle-imports/{$token}/{$row}");
            } catch (Throwable $exception) {
                report($exception);
            }

            return ['cs_no' => $record['values']['cs_no'] ?? '', 'remaining_count' => count($preview['rows'])];
        });
    }

    /** @return array<int, array<string, UploadedFile>> */
    public function documents(Request $request, string $token, ?array $preview = null, ?int $onlyRow = null): array
    {
        $currentPreview = $this->get($request, $token);
        $preview ??= $currentPreview;
        $documents = [];
        $disk = Storage::disk('local');
        foreach ($preview['rows'] ?? [] as $entry) {
            if (! in_array(($entry['values']['yana_status'] ?? null), ['Completed', 'Registered', 'Closed'], true)) {
                continue;
            }
            $row = (int) $entry['row'];
            if ($onlyRow !== null && $row !== $onlyRow) {
                continue;
            }
            $staged = $preview['registration_documents'][$row] ?? [];
            foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
                if (! isset($staged[$type])) {
                    continue;
                }
                $metadata = $staged[$type];
                $path = is_array($metadata) ? ($metadata['path'] ?? null) : null;
                $prefix = preg_quote("vehicle-imports/{$token}/{$row}/", '#');
                if (! is_string($path) || ! preg_match('#\A'.$prefix.'[a-f0-9-]{36}\.(?:pdf|jpg|jpeg|png)\z#D', $path)
                    || ! $disk->exists($path)) {
                    throw ValidationException::withMessages([
                        "closed_documents.{$row}.{$type}" => "Row {$row}: the saved {$label} is no longer available. Upload this document again.",
                    ]);
                }
                $documents[$row][$type] = new UploadedFile(
                    $disk->path($path), $metadata['original_name'], $metadata['mime_type'], null, true
                );
            }
        }

        return $documents;
    }

    /** Physical plate answers travel with each staged CR or preview physical plates until the import commits. */
    public function physicalPlates(array $preview): array
    {
        $answers = [];
        foreach ($preview['physical_plates'] ?? [] as $row => $answer) {
            if (is_bool($answer)) {
                $answers[$row] = $answer;
            }
        }
        foreach ($preview['registration_documents'] ?? [] as $row => $documents) {
            $answer = $documents['certificate_of_registration']['has_physical_plate'] ?? null;
            if (is_bool($answer)) {
                $answers[$row] = $answer;
            }
        }

        return $answers;
    }

    public function forget(Request $request, ?string $token = null): void
    {
        $token ??= $this->current($request)['token'] ?? null;
        if ($token && VehicleImportDraft::where('user_id', $request->user()->id)->where('token', $token)->exists()) {
            if ($request->session()->get('lto_import.token') === $token) {
                $request->session()->forget('lto_import');
            }
            $this->deletePendingFiles($token);
        }
    }

    public function pruneExpired(): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subMinutes(30)->timestamp;
        foreach ($disk->files('vehicle-imports') as $path) {
            if (! preg_match('#\Avehicle-imports/([a-zA-Z0-9_-]+)\.json\z#D', $path, $matches)) {
                continue;
            }
            try {
                $preview = json_decode($disk->get($path), true);
                $expiresAt = is_array($preview) ? ($preview['_import_expires_at'] ?? null) : null;
                $expired = is_int($expiresAt) ? $expiresAt <= now()->timestamp : $disk->lastModified($path) <= $cutoff;
                if ($expired) {
                    $disk->delete($path);
                    if ($this->validToken($matches[1])) {
                        $this->deletePendingFiles($matches[1]);
                    }
                }
            } catch (UnableToRetrieveMetadata|UnableToReadFile) {
                // Another upload or the scheduled cleanup may have removed it.
            }
        }
        // Remove abandoned token folders left after an interrupted manifest cleanup.
        foreach ($disk->directories('vehicle-imports') as $directory) {
            $token = basename($directory);
            if ($directory !== 'vehicle-imports/'.$token || ! $this->validToken($token)) {
                continue;
            }
            try {
                if (! $disk->exists('vehicle-imports/'.$token.'.json') && $disk->lastModified($directory) <= $cutoff) {
                    $disk->deleteDirectory($directory);
                }
            } catch (UnableToRetrieveMetadata) {
                // Another uploader may have completed the same cleanup.
            }
        }
    }

    private function writePreview(string $token, array $preview): void
    {
        $disk = Storage::disk('local');
        $path = 'vehicle-imports/'.$token.'.json';
        $temporaryPath = 'vehicle-imports/'.$token.'.'.Str::uuid().'.tmp';
        try {
            if (! $disk->put($temporaryPath, json_encode($preview, JSON_THROW_ON_ERROR), ['visibility' => 'private'])
                || ! $disk->move($temporaryPath, $path)) {
                throw new \RuntimeException('Unable to store the vehicle import for review.');
            }
        } finally {
            if ($disk->exists($temporaryPath)) {
                $disk->delete($temporaryPath);
            }
        }
    }

    private function withTokenLock(string $token, callable $action): array
    {
        $disk = Storage::disk('local');
        $directory = 'vehicle-imports/'.$token;
        try {
            if (! $disk->makeDirectory($directory)) {
                throw new \RuntimeException('Unable to create private import document storage.');
            }
            $lock = @fopen($disk->path($directory.'/.lock'), 'c');
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages(['closed_documents' => 'The import documents are unavailable. Try again in a moment.']);
        }
        if ($lock === false) {
            throw ValidationException::withMessages(['closed_documents' => 'The import documents are unavailable. Try again in a moment.']);
        }
        $locked = false;
        try {
            $deadline = microtime(true) + 5;
            do {
                $locked = flock($lock, LOCK_EX | LOCK_NB);
                if ($locked) {
                    return $action();
                }
                usleep(50000);
            } while (microtime(true) < $deadline);

            throw ValidationException::withMessages(['closed_documents' => 'Documents for this import are still being saved. Try again in a moment.']);
        } finally {
            if ($locked) {
                flock($lock, LOCK_UN);
            }
            fclose($lock);
        }
    }

    private function deletePendingFiles(string $token): void
    {
        // Only derive deletion targets from a validated UUID under this private prefix.
        if (! $this->validToken($token)) {
            return;
        }
        $disk = Storage::disk('local');
        $disk->delete('vehicle-imports/'.$token.'.json');
        $disk->deleteDirectory('vehicle-imports/'.$token);
        VehicleImportDraft::where('token', $token)->delete();
    }

    private function validToken(string $token): bool
    {
        return (bool) preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/D', $token);
    }

    private function safeFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?: 'registration-document';

        return mb_substr($filename, 0, 255);
    }
}
