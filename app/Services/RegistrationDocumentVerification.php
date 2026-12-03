<?php

namespace App\Services;

use App\Exceptions\RegistrationOverrideRequired;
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
        'address' => "(?:OWNER['’]?S\\s+ADDRESS|REGISTERED\\s+ADDRESS|CUSTOMER\\s+ADDRESS|ADDRESS)",
        'engine_no' => '(?:ENGINE\\s*(?:NO\\.?|NUMBER))',
        'chassis_no' => '(?:CHASS?IS\\s*(?:NO\\.?|NUMBER))',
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
        if ($mismatches && ! $mismatchAcknowledged) {
            $acceptance = app(RegistrationDocumentAcceptance::class);
            $errors = [];
            $unacknowledgedMismatches = [];
            foreach ($mismatches as $mismatch) {
                $docType = $mismatch['document_type'];
                // If this mismatch belongs to a stored document that was already accepted, do not fail the upload
                $isStoredDoc = ! isset($files[$docType]);
                $storedDoc = $isStoredDoc ? collect($storedDocuments)->firstWhere('document_type', $docType) : null;
                if ($storedDoc && $acceptance->isStoredAcknowledged($storedDoc, $vehicle)) {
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
        $documents = [];
        foreach ($sources as $type => $source) {
            try {
                $documents[$type] = $source instanceof UploadedFile
                    ? $this->readDocument($source->getPathname(), (string) $source->getMimeType(), $source->getClientOriginalName(), $type, $vehicle, $prefix.$type)
                    : $this->readStoredDocument($source, $vehicle, $prefix.$type);
            } catch (ValidationException $exception) {
                $errors = array_merge($errors, $exception->errors());
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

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

    public function validateStoredDocument(VehicleRegistrationDocument|ImportedRegistrationDocument $document, array $vehicle): void
    {
        $fields = $this->readStoredDocument($document, $vehicle, $document->document_type);
        $this->validateMatches($fields, $vehicle, $document->document_type);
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
        foreach (self::FIELDS as $field => $label) {
            if (in_array($field, self::OPTIONAL_SYSTEM_FIELDS, true) || ($field === 'plate_assignment' && $plateRequest !== null)) {
                continue;
            }
            $value = trim((string) ($vehicle[$field] ?? ''));
            if ($value === '' || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)) {
                $errors[] = $this->fieldError($field);
            }
        }
        $name = trim((string) ($vehicle['customer'] ?? ''));
        if ($name !== mb_strtoupper($name, 'UTF-8')) {
            $errors[] = $this->fieldError('customer');
        }
        $suffix = $type === 'official_receipt' ? 'OR' : 'CR';
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        if ($stem !== mb_strtoupper($stem, 'UTF-8') || ! in_array($stem, [$name, $name.' '.$suffix], true)) {
            $errors[] = 'Filename not matched.';
        }
        if ($errors) {
            throw ValidationException::withMessages([$errorKey => array_values(array_unique($errors))]);
        }

        try {
            // Cache text only; every request compares current details and both documents again.
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new \RuntimeException('Document not clear.');
            }
            $text = $this->texts[$hash] ??= $this->reader->extract($path, $mime);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([$errorKey => $exception instanceof \RuntimeException
                ? $exception->getMessage() : 'Document not clear.']);
        }

        $title = $type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION';
        $otherTitle = $type === 'official_receipt' ? 'CERTIFICATE OF REGISTRATION' : 'OFFICIAL RECEIPT';
        $hasTitle = fn ($value) => preg_match('/^\\h*'.str_replace(' ', '\\h+', $value).'\\b/imu', $text);
        if (! $hasTitle($title) || $hasTitle($otherTitle)) {
            $errors[] = ($type === 'official_receipt' ? 'Official Receipt' : 'Certificate of Registration').' not matched.';
        }
        $fields = array_intersect_key($this->extractFields($text), self::FIELDS);
        foreach (self::FIELDS as $field => $label) {
            $candidates = $fields[$field] ?? [];
            // Some ORs omit engine/chassis, and some layouts omit color. An
            // explicitly printed but blank label must fail just like on a CR.
            if ($candidates === [] && ! array_key_exists($field, $fields)
                && ($field === 'color' || ($type === 'official_receipt' && in_array($field, ['engine_no', 'chassis_no'], true)))) {
                continue;
            }
            if ($candidates === []) {
                $errors[] = $this->fieldError($field);

                continue;
            }
            foreach ($candidates as $actual) {
                if (trim($actual) === ''
                    || ($field === 'customer' && $actual !== mb_strtoupper($actual, 'UTF-8'))
                    || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', trim($actual))
                    || ! ($field === 'plate_assignment' && $plateRequest !== null
                        ? $plateRequests->matchesFull($candidates[0], $actual)
                        : $this->matches($field, $candidates[0], $actual))
                    || (in_array($field, self::OPTIONAL_SYSTEM_FIELDS, true) && mb_strlen($actual) > ($field === 'address' ? 1000 : 255))) {
                    $errors[] = $this->fieldError($field);
                    break;
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages([$errorKey => array_values(array_unique($errors))]);
        }

        return $fields;
    }

    private function validateMatches(array $fields, array $vehicle, string $errorKey): void
    {
        $vehicle = app(RegistrationDocumentContext::class)->forValues($vehicle);
        $errors = [];
        $plateRequests = app(RegistrationPlateRequest::class);
        $plateRequest = $plateRequests->forVehicle($vehicle);
        foreach ($fields as $field => $candidates) {
            if (in_array($field, ['mv_file_no', 'address'], true)) {
                continue;
            }
            if ($field === 'plate_assignment') {
                if ($plateRequest !== null && ! $plateRequests->matches($plateRequest, $candidates[0])) {
                    $errors[] = $this->fieldError($field);
                }

                continue;
            }
            if (! $this->matches($field, (string) ($vehicle[$field] ?? ''), $candidates[0])) {
                $errors[] = $this->fieldError($field);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages([$errorKey => array_values(array_unique($errors))]);
        }
    }

    private function fieldError(string $field): string
    {
        return match ($field) {
            'mv_file_no' => 'MV file no. not clear.',
            'plate_assignment' => 'Plate no. not clear.',
            default => self::FIELDS[$field].' not matched.',
        };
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
                foreach (in_array($field, ['customer', 'address', 'plate_assignment'], true) ? [] : $cells as $cell) {
                    if (preg_match('/^'.self::LABELS[$field].'\\b(.*)$/iu', $cell, $cellMatch)
                        && count($this->labelsOnLine($cell)) === 1) {
                        $inline = $cellMatch[1];
                        break;
                    }
                }
                $inline = trim(preg_replace('/^\s*\([^)]*\)/u', '', trim($inline, " :,.;|\t")) ?? '', " :,.;|\t");
                if ($inline !== '') {
                    // A receipt's right-hand payment column must not become part of its plate.
                    $value = in_array($field, ['customer', 'address'], true) ? $inline : $this->cells($inline)[0];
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
                if (count($cells) > 1) {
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
                            $fields[$field][] = $values[$column];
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
                            || ! preg_match('/^(?:\\h*[:.,]|[ ]{2,}|\\h*\\||\\h*$)/u', $after)) {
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

        return (bool) preg_match('/^\h*(?:MAKE(?:\h*\/\h*BRAND)?|BRAND|SERIES(?:\h*\/\h*MODEL)?|MODEL|COLOU?R|BRANCH|VEHICLE\h+(?:TYPE|CATEGORY|MODEL|COLOR)|PASSENGER\h+CAPACITY|BODY\h+TYPE|YEAR\h+(?:MODEL|REBUILT)|(?:TYPE\h+OF\h+)?FUEL(?:\h+TYPE)?|AIRCON\h+TYPE|(?:GROSS|NET)\h+WEIGHT|PISTON\h+DISPLACEMENT|MAX\h+POWER|VIN)\h*(?:\([^)]*\)\h*)?(?::|$)/iu', $line);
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

        return $normalize($expected) === $normalize($actual);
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
