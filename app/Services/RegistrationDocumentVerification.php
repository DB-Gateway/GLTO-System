<?php

namespace App\Services;

use App\Exceptions\RegistrationOverrideRequired;
use App\Exceptions\RegistrationValidationFailed;
use App\Models\ImportedRegistrationDocument;
use App\Models\PaymentRequestItem;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Compare labelled OR/CR contents with entered vehicle data before accepting a file. */
class RegistrationDocumentVerification
{
    public const FIELDS = [
        'customer' => 'Customer name',
        'engine_no' => 'Engine number',
        'chassis_no' => 'Chassis number',
        'mv_file_no' => 'MV file no.',
        'plate_assignment' => 'Plate no.',
        'address' => 'Address',
        'color' => 'Color',
    ];

    private const OPTIONAL_SYSTEM_FIELDS = ['mv_file_no', 'plate_assignment', 'color', 'address'];

    private const DOCUMENT_TYPES = ['official_receipt', 'certificate_of_registration'];

    private const LABELS = [
        'customer' => "(?:OWNER['’]?S\\s+NAME|REGISTERED\\s+OWNER(?:['’]S)?(?:\\s+NAME)?|CUSTOMER\\s+NAME|NAME\\s+OF\\s+(?:OWNER|CUSTOMER)|RECEIVED\\s+FROM|NAME)",
        'address' => "(?:OWNER['’]?S\\s+AD[DO]RESS|REGISTERED\\s+ADDRESS|CUSTOMER\\s+ADDRESS|ADDRESS)",
        'engine_no' => '(?:ENGINE\\s*(?:NO\\.?|NUMBER))',
        'chassis_no' => '(?:CHASS?IS\\s*(?:NO\\.?|NUMBER))',
        // Recognize VIN as a backup for chassis number verification without exposing it as a standalone field.
        'vin' => '(?:V\\.?I\\.?N(?:\\s*(?:NO\\.?|NUMBER))?)',
        'mv_file_no' => '(?:(?:M\\.?V\\.?\\s*)?FILE\\s*(?:NO\\.?|NUMBER))',
        'plate_assignment' => '(?:PLATE\\s*(?:NO\\.?|NUMBER))',
        // Recognize model labels to separate columns and addresses, without validating model values.
        'model' => '(?:SERIES\\h*\\/\\h*MODEL|SERIES\\h+MODEL|VEHICLE\\h+MODEL|MODEL|SERIES)',
        'color' => '(?:(?:VEHICLE\\h+)?COLOU?R)',
    ];

    private array $texts = [];

    public function __construct(private readonly RegistrationDocumentText $reader) {}

    /** Use current entered details; a portable RFP can instead carry a standalone snapshot. */
    public function vehicleForItem(PaymentRequestItem $item): array
    {
        $record = $item->record()->lockForUpdate()->first();

        return app(RegistrationDocumentContext::class)->forItem($item, $record);
    }

    /**
     * Verify both documents without deriving changes to the saved vehicle data.
     * Uploaded replacements take precedence over saved copies of the same type.
     * Acknowledgement permits readable differences only; invalid files still fail.
     *
     * @param  array<string, UploadedFile>  $files
     * @param  array<VehicleRegistrationDocument|ImportedRegistrationDocument>  $storedDocuments
     * @return array{}
     */
    public function validateFiles(array $files, array $vehicle, string $prefix = '', bool $mismatchAcknowledged = false, array $storedDocuments = []): array
    {
        $mismatches = $this->mismatchesForFiles($files, $vehicle, $prefix, $storedDocuments);
        if ($mismatches) {
            $nonOverridableFields = ['plate_assignment', 'customer'];
            $nonOverridableErrors = [];
            foreach ($mismatches as $mismatch) {
                $field = $mismatch['field'] ?? null;
                if (in_array($field, $nonOverridableFields, true)) {
                    $nonOverridableErrors[$prefix.$mismatch['document_type']][] = $this->fieldError($field);
                }
            }

            if ($mismatchAcknowledged) {
                if ($nonOverridableErrors !== []) {
                    $nonOverridableMismatches = array_values(array_filter(
                        $mismatches,
                        fn (array $mismatch): bool => in_array($mismatch['field'] ?? null, $nonOverridableFields, true)
                    ));

                    throw new RegistrationValidationFailed($nonOverridableErrors, $nonOverridableMismatches);
                }

                return [];
            }

            $acceptance = app(RegistrationDocumentAcceptance::class);
            $errors = [];
            $unacknowledgedMismatches = [];
            foreach ($mismatches as $mismatch) {
                $docType = $mismatch['document_type'];
                // If this mismatch belongs to a stored document that was already accepted, do not fail the upload
                // (plate number and customer name mismatches can never be accepted).
                $isStoredDoc = ! isset($files[$docType]);
                $storedDoc = $isStoredDoc ? collect($storedDocuments)->firstWhere('document_type', $docType) : null;
                if (! in_array($mismatch['field'] ?? null, $nonOverridableFields, true) && $storedDoc && $acceptance->isStoredAcknowledged($storedDoc, $vehicle)) {
                    continue;
                }
                $unacknowledgedMismatches[] = $mismatch;
                $errors[$prefix.$docType][] = $this->fieldError($mismatch['field']);
            }
            if ($unacknowledgedMismatches) {
                throw new RegistrationOverrideRequired($errors, $unacknowledgedMismatches);
            }
        }

        return [];
    }

