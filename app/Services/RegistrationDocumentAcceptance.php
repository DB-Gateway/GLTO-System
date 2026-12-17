<?php

namespace App\Services;

use App\Models\ImportedRegistrationDocument;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Bind a user's upload confirmation to the exact document and current vehicle details. */
class RegistrationDocumentAcceptance
{
    /** Only fields that differed in a document accepted against the current vehicle are marked. */
    public function acceptedFields(array $documents, array $vehicle): array
    {
        return array_keys($this->acceptedMismatchDetails($documents, $vehicle));
    }

    /** Return the accepted values that still match the exact saved documents and vehicle state. */
    public function acceptedMismatchDetails(array $documents, array $vehicle): array
    {
        $fields = [];
        foreach ($documents as $document) {
            if (! $document instanceof VehicleRegistrationDocument && ! $document instanceof ImportedRegistrationDocument) {
                continue;
            }
            $mismatches = $document->accepted_mismatches;
            if (! is_array($mismatches) || $mismatches === []) {
                continue;
            }
            $saved = $document->mismatch_accepted_signature;
            if (! is_string($saved) || $saved === '') {
                continue;
            }
            $current = $this->forStored($document, $vehicle);
            if (! is_string($current) || ! hash_equals($saved, $current)) {
                continue;
            }
            foreach ($mismatches as $mismatch) {
                $field = $mismatch['field'] ?? null;
                $expected = (string) ($vehicle[$field] ?? '');
                if ($field === 'plate_assignment' && ($mismatch['comparison'] ?? null) === 'plate_request') {
                    $request = app(RegistrationPlateRequest::class)->forVehicle(app(RegistrationDocumentContext::class)->forValues($vehicle));
                    if ($request === null) {
                        continue;
                    }
                    $expected = app(RegistrationPlateRequest::class)->expected($request);
                }
                if (is_string($field) && array_key_exists($field, RegistrationDocumentVerification::FIELDS)
                    && ($mismatch['document_type'] ?? null) === $document->document_type
                    && ($mismatch['current'] ?? null) === $expected) {
                    $fields[$field][] = [
                        'label' => $mismatch['label'] ?? RegistrationDocumentVerification::FIELDS[$field],
                        'current' => $expected,
                        'proposed' => (string) ($mismatch['proposed'] ?? ''),
                        'document_type' => $document->document_type,
                    ];
                }
            }
        }

        return $fields;
    }

    /** Keep the accepted differences attached to their source OR or CR. */
    public function forDocument(array $mismatches, string $type): array
    {
        return array_values(array_filter($mismatches, fn ($mismatch) => ($mismatch['document_type'] ?? null) === $type));
    }

    public function forUpload(UploadedFile $file, array $vehicle): ?string
    {
        $hash = hash_file('sha256', $file->getPathname());

        return is_string($hash) ? $this->signature($hash, $vehicle) : null;
    }

    /** @var array<string, string> */
    private static array $storedHashMemo = [];

    public static function flushHashMemo(): void
    {
        self::$storedHashMemo = [];
    }

    public function forStored(VehicleRegistrationDocument|ImportedRegistrationDocument $document, array $vehicle): ?string
    {
        try {
            $disk = Storage::disk($document->disk);
            $path = (string) $document->path;
            $actualSize = 0;
            $mtime = 0;
            try {
                $mtime = (int) $disk->lastModified($path);
                $actualSize = (int) $disk->size($path);
            } catch (Throwable) {
                // Fall back to streaming without cache if metadata lookup fails.
            }

            // Only cache files whose mtime is settled (>1s old) so same-second writes never serve a stale hash.
            $canCache = $mtime > 0 && $actualSize > 0 && $mtime < (time() - 1);
            $memoKey = $canCache ? "{$document->disk}|{$path}|{$actualSize}|{$mtime}" : null;
            if ($memoKey !== null && isset(self::$storedHashMemo[$memoKey])) {
                return $this->signature(self::$storedHashMemo[$memoKey], $vehicle);
            }
            if ($memoKey !== null) {
                try {
                    $cachedHash = \Illuminate\Support\Facades\Cache::get('glps:doc_sha256:'.md5($memoKey));
                    if (is_string($cachedHash) && $cachedHash !== '') {
                        self::$storedHashMemo[$memoKey] = $cachedHash;

                        return $this->signature($cachedHash, $vehicle);
                    }
                } catch (Throwable) {
                }
            }

            $stream = $disk->readStream($path);
            if (! is_resource($stream)) {
                return null;
            }
            try {
                $context = hash_init('sha256');
                $bytes = hash_update_stream($context, $stream, 10 * 1024 * 1024 + 1);
                if ($bytes > 10 * 1024 * 1024) {
                    return null;
                }

                $contentHash = hash_final($context);
                if ($memoKey !== null) {
                    self::$storedHashMemo[$memoKey] = $contentHash;
                    try {
                        \Illuminate\Support\Facades\Cache::put('glps:doc_sha256:'.md5($memoKey), $contentHash, 3600);
                    } catch (Throwable) {
                    }
                }

                return $this->signature($contentHash, $vehicle);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            // The document validator reports unavailable/unreadable files to the user.
            return null;
        }
    }

    public function isStoredAcknowledged(VehicleRegistrationDocument|ImportedRegistrationDocument $document, array $vehicle): bool
    {
        $saved = $document->mismatch_accepted_signature;
        if (! is_string($saved) || $saved === '') {
            return false;
        }
        $current = $this->forStored($document, $vehicle);

        return is_string($current) && hash_equals($saved, $current);
    }

    public function storedPairAcknowledged(array $documents, array $vehicle): bool
    {
        if (count($documents) !== 2) {
            return false;
        }
        foreach ($documents as $document) {
            if (! $this->isStoredAcknowledged($document, $vehicle)) {
                return false;
            }
        }

        return true;
    }

    private function signature(string $contentHash, array $vehicle): string
    {
        $details = [];
        foreach (array_keys(RegistrationDocumentVerification::FIELDS) as $field) {
            $details[$field] = (string) ($vehicle[$field] ?? '');
        }
        $request = app(RegistrationPlateRequest::class)->forVehicle(app(RegistrationDocumentContext::class)->forValues($vehicle));
        if ($request !== null) {
            $details['_plate_request'] = $request;
        }

        return hash('sha256', $contentHash."\n".json_encode($details, JSON_THROW_ON_ERROR));
    }
}
