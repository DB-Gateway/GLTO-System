<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\ManualVehicleDocument;
use App\Support\VehicleFields;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManualVehicleEntry
{
    public const SESSION_KEY = 'lto.manual_source';

    public const DOCUMENT_LABELS = ['official_receipt' => 'Official Receipt (OR)', 'certificate_of_registration' => 'Certificate of Registration (CR)'];

    public function __construct(private readonly RegistrationDocumentText $reader, private readonly RegistrationDocumentVerification $parser) {}

    public function stage(Request $request): array
    {
        $rules = ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'];
        $request->validate(['official_receipt' => $rules, 'certificate_of_registration' => $rules]);
        $documents = [];
        $texts = [];
        foreach (self::DOCUMENT_LABELS as $type => $label) {
            $file = $request->file($type);
            try {
                $texts[$type] = $this->reader->extract($file->getPathname(), (string) $file->getMimeType());
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages([$type => "The {$label} could not be read. Upload a clearer document and try again."]);
            }
        }
        $values = $this->matchingValues($texts);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $token = (string) Str::uuid();
        try {
            foreach (self::DOCUMENT_LABELS as $type => $label) {
                $file = $request->file($type);
                $path = $file->storeAs('manual-drafts/'.$request->user()->id, $token.'-'.$type.'.'.$file->extension(), $disk);
                if (! is_string($path)) {
                    throw new \RuntimeException('The document could not be saved.');
                }
                $documents[$type] = ['disk' => $disk, 'path' => $path,
                    'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
                    'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id];
                app(EmergencyUploadBackup::class)->capture($file, 'manual-drafts', $disk, $path);
            }
        } catch (Throwable $exception) {
            foreach ($documents as $document) {
                Storage::disk($document['disk'])->delete($document['path']);
            }
            report($exception);
            throw ValidationException::withMessages(['official_receipt' => 'The documents could not be saved. Upload them again.']);
        }
        $previous = $request->session()->get(self::SESSION_KEY);
        $source = ['token' => $token, 'documents' => $documents, 'pair_verified' => true,
            'uploaded_by' => $request->user()->id, 'extracted_values' => $values,
            'expires_at' => now()->addHours(4)->timestamp];
        $request->session()->put(self::SESSION_KEY, $source);
        if (is_array($previous)) {
            foreach ($previous['documents'] ?? (isset($previous['path']) ? [$previous] : []) as $document) {
                Storage::disk($document['disk'])->delete($document['path']);
            }
        }

        return ['source' => $source, 'values' => $values, 'warning' => null];
    }

    /** Require the same owner and a shared vehicle identifier; compare every shared identity field. */
    public function matchingValues(array $texts): array
    {
        $parsed = [];
        foreach (self::DOCUMENT_LABELS as $type => $label) {
            $text = $texts[$type] ?? '';
            $title = $type === 'official_receipt' ? 'OFFICIAL\h+RECEIPT' : 'CERTIFICATE\h+OF\h+REGISTRATION';
            $otherTitle = $type === 'official_receipt' ? 'CERTIFICATE\h+OF\h+REGISTRATION' : 'OFFICIAL\h+RECEIPT';
            if (! preg_match('/^\h*'.$title.'\b/imu', $text) || preg_match('/^\h*'.$otherTitle.'\b/imu', $text)) {
                throw ValidationException::withMessages([$type => "Upload only the {$label} in this area."]);
            }
            $parsed[$type] = $this->parser->extractFields($text);
            foreach (['customer', 'engine_no', 'chassis_no', 'mv_file_no', 'plate_assignment', 'color', 'model', 'address'] as $field) {
                if (! array_key_exists($field, $parsed[$type])) {
                    continue;
                }
                $readable = [];
                foreach ($parsed[$type][$field] as $candidate) {
                    $normalized = $this->normalized($field, $candidate);
                    if ($normalized !== '' && ! collect($readable)->contains(fn ($value) => $this->parser->matches($field, $value, $candidate))) {
                        $readable[] = $candidate;
                    }
                }
                if (count($readable) > 1) {
                    $fieldLabel = RegistrationDocumentVerification::FIELDS[$field] ?? ucfirst($field);
                    throw ValidationException::withMessages([$type => $label.': '.$fieldLabel.' is ambiguous. Read values: '.implode(' / ', array_values($readable)).'. Upload a clearer document.']);
                }
                // Blank or unassigned fields cannot prove identity or conflict with readable data.
                $parsed[$type][$field] = array_values($readable);
            }
            if (empty($parsed[$type]['customer'][0])) {
                throw ValidationException::withMessages([$type => "The owner name could not be read from the {$label}."]);
            }
        }
        $or = $parsed['official_receipt'];
        $cr = $parsed['certificate_of_registration'];
        $sharedIdentifier = false;
        $errors = [];
        foreach (['customer', 'engine_no', 'chassis_no', 'mv_file_no', 'plate_assignment', 'color', 'model', 'address'] as $field) {
            if (! isset($or[$field][0], $cr[$field][0])) {
                continue;
            }
            if (! $this->parser->matches($field, $or[$field][0], $cr[$field][0])) {
                $label = RegistrationDocumentVerification::FIELDS[$field] ?? ucfirst($field);
                $orValue = $or[$field][0];
                $crValue = $cr[$field][0];
                $errors[] = "OR and CR do not match: {$label} differs. OR: \"{$orValue}\". CR: \"{$crValue}\". Check the printed values or upload a clearer scan if these were read incorrectly.";

                continue;
            }
            if (in_array($field, ['engine_no', 'chassis_no', 'mv_file_no', 'plate_assignment'], true)) {
                $sharedIdentifier = true;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['certificate_of_registration' => $errors]);
        }
        if (! $sharedIdentifier) {
            throw ValidationException::withMessages(['official_receipt' => 'The OR and CR need a readable matching engine, chassis, MV file, or plate number to confirm the same vehicle.']);
        }
        $orValues = $this->extractValues($texts['official_receipt']);
        $crValues = $this->extractValues($texts['certificate_of_registration']);
        foreach (['customer', 'engine_no', 'chassis_no', 'model', 'color', 'cs_no'] as $field) {
            if (isset($orValues[$field]) && $this->normalized($field, $orValues[$field]) === '') {
                unset($orValues[$field]);
            }
            if (isset($crValues[$field]) && $this->normalized($field, $crValues[$field]) === '') {
                unset($crValues[$field]);
            }
        }
        $values = [];
        foreach (array_unique([...array_keys($orValues), ...array_keys($crValues)]) as $field) {
            if (isset($orValues[$field], $crValues[$field]) && $this->normalized($field, $orValues[$field]) !== $this->normalized($field, $crValues[$field])) {
                continue;
            }
            $value = $crValues[$field] ?? $orValues[$field];
            if (trim($value) !== '' && mb_strlen($value) <= 255) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    private function normalized(string $field, string $value): string
    {
        $value = mb_strtoupper(trim($value));
        if (preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)) {
            return '';
        }
        if ($field === 'customer') {
            $words = preg_split('/[^A-Z0-9]+/', strtoupper(Str::ascii($value)), -1, PREG_SPLIT_NO_EMPTY);
            sort($words);

            return implode(' ', $words);
        }

        return preg_replace('/[\s-]+/u', '', $value);
    }

    /** Read only labelled values; OR payment/registration dates are not delivery dates. */
    public function extractValues(string $text): array
    {
        $parsed = $this->parser->extractFields($text);
        $values = [];
        foreach (['customer', 'engine_no', 'chassis_no', 'model', 'color'] as $field) {
            if (count($parsed[$field] ?? []) === 1 && trim($parsed[$field][0]) !== '') {
                $values[$field] = trim($parsed[$field][0]);
            }
        }
        $labels = [
            'bu' => 'BU', 'site' => 'SITE', 'release_date' => 'DELIVERY\h+DATE',
            'model' => 'PRODUCT\h+DESCRIPTION', 'color' => 'EXTERIOR\h+COLOU?R',
            'cs_no' => 'CS\h*(?:NO\.?|NUMBER)', 'financing_company' => '(?:FINANCING\h+COMPANY|ENCUMBERED\h+TO)',
            'customer' => '(?:DEVILER|DELIVER)\h+TO\h+CUSTOMER',
            'business_unit' => '(?:DESCRIPTION\h*\(BU\)\h*(?:BUSINESS\h+UNIT)?|BUSINESS\h+UNIT)',
            'outstanding_balance' => 'OUTSTANDING\h+BALANCE',
        ];
        foreach ($labels as $field => $label) {
            if (preg_match('/^\h*(?:'.$label.')\h*[:=]\h*([^\r\n]+)/imu', $text, $match)) {
                $values[$field] = trim($match[1]);
            }
        }
        if (! isset($values['financing_company'])
            && preg_match('/^\h*(?:FINANCING\h+COMPANY|ENCUMBERED\h+TO)\h*:?\h*\R\h*([^\r\n]+)/imu', $text, $match)
            && ! preg_match('/^(?:ENGINE|CHASSIS|PLATE|OWNER|CUSTOMER|MV\h+FILE|DATE)\b/iu', trim($match[1]))) {
            $values['financing_company'] = trim($match[1]);
        }
        if (isset($values['customer'])) {
            $values['customer'] = mb_strtoupper($values['customer']);
        }
        if (isset($values['cs_no'])) {
            $values['cs_no'] = VehicleFields::normalizeCsNo($values['cs_no']);
        }
        if (isset($values['release_date'])) {
            $date = null;
            foreach (['!Y-m-d', '!m/d/Y', '!d-M-Y', '!F j, Y'] as $format) {
                try {
                    $candidate = CarbonImmutable::createFromFormat($format, $values['release_date']);
                    if ($candidate && $candidate->format(ltrim($format, '!')) === $values['release_date']) {
                        $date = $candidate->format('Y-m-d');
                        break;
                    }
                } catch (Throwable) {
                    // Leave unreadable values for manual review.
                }
            }
            unset($values['release_date']);
            if ($date !== null) {
                $values['release_date'] = $date;
            }
        }
        if (isset($values['outstanding_balance'])) {
            $amount = preg_replace('/^(?:PHP|₱)\h*/iu', '', $values['outstanding_balance']);
            if (preg_match('/\A(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?\z/D', $amount)) {
                $values['outstanding_balance'] = str_replace(',', '', $amount);
            } else {
                unset($values['outstanding_balance']);
            }
        }

        return array_intersect_key($values, VehicleFields::yanaDefinitions());
    }

    public function source(Request $request): array
    {
        $source = $request->session()->get(self::SESSION_KEY);
        if (! is_array($source) || ($source['uploaded_by'] ?? null) !== $request->user()->id
            || ($source['expires_at'] ?? 0) < now()->timestamp
            || ! hash_equals((string) ($source['token'] ?? ''), (string) $request->input('document_token', ''))
            || empty($source['pair_verified']) || count($source['documents'] ?? []) !== 2) {
            throw ValidationException::withMessages(['official_receipt' => 'Upload and read a matching OR and CR before saving.']);
        }
        foreach ($source['documents'] as $document) {
            if (! Storage::disk($document['disk'])->exists($document['path'])) {
                throw ValidationException::withMessages(['official_receipt' => 'An uploaded document is unavailable. Upload and read both documents again.']);
            }
        }

        return $source;
    }

    public function prepare(Request $request): array
    {
        $source = $this->source($request);
        $rules = [];
        foreach (VehicleFields::yanaDefinitions() as $field => $definition) {
            $rules[$field] = match ($field) {
                'release_date' => ['required', 'date_format:Y-m-d'],
                'outstanding_balance' => ['required', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
                'cs_no' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9]+$/'],
                default => ['required', 'string', 'max:255'],
            };
        }
        $rules['transmittal_type'] = ['required', Rule::in(['Cash', 'Financing'])];
        $rules['entry_reviewed'] = ['accepted'];
        $values = $request->validate($rules, [
            'cs_no.regex' => 'CS Number must be alphanumeric (letters and numbers only, no spaces or special characters).',
            'entry_reviewed.accepted' => 'Preview the entry and confirm you have reviewed the document.',
        ],
            array_map(fn ($definition) => $definition['label'], VehicleFields::yanaDefinitions()));
        unset($values['entry_reviewed']);
        $values['cs_no'] = VehicleFields::normalizeCsNo($values['cs_no']);
        $values['customer'] = mb_strtoupper(trim($values['customer']));
        $location = VehicleFields::yanaLocation($values);
        if (! isset($location['branch'], $location['region'], $location['brand'])) {
            throw ValidationException::withMessages(['business_unit' => 'Choose a Business Unit matching an available dealership branch.']);
        }

        return [$source, [...$values, ...$location]];
    }

    /** Copy first so a failed database transaction keeps the staged source available. */
    public function attach(LtoRecord $record, array $source): array
    {
        $copies = [];
        try {
            foreach ($source['documents'] as $document) {
                $path = 'manual-entries/'.$record->id.'/'.Str::uuid().'.'.pathinfo($document['path'], PATHINFO_EXTENSION);
                if (! Storage::disk($document['disk'])->copy($document['path'], $path)) {
                    throw new \RuntimeException('The OR/CR source could not be saved.');
                }
                $copies[] = ['disk' => $document['disk'], 'path' => $path];
                app(EmergencyUploadBackup::class)->copyStored($document['disk'], $path, 'manual-entries');
                ManualVehicleDocument::create(['lto_record_id' => $record->id, ...array_intersect_key($document,
                    array_flip(['disk', 'original_name', 'mime_type', 'size', 'uploaded_by'])), 'path' => $path]);
            }
        } catch (Throwable $exception) {
            foreach ($copies as $copy) {
                Storage::disk($copy['disk'])->delete($copy['path']);
            }
            throw $exception;
        }

        return $copies;
    }

    public function forget(Request $request, array $source): void
    {
        $request->session()->forget(self::SESSION_KEY);
        foreach ($source['documents'] as $document) {
            Storage::disk($document['disk'])->delete($document['path']);
        }
    }
}