    /** Return readable differences after the same structural checks used for upload validation. */
    public function mismatchesForFiles(array $files, array $vehicle, string $prefix = '', array $storedDocuments = []): array
    {
        $vehicle = app(RegistrationDocumentContext::class)->forValues($vehicle);
        $sources = [];
        foreach ($storedDocuments as $document) {
            if ($document instanceof VehicleRegistrationDocument || $document instanceof ImportedRegistrationDocument) {
                $sources[$document->document_type] = $document;
            }
        }
        foreach ($files as $type => $file) {
            if (! in_array($type, self::DOCUMENT_TYPES, true) || ! $file instanceof UploadedFile) {
                throw ValidationException::withMessages([$prefix.$type => 'Document not matched.']);
            }
            $sources[$type] = $file;
        }
        if (empty($sources)) {
            throw ValidationException::withMessages([$prefix.'official_receipt' => 'Choose an Official Receipt or Certificate of Registration to check.']);
        }

        $errors = [];
        $errorComparisons = [];
        $documents = [];
        foreach ($sources as $type => $source) {
            try {
                $documents[$type] = $source instanceof UploadedFile
                    ? $this->readDocument($source->getPathname(), (string) $source->getMimeType(), $source->getClientOriginalName(), $type, $vehicle, $prefix.$type)
                    : $this->readStoredDocument($source, $vehicle, $prefix.$type);
            } catch (ValidationException $exception) {
                $errors = array_merge($errors, $exception->errors());
                if ($exception instanceof RegistrationValidationFailed) {
                    $errorComparisons = array_merge($errorComparisons, $exception->mismatches);
                }
            }
        }
        $mismatches = $this->compareDocuments($documents, $vehicle);
        if ($errors) {
            $comparisons = array_values(array_merge($errorComparisons, $mismatches));
            if ($comparisons !== []) {
                throw new RegistrationValidationFailed($errors, $comparisons);
            }

            throw ValidationException::withMessages($errors);
        }

        return $mismatches;
    }

    /**
     * Compare readable document fields against the vehicle's system values.
     *
     * @param  array<string, array<string, list<string>>>  $documents
     * @return list<array<string, string>>
     */
    private function compareDocuments(array $documents, array $vehicle): array
    {
        $mismatches = [];
        $plateRequests = app(RegistrationPlateRequest::class);
        $plateRequest = $plateRequests->forVehicle($vehicle);
        foreach (self::FIELDS as $field => $label) {
            if (in_array($field, ['mv_file_no', 'address'], true)) {
                continue;
            }
            if ($field === 'plate_assignment' && $plateRequest === null) {
                continue;
            }
            foreach ($documents as $type => $fields) {
                if (! isset($fields[$field][0])) {
                    continue;
                }
                $actual = $fields[$field][0];
                $current = (string) ($vehicle[$field] ?? '');
                if ($field === 'plate_assignment' && $plateRequest !== null) {
                    if ($plateRequests->matches($plateRequest, $actual)) {
                        continue;
                    }
                    $mismatches[] = [
                        'field' => $field,
                        'label' => $plateRequest['type'] === 'special' ? 'Special plate request' : 'Plate ending request',
                        'current' => $plateRequests->expected($plateRequest),
                        'proposed' => $actual, 'document_type' => $type, 'comparison' => 'plate_request',
                    ];

                    continue;
                }
                if ($this->matches($field, $current, $actual)) {
                    continue;
                }
                if ($field === 'chassis_no' && $this->backupVinMatches($fields, $current)) {
                    continue;
                }
                $mismatches[] = [
                    'field' => $field, 'label' => $label, 'current' => $current,
                    'proposed' => $actual, 'document_type' => $type,
                ];
            }
        }

        return $mismatches;
    }

    /** @return array{} */
    public function validatePair(array $storedDocuments, array $vehicle, string $prefix = '', bool $mismatchAcknowledged = false): array
    {
        return $this->validateFiles([], $vehicle, $prefix, $mismatchAcknowledged, $storedDocuments);
    }

    private function readStoredDocument(VehicleRegistrationDocument|ImportedRegistrationDocument $document, array $vehicle, string $errorKey): array
    {
        return $this->withStoredDocumentPath(
            $document,
            $errorKey,
            fn (string $uri) => $this->readDocument(
                $uri,
                $document->mime_type,
                $document->original_name,
                $document->document_type,
                $vehicle,
                $errorKey
            )
        );
    }

    /**
     * Extract non-empty MV file number, plate number, and address from stored
     * then newly uploaded documents so newly uploaded files take precedence.
     *
     * @param  array<string, UploadedFile>  $files
     * @param  array<VehicleRegistrationDocument|ImportedRegistrationDocument>  $storedDocuments
     * @return array<string, string>
     */
    public function extractedVehicleAttributes(array $files, array $storedDocuments = [], array $vehicle = []): array
    {
        $attributes = [];
        $storedByType = [];
        foreach ($storedDocuments as $document) {
            if ($document instanceof VehicleRegistrationDocument || $document instanceof ImportedRegistrationDocument) {
                $storedByType[$document->document_type] = $document;
            }
        }

        foreach (self::DOCUMENT_TYPES as $type) {
            $document = $storedByType[$type] ?? null;
            if ($document === null) {
                continue;
            }
            try {
                $fields = $this->withStoredDocumentPath(
                    $document,
                    $type,
                    fn (string $uri) => $this->extractFieldsFromPath($uri, (string) $document->mime_type)
                );
            } catch (Throwable) {
                $fields = [];
            }
            $attributes = $this->mergeExtractedAttributes($attributes, $fields);
        }

        foreach (self::DOCUMENT_TYPES as $type) {
            $file = $files[$type] ?? null;
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $fields = $this->extractFieldsFromPath($file->getPathname(), (string) $file->getMimeType());
            $attributes = $this->mergeExtractedAttributes($attributes, $fields);
        }

        return $attributes;
    }

    private function withStoredDocumentPath(VehicleRegistrationDocument|ImportedRegistrationDocument $document, string $errorKey, callable $callback): mixed
    {
        // Private disks may be remote; use a bounded local copy for text extraction.
        $missingMessage = 'Saved document not clear. Upload it again.';
        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages([$errorKey => $missingMessage]);
        }
        if (! is_resource($stream)) {
            throw ValidationException::withMessages([$errorKey => $missingMessage]);
        }
        $temporary = tmpfile();
        if (! is_resource($temporary)) {
            fclose($stream);
            throw ValidationException::withMessages([$errorKey => 'Document not clear. Try again.']);
        }
        try {
            $bytes = stream_copy_to_stream($stream, $temporary, 10 * 1024 * 1024 + 1);
            if ($bytes === false || $bytes > 10 * 1024 * 1024) {
                throw ValidationException::withMessages([$errorKey => $missingMessage]);
            }
            fflush($temporary);

            return $callback(stream_get_meta_data($temporary)['uri']);
        } finally {
            fclose($stream);
            fclose($temporary);
        }
    }

    private function extractFieldsFromPath(string $path, string $mime): array
    {
        $hash = $path !== '' && is_file($path) ? hash_file('sha256', $path) : false;
        if ($hash === false) {
            return [];
        }
        try {
            $text = $this->texts[$hash] ??= $this->reader->extract($path, $mime);
        } catch (Throwable) {
            return [];
        }

        return array_intersect_key($this->extractFields($text), self::FIELDS);
    }

    private function mergeExtractedAttributes(array $attributes, array $fields): array
    {
        foreach (['mv_file_no', 'plate_assignment', 'address'] as $field) {
            $candidate = isset($fields[$field][0]) ? trim((string) $fields[$field][0]) : '';
            if ($candidate === '' || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $candidate)) {
                continue;
            }
            $attributes[$field] = $candidate;
        }

        return $attributes;
    }

    public function validateDocument(string $path, string $mime, string $filename, string $type, array $vehicle, string $errorKey): void
    {
        $fields = $this->readDocument($path, $mime, $filename, $type, $vehicle, $errorKey);
        $this->validateMatches($fields, $vehicle, $errorKey);
    }

    private function readDocument(string $path, string $mime, string $filename, string $type, array $vehicle, string $errorKey): array
    {
        return $mime === 'application/pdf'
            ? $this->readPdfDocument($path, $mime, $filename, $type, $vehicle, $errorKey)
            : $this->readImageDocument($path, $mime, $filename, $type, $vehicle, $errorKey);
    }

    /**
     * Dedicated PDF document validation: checks placed character fields against the
     * system values without checking background appearance, logos, colors, or
     * requiring a visual OR/CR template banner (while rejecting opposite-type titles).
     */
    private function readPdfDocument(string $path, string $mime, string $filename, string $type, array $vehicle, string $errorKey): array
    {
        [$vehicle, $plateRequest] = $this->assertSystemVehicleReady($type, $vehicle, $errorKey);
        $text = $this->extractDocumentText($path, $mime, $errorKey);

        $errors = [];
        $otherTitle = $type === 'official_receipt' ? 'CERTIFICATE OF REGISTRATION' : 'OFFICIAL RECEIPT';
        $hasOtherTitle = (bool) preg_match('/^\h*[^a-zA-Z0-9\n]{0,4}'.str_replace(' ', '\h+', $otherTitle).'\b/imu', $text);
        if ($hasOtherTitle) {
            $errors[] = ($type === 'official_receipt' ? 'Official Receipt' : 'Certificate of Registration').' not matched.';
        }

        return $this->validateExtractedDocumentFields($text, $type, $vehicle, $plateRequest, $errorKey, $errors, true);
    }

    /**
     * Untouched image document validation for JPG/JPEG/PNG uploads.
     */
    private function readImageDocument(string $path, string $mime, string $filename, string $type, array $vehicle, string $errorKey): array
    {
        [$vehicle, $plateRequest] = $this->assertSystemVehicleReady($type, $vehicle, $errorKey);
        $text = $this->extractDocumentText($path, $mime, $errorKey);

        $errors = [];
        $title = $type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION';
        $otherTitle = $type === 'official_receipt' ? 'CERTIFICATE OF REGISTRATION' : 'OFFICIAL RECEIPT';
        $hasTitle = fn ($value) => preg_match('/^\\h*'.str_replace(' ', '\\h+', $value).'\\b/imu', $text);
        if (! $hasTitle($title) || $hasTitle($otherTitle)) {
            $errors[] = ($type === 'official_receipt' ? 'Official Receipt' : 'Certificate of Registration').' not matched.';
        }

        return $this->validateExtractedDocumentFields($text, $type, $vehicle, $plateRequest, $errorKey, $errors);
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?array<string, string>}
     */
    private function assertSystemVehicleReady(string $type, array $vehicle, string $errorKey): array
    {
        $vehicle = app(RegistrationDocumentContext::class)->forValues($vehicle);
        $errors = [];
        if (! in_array($type, self::DOCUMENT_TYPES, true)) {
            throw ValidationException::withMessages([$errorKey => 'Document not matched.']);
        }
        $plateRequests = app(RegistrationPlateRequest::class);
        $plateRequest = $plateRequests->forVehicle($vehicle);
        if ($plateRequest !== null && $plateRequests->expected($plateRequest) === '') {
            $errors[] = 'Plate request not clear.';
        }
        $preComparisons = [];
        foreach (self::FIELDS as $field => $label) {
            if (in_array($field, self::OPTIONAL_SYSTEM_FIELDS, true) || ($field === 'plate_assignment' && $plateRequest !== null)) {
                continue;
            }
            $value = trim((string) ($vehicle[$field] ?? ''));
            if ($value === '' || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)) {
                $errors[] = $this->fieldError($field);
                if (in_array($field, ['customer', 'engine_no', 'chassis_no'], true)) {
                    $preComparisons[$field] = [
                        'field' => $field,
                        'label' => $label,
                        'current' => $value !== '' ? $value : 'Not provided',
                        'proposed' => 'Document not checked (missing system '.strtolower($label).')',
                        'document_type' => $type,
                    ];
                }
            }
        }
        $name = trim((string) ($vehicle['customer'] ?? ''));
        if ($name !== mb_strtoupper($name, 'UTF-8')) {
            $errors[] = $this->fieldError('customer');
            $preComparisons['customer'] = [
                'field' => 'customer',
                'label' => self::FIELDS['customer'],
                'current' => $name,
                'proposed' => 'Document not checked (system customer name must be uppercase)',
                'document_type' => $type,
            ];
        }
        // The uploaded file's name is no longer validated; only the document contents are read.
        if ($errors) {
            $uniqueErrors = array_values(array_unique($errors));
            if ($preComparisons !== []) {
                throw new RegistrationValidationFailed([$errorKey => $uniqueErrors], array_values($preComparisons));
            }

            throw ValidationException::withMessages([$errorKey => $uniqueErrors]);
        }

        return [$vehicle, $plateRequest];
    }

    private function extractDocumentText(string $path, string $mime, string $errorKey): string
    {
        try {
            // Cache text only; every request compares current details and both documents again.
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new \RuntimeException('Document not clear.');
            }

            return $this->texts[$hash] ??= $this->reader->extract($path, $mime);
        } catch (Throwable $exception) {
            if (! $exception instanceof \RuntimeException) {
                report($exception);
            }

            throw ValidationException::withMessages([$errorKey => $exception instanceof \RuntimeException
                ? $exception->getMessage() : 'Document not clear.']);
        }
    }

    private function validateExtractedDocumentFields(
        string $text,
        string $type,
        array $vehicle,
        ?array $plateRequest,
        string $errorKey,
        array $errors,
        bool $strictPdfPlateCharacters = false,
    ): array {
        $plateRequests = app(RegistrationPlateRequest::class);
        $extracted = $this->extractFields($text);
        $fields = array_intersect_key($extracted, self::FIELDS);
        $backupVin = $this->extractReadableVin($extracted);
        if ($backupVin !== null) {
            $fields['_vin'] = [$backupVin];
        }
        $failedFields = [];
        foreach (self::FIELDS as $field => $label) {
            $candidates = $fields[$field] ?? [];
            // Some ORs omit engine/chassis, and some layouts omit color. An
            // explicitly printed but blank label must fail just like on a CR.
            if ($candidates === [] && ! array_key_exists($field, $fields)
                && ($field === 'color' || ($type === 'official_receipt' && in_array($field, ['engine_no', 'chassis_no'], true)))) {
                continue;
            }
            if ($candidates === []) {
                if ($field === 'chassis_no' && $backupVin !== null
                    && $this->matches('chassis_no', (string) ($vehicle['chassis_no'] ?? ''), $backupVin)) {
                    $fields['chassis_no'] = [$backupVin];

                    continue;
                }
                $errors[] = $this->fieldError($field);
                $failedFields[$field] = true;

                continue;
            }
            foreach ($candidates as $actual) {
                if (trim($actual) === ''
                    || ($field === 'customer' && $actual !== mb_strtoupper($actual, 'UTF-8'))
                    || ($strictPdfPlateCharacters && $field === 'plate_assignment' && ! $this->isReadablePlateValue($actual))
                    || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', trim($actual))
                    || ! ($field === 'plate_assignment' && $plateRequest !== null
                        ? $plateRequests->matchesFull($candidates[0], $actual)
                        : $this->matches($field, $candidates[0], $actual))
                    || (in_array($field, self::OPTIONAL_SYSTEM_FIELDS, true) && mb_strlen($actual) > ($field === 'address' ? 1000 : 255))) {
                    if ($field === 'chassis_no' && $backupVin !== null
                        && $this->matches('chassis_no', (string) ($vehicle['chassis_no'] ?? ''), $backupVin)) {
                        $fields['chassis_no'] = [$backupVin];
                        break;
                    }
                    $errors[] = $this->fieldError($field);
                    $failedFields[$field] = true;
                    break;
                }
            }
        }
        if ($errors) {
            $comparisons = $this->comparisonsForFailedDocument($fields, $failedFields, $vehicle, $type, $plateRequest);
            $uniqueErrors = array_values(array_unique($errors));
            if ($comparisons !== []) {
                throw new RegistrationValidationFailed([$errorKey => $uniqueErrors], $comparisons);
            }

            throw ValidationException::withMessages([$errorKey => $uniqueErrors]);
        }

        return $fields;
    }

    /**
     * Build read-only System vs OR/CR comparison rows when a document fails structural validation.
     *
     * @param  array<string, list<string>>  $fields
     * @param  array<string, bool>  $failedFields
     * @return list<array<string, string>>
     */
    private function comparisonsForFailedDocument(
        array $fields,
        array $failedFields,
        array $vehicle,
        string $type,
        ?array $plateRequest,
    ): array {
        $comparisons = [];
        $plateRequests = app(RegistrationPlateRequest::class);
        foreach (['customer', 'engine_no', 'chassis_no', 'plate_assignment', 'color'] as $field) {
            if ($field === 'plate_assignment' && $plateRequest === null) {
                continue;
            }
            $candidates = array_values(array_filter(
                array_map(static fn (mixed $value): string => trim((string) $value), $fields[$field] ?? []),
                static fn (string $value): bool => $value !== ''
            ));
            $failed = isset($failedFields[$field]);

            if ($field === 'plate_assignment' && $plateRequest !== null) {
                $actual = $candidates !== [] ? implode(' / ', $candidates) : 'Not found on document';
                if (! $failed && ($candidates === [] || $plateRequests->matches($plateRequest, $candidates[0]))) {
                    continue;
                }
                $comparisons[] = [
                    'field' => $field,
                    'label' => $plateRequest['type'] === 'special' ? 'Special plate request' : 'Plate ending request',
                    'current' => $plateRequests->expected($plateRequest),
                    'proposed' => $actual,
                    'document_type' => $type,
                    'comparison' => 'plate_request',
                ];

                continue;
            }

            $current = trim((string) ($vehicle[$field] ?? ''));
            if (! $failed) {
                if ($candidates === []
                    || $this->matches($field, $current, $candidates[0])
                    || ($field === 'chassis_no' && $this->backupVinMatches($fields, $current))) {
                    continue;
                }
            }

            $comparisons[] = [
                'field' => $field,
                'label' => self::FIELDS[$field],
                'current' => $current !== '' ? $current : 'Not provided',
                'proposed' => $candidates !== [] ? implode(' / ', $candidates) : 'Not found on document',
                'document_type' => $type,
            ];
        }

        return $comparisons;
    }

    private function validateMatches(array $fields, array $vehicle, string $errorKey): void
    {
        $vehicle = app(RegistrationDocumentContext::class)->forValues($vehicle);
        $errors = [];
        $comparisons = [];
        $docType = in_array($errorKey, self::DOCUMENT_TYPES, true)
            ? $errorKey
            : (str_ends_with($errorKey, '.official_receipt')
                ? 'official_receipt'
                : (str_ends_with($errorKey, '.certificate_of_registration') ? 'certificate_of_registration' : ''));
        $plateRequests = app(RegistrationPlateRequest::class);
        $plateRequest = $plateRequests->forVehicle($vehicle);
        foreach ($fields as $field => $candidates) {
            if (! array_key_exists($field, self::FIELDS) || in_array($field, ['mv_file_no', 'address'], true)) {
                continue;
            }
            if ($field === 'plate_assignment') {
                if ($plateRequest !== null && ! $plateRequests->matches($plateRequest, $candidates[0])) {
                    $errors[] = $this->fieldError($field);
                    if ($docType !== '') {
                        $comparisons[] = [
                            'field' => $field,
                            'label' => $plateRequest['type'] === 'special' ? 'Special plate request' : 'Plate ending request',
                            'current' => $plateRequests->expected($plateRequest),
                            'proposed' => $candidates[0],
                            'document_type' => $docType,
                            'comparison' => 'plate_request',
                        ];
                    }
                }

                continue;
            }
            $current = (string) ($vehicle[$field] ?? '');
            if (! $this->matches($field, $current, $candidates[0])
                && ! ($field === 'chassis_no' && $this->backupVinMatches($fields, $current))) {
                $errors[] = $this->fieldError($field);
                if ($docType !== '') {
                    $comparisons[] = [
                        'field' => $field,
                        'label' => self::FIELDS[$field],
                        'current' => $current !== '' ? $current : 'Not provided',
                        'proposed' => $candidates[0],
                        'document_type' => $docType,
                    ];
                }
            }
        }
        if ($errors) {
            $uniqueErrors = array_values(array_unique($errors));
            if ($comparisons !== []) {
                throw new RegistrationValidationFailed([$errorKey => $uniqueErrors], $comparisons);
            }

            throw ValidationException::withMessages([$errorKey => $uniqueErrors]);
        }
    }

    private function isReadablePlateValue(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }

        // Valid LTO/conduction plate values use uppercase ASCII alphanumerics, spaces, or hyphens.
        // Reject garbled/scribbled values containing symbols or mixed-case OCR artifacts (e.g. `GNV 64%b».`).
        return (bool) preg_match('/\A[A-Z0-9][A-Z0-9\h-]{2,24}\z/', $trimmed)
            && (bool) preg_match('/[0-9]/', $trimmed);
    }

    private function fieldError(string $field): string
    {
        return match ($field) {
            'mv_file_no' => 'MV file no. not clear.',
            'plate_assignment' => 'Plate no. not clear.',
            default => self::FIELDS[$field].' not matched.',
        };
    }

    /**
     * Extract a consistent, non-placeholder VIN from the parsed document fields
     * to serve as a backup when CHASSIS NO. mismatches due to OCR or formatting.
     *
     * @param  array<string, list<string>>  $extracted
     */
    private function extractReadableVin(array $extracted): ?string
    {
        $candidates = array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), $extracted['vin'] ?? []),
            static fn (string $value): bool => $value !== ''
                && ! preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)
        ));
        if ($candidates === []) {
            return null;
        }
        foreach ($candidates as $candidate) {
            if (! $this->matches('chassis_no', $candidates[0], $candidate)) {
                return null;
            }
        }

        return $candidates[0];
    }

    /**
     * Check whether the uploaded document's VIN matches the system chassis number.
     *
     * @param  array<string, list<string>>  $fields
     */
    private function backupVinMatches(array $fields, string $expectedChassis): bool
    {
        $vin = isset($fields['_vin'][0]) ? trim((string) $fields['_vin'][0]) : '';
        if ($vin === '' || trim($expectedChassis) === '') {
            return false;
        }

        return $this->matches('chassis_no', $expectedChassis, $vin);
    }

    /** Extract labelled fields, including the multi-column identifier table on an LTO CR. */
    public function extractFields(string $text): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r", "\t", "\xc2\xa0"], ["\n", "\n", '    ', ' '], $text));
        $fields = [];
        foreach ($lines as $index => $line) {
            $labels = $this->labelsOnLine($line);
            if ($labels === []) {
                continue;
            }
            $cells = $this->cells($line);
            foreach ($labels as $position => $label) {
                $field = $label['field'];
                $fields[$field] ??= [];
                $end = $labels[$position + 1]['offset'] ?? strlen($line);
                $inline = substr($line, $label['offset'] + $label['length'], $end - $label['offset'] - $label['length']);
                // Keep unrelated table headings (VIN, VEHICLE TYPE, etc.) out of this field.
                foreach (in_array($field, ['customer', 'address', 'plate_assignment'], true) ? [] : $cells as $cellIndex => $cell) {
                    if (preg_match('/^'.self::LABELS[$field].'\\b(.*)$/iu', $cell, $cellMatch)
                        && count($this->labelsOnLine($cell)) === 1) {
                        $inline = $cellMatch[1];
                        if (trim($inline, " :,.;|\t") === ''
                            && preg_match('/[:;]\h*$/u', $cell)
                            && isset($cells[$cellIndex + 1])) {
                            $nextCell = $cells[$cellIndex + 1];
                            if ($this->labelsOnLine($nextCell) === []
                                && ! $this->isAddressBoundary($nextCell)
                                && ! preg_match('/^(?:COST\h+OF|MVUC|TRANSFER\h+FEE|LEGAL\h+RESEARCH|PHP\b)/iu', $nextCell)) {
                                $inline = $nextCell;
                            }
                        }
                        break;
                    }
                }
                $rawInline = $inline;
                $inline = trim(preg_replace('/^\s*\([^)]*\)/u', '', trim($inline, " :,.;|\t")) ?? '', " :,.;|\t");
                $clearedQrHintInline = false;
                // On scanned Official Receipts (both PDF and image), right-column QR-code OCR noise can
                // appear inline after a parenthetical form hint (e.g. `(Last Name, ...)       "` or
                // `(No. Street, ...)       a A be :`). Fall through to the real value on the next line.
                if (in_array($field, ['customer', 'address'], true)
                    && preg_match('/^\h*\([^)]*\)[ ]{4,}/u', $rawInline)) {
                    $inline = '';
                    $clearedQrHintInline = true;
                }
                if ($field === 'customer' && $inline !== '' && ! preg_match('/\p{L}/u', $inline)) {
                    $inline = '';
                }
                if ($field === 'address' && $inline !== '' && ! preg_match('/[\p{L}\p{N}]/u', $inline)) {
                    $inline = '';
                }
                if ($inline !== '') {
                    // A receipt's right-hand payment column must not become part of its plate.
                    $value = in_array($field, ['customer', 'address'], true)
                        ? $this->stripTrailingQrNoise($inline, $field)
                        : $this->cells($inline)[0];
                    if ($field === 'plate_assignment') {
                        $plateCells = $this->cells($inline);
                        if (count($plateCells) > 1 && preg_match('/^\p{L}+$/u', $plateCells[0]) && preg_match('/^[0-9]+$/D', $plateCells[1])) {
                            $value = $plateCells[0].' '.$plateCells[1];
                        }
                    }
                    if ($field === 'color' && count($labels) === 1) {
                        // Colors can wrap over two lines before YEAR MODEL on an OR.
                        for ($next = $index + 1; $next < min(count($lines), $index + 3); $next++) {
                            $continuation = trim($lines[$next]);
                            if ($continuation === '' || $this->isAddressBoundary($continuation)
                                || ! preg_match('/^[\p{L}][\p{L}\h\/-]*$/u', $continuation)
                                || count($this->cells($continuation)) > 1) {
                                break;
                            }
                            $normalizedValue = implode(' ', $this->words($value));
                            $normalizedContinuation = implode(' ', $this->words($continuation));
                            if ($normalizedContinuation === '' || str_contains($normalizedValue, $normalizedContinuation)) {
                                break;
                            }
                            $value .= ' '.$continuation;
                        }
                    }
                    if ($field === 'address') {
                        $continuations = 0;
                        for ($next = $index + 1; $next < min(count($lines), $index + 8); $next++) {
                            $continuation = trim($lines[$next], " |\t");
                            if ($continuation === '') {
                                continue;
                            }
                            if ($this->isAddressBoundary($continuation)) {
                                break;
                            }
                            $continuation = $this->stripTrailingQrNoise($continuation, 'address');
                            $value .= ' '.$continuation;
                            if (++$continuations >= 3) {
                                break;
                            }
                        }
                    }
                    $fields[$field][] = $value;

                    continue;
                }
                // In a CR table, each heading has a corresponding cell in the next row.
                if (! $clearedQrHintInline && count($cells) > 1) {
                    $column = null;
                    foreach ($cells as $cellIndex => $cell) {
                        if (preg_match('/\\b'.self::LABELS[$field].'\\b/iu', $cell)) {
                            $column = $cellIndex;
                            break;
                        }
                    }
                    for ($next = $index + 1; $next < min(count($lines), $index + 5); $next++) {
                        if (trim($lines[$next]) === '') {
                            continue;
                        }
                        $values = $this->cells($lines[$next]);
                        // Multiple spaces inside a plate must not shift the engine/chassis columns.
                        if (count($values) > count($cells)
                            && in_array('plate_assignment', array_column($labels, 'field'), true)
                            && array_intersect(['engine_no', 'chassis_no'], array_column($labels, 'field')) !== []) {
                            foreach ($cells as $plateColumn => $heading) {
                                if (preg_match('/\b'.self::LABELS['plate_assignment'].'\b/iu', $heading)) {
                                    $plateCellCount = count($values) - count($cells) + 1;
                                    array_splice($values, $plateColumn, $plateCellCount,
                                        [implode(' ', array_slice($values, $plateColumn, $plateCellCount))]);
                                    break;
                                }
                            }
                        }
                        if ($column !== null && isset($values[$column]) && $this->labelsOnLine($lines[$next]) === []) {
                            $cellValue = $values[$column];
                            // A 2-line CR color cell may wrap its second line onto the line below the main row.
                            if ($field === 'color' && isset($lines[$next + 1])) {
                                $nextLine = trim($lines[$next + 1], " |\t");
                                $continuationCells = $this->cells($nextLine);
                                if ($nextLine !== ''
                                    && ! $this->isAddressBoundary($nextLine)
                                    && count($continuationCells) === 1
                                    && preg_match('/^[\p{L}][\p{L}0-9\h\/,&().-]*$/u', $continuationCells[0])) {
                                    $cellValue .= ' '.$continuationCells[0];
                                }
                            }
                            $fields[$field][] = $cellValue;
                        } elseif ($field === 'color'
                            && $column !== null
                            && $column > 0
                            && count($values) === 1
                            && $this->labelsOnLine($lines[$next]) === []
                            && ! $this->isAddressBoundary(trim($lines[$next], " |\t"))) {
                            // A 2-line CR color cell starts higher than vertically centered neighbor cells,
                            // so OCR often puts line 1 alone above the row containing line 2 in COLOR's column.
                            for ($next2 = $next + 1; $next2 < min(count($lines), $next + 3); $next2++) {
                                if (trim($lines[$next2]) === '') {
                                    continue;
                                }
                                $secondRowValues = $this->cells($lines[$next2]);
                                if (isset($secondRowValues[$column]) && $this->labelsOnLine($lines[$next2]) === []) {
                                    $fields[$field][] = $values[0].' '.$secondRowValues[$column];
                                }
                                break;
                            }
                        }
                        break;
                    }

                    continue;
                }
                $valueLines = [];
                for ($next = $index + 1; $next < min(count($lines), $index + 8); $next++) {
                    $value = trim($lines[$next], " |\t");
                    if ($value === '') {
                        if ($valueLines !== [] && $field !== 'address') {
                            break;
                        }

                        continue;
                    }
                    if ($this->isAddressBoundary($value)) {
                        break;
                    }
                    // Skip stray QR-code or underline punctuation noise (e.g. `"` or `21+`)
                    // above the actual customer name on scanned Official Receipts.
                    if ($field === 'customer' && ! preg_match('/\p{L}/u', $value)) {
                        continue;
                    }
                    $value = $this->stripTrailingQrNoise($value, $field);
                    $valueLines[] = in_array($field, ['customer', 'address', 'plate_assignment'], true) ? $value : $this->cells($value)[0];
                    if ($field !== 'address' || count($valueLines) >= 4) {
                        break;
                    }
                }
                if ($valueLines !== []) {
                    $fields[$field][] = implode(' ', $valueLines);
                } elseif ($field === 'plate_assignment') {
                    // A second empty plate label must not be hidden by an earlier readable value.
                    $fields[$field][] = '';
                }
            }
        }

        if (isset($fields['address'])) {
            $fields['address'] = array_map($this->cleanAddress(...), $fields['address']);
        }

        return array_map(fn ($values) => array_values(array_unique($values)), $fields);
    }

    private function labelsOnLine(string $line): array
    {
        // Form hints such as "(Last Name, First Name Middle Name)" are not fields.
        $line = preg_replace_callback('/\([^)]*\)/u', fn ($match) => str_repeat(' ', strlen($match[0])), $line) ?? $line;
        $labels = [];
        foreach (self::LABELS as $field => $pattern) {
            if (preg_match_all('/\\b'.$pattern.'\\b/iu', $line, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$value, $offset]) {
                    if (in_array($field, ['model', 'color'], true)) {
                        $before = substr($line, 0, $offset);
                        $after = substr($line, $offset + strlen($value));
                        // Avoid interpreting MODEL HOMES in an address or YEAR
                        // MODEL as the vehicle's model. Accept labelled values
                        // and real table headings/cells only.
                        if (! preg_match('/(?:^\\h*|[ ]{2,}|\\|\\h*)$/u', $before)
                            || ! preg_match('/^(?:\\h*[:;.,]|[ ]{2,}|\\h*\\||\\h*$)/u', $after)) {
                            continue;
                        }
                    } elseif ($field === 'vin') {
                        $before = substr($line, 0, $offset);
                        $after = substr($line, $offset + strlen($value));
                        // Accept VIN table headings/cells and labelled VIN values without
                        // matching VIN inside addresses or hyphenated identifier values (e.g. VIN-001).
                        if (! preg_match('/(?:^\\h*|[ ]{2,}|\\|\\h*)$/u', $before)
                            || ! preg_match('/^(?:\\h*[:;.,]|[ ]{2,}|\\h*\\||\\h*$|\\h+(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9-]{8,24}\\b)/u', $after)) {
                            continue;
                        }
                    }
                    $labels[] = ['field' => $field, 'offset' => $offset, 'length' => strlen($value)];
                }
            }
        }
        usort($labels, fn ($a, $b) => $a['offset'] <=> $b['offset']);

        return $labels;
    }

    private function isAddressBoundary(string $line): bool
    {
        if ($this->labelsOnLine($line) !== []) {
            return true;
        }

        // Other printed registration fields are not wrapped address lines.
        // In particular, a second ADDRESS field must not absorb MAKE/BRAND,
        // SERIES/MODEL or COLOR when the PDF has no blank lines between fields.
        if (preg_match('/^\h*(?:TIN\b|LTO\h+CLIENT\b|ENCUMBERED\b|PAYMENT\h+DETAILS\b|DETAILS\h+OF\b|REMARKS\b|CLASSIFICATION\b)/iu', $line)) {
            return true;
        }

        return (bool) preg_match('/^\h*(?:MAKE(?:\h*\/\h*BRAND)?|BRAND|SERIES(?:\h*\/\h*MODEL)?|MODEL|COLOU?R|BRANCH|VEHICLE\h+(?:TYPE|CATEGORY|MODEL|COLOR)|PASSENGER\h+CAPACITY|BODY\h+TYPE|YEAR\h+(?:MODEL|REBUILT)|(?:TYPE\h+OF\h+)?FUEL(?:\h+TYPE)?|AIRCON\h+TYPE|(?:GROSS|NET)\h+WEIGHT|PISTON\h+DISPLACEMENT|MAX\h+POWER|VIN)\h*(?:\([^)]*\)\h*)?(?:[:;]|$)/iu', $line);
    }

    /**
     * Strip right-column QR-code OCR noise separated by a wide horizontal gap from
     * a customer name or address line, while preserving genuine uppercase name tokens
     * (including whited-out middle names such as `ROJAS,               LAGANG`) and
     * postal codes so validation remains strictly enforced.
     */
    private function stripTrailingQrNoise(string $value, string $field): string
    {
        if (! in_array($field, ['customer', 'address'], true)) {
            return $value;
        }

        $strippedAny = false;
        while (preg_match('/^(.*\p{L}.*)[ ]{6,}(\S.*)$/u', $value, $match)) {
            $left = rtrim($match[1]);
            $trailing = trim($match[2]);
            $tokens = preg_split('/\s+/u', $trailing, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($tokens === []) {
                $value = $left;
                $strippedAny = true;

                continue;
            }
            if (! $strippedAny && $field === 'customer' && count($tokens) === 1 && preg_match('/^[A-Z]\.?$/D', $tokens[0])) {
                break;
            }
            $hasRealWord = false;
            foreach ($tokens as $token) {
                if (preg_match('/^[A-Z]{2,}[,.]?$/u', $token)
                    || preg_match('/^[\p{L}]{4,}[,.]?$/u', $token)
                    || ($field === 'address' && preg_match('/^[0-9]{4}[,.]?$/D', $token))) {
                    $hasRealWord = true;
                    break;
                }
            }
            if ($hasRealWord) {
                break;
            }

            $value = $left;
            $strippedAny = true;
        }

        return $value;
    }

    private function cells(string $line): array
    {
        return preg_split('/[ ]{2,}|\s*\|\s*/u', trim($line, " |\t"), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function matches(string $field, string $expected, string $actual): bool
    {
        if ($field === 'customer') {
            $expectedTokens = $this->words($expected);
            $actualTokens = $this->words($actual);
            sort($expectedTokens);
            sort($actualTokens);

            return $expectedTokens === $actualTokens;
        }
        if ($field === 'address') {
            return $this->address($expected) === $this->address($actual);
        }
        $normalize = fn ($value) => preg_replace('/[\s-]+/u', '', mb_strtoupper(trim($value), 'UTF-8'));
        $normalizedExpected = $normalize($expected);
        $normalizedActual = $normalize($actual);

        // Digital PDFs can lose one repeated zero when their text is rebuilt
        // from positioned glyphs (for example ENGINE001 -> ENGINE01). Treat
        // that narrow OCR/PDF extraction artifact as equivalent only for the
        // engine/chassis identifiers and only when every non-zero character
        // still matches.
        if (in_array($field, ['engine_no', 'chassis_no'], true)
            && abs(strlen($normalizedExpected) - strlen($normalizedActual)) === 1
            && str_replace('0', '', $normalizedExpected) === str_replace('0', '', $normalizedActual)) {
            return true;
        }

        return $normalizedExpected === $normalizedActual;
    }

    private function words(string $value): array
    {
        $value = strtoupper(Str::ascii($value));
        $value = preg_replace('/(?<=[A-Z])(?=[0-9])|(?<=[0-9])(?=[A-Z])/', ' ', $value);

        return preg_split('/[^A-Z0-9]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function address(string $value): array
    {
        $value = $this->cleanAddress($value);
        $tokens = array_map(fn ($word) => match ($word) {
            'STREET' => 'ST', 'SUBDIVISION' => 'SUBD', 'BARANGAY' => 'BRGY', 'NUMBER' => 'NO',
            default => $word,
        }, $this->words($value));
        foreach ($tokens as $index => $word) {
            // Receipts abbreviate Block as Blk; the narrow lowercase l can OCR as i.
            // Restrict block/lot abbreviations to an immediately following number.
            if (isset($tokens[$index + 1]) && ctype_digit($tokens[$index + 1])) {
                if (in_array($word, ['BLOCK', 'BLK', 'B', 'BIK'], true)) {
                    $tokens[$index] = 'BLK';
                }
                if ($word === 'L') {
                    $tokens[$index] = 'LOT';
                }
            }
        }
        preg_match_all('/,\h*([0-9]{4})\h*(?=,|$)/u', $value, $commaPostcodes);
        $postcodes = [];
        $postcodeIndexes = [];
        foreach ($tokens as $index => $word) {
            // Preserve house/unit numbers. A postcode follows the city or has its
            // own comma-delimited segment after at least two locality words.
            if (preg_match('/^[0-9]{4}$/D', $word) && $index >= 2
                && ! in_array($tokens[$index - 1] ?? '', ['NO', 'BLK', 'LOT', 'UNIT', 'HOUSE', 'ROOM', 'RM'], true)
                && (in_array('CITY', array_slice($tokens, 0, $index), true) || in_array($word, $commaPostcodes[1], true))) {
                $postcodes[] = $word;
                $postcodeIndexes[] = $index;
            }
        }
        // The sample OR prints the postcode before province; the CR prints it last.
        // Preserve all other token order so different house/street numbers cannot pass.
        if (count($postcodes) === 1) {
            unset($tokens[$postcodeIndexes[0]]);
            $tokens = array_values($tokens);
        }

        return [$tokens, $postcodes];
    }

    /** Ignore empty comma-delimited address slots; preserve house numbers and street hyphens. */
    public function cleanAddress(string $value): string
    {
        $parts = array_map('trim', explode(',', $value));

        return implode(', ', array_filter($parts, fn ($part) => ! preg_match('/^[\s\p{Pd}._]*$/u', $part)));
    }
}
