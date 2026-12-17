<?php

namespace Tests\Feature;

use App\Exceptions\RegistrationOverrideRequired;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use App\Services\RegistrationPlateRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationPlateRequestValidationTest extends TestCase
{
    private const VEHICLE = [
        'customer' => 'SAMPLE CUSTOMER', 'engine_no' => 'ENGINE123', 'chassis_no' => 'CHASSIS123',
        'mv_file_no' => '123456789', 'plate_assignment' => 'OLD 1111',
        'address' => '10 SAMPLE STREET, MAKATI CITY', 'color' => 'WHITE',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')
            ->andReturnUsing(fn ($path) => file_get_contents($path));
    }

    #[DataProvider('matchingRequestedPlates')]
    public function test_both_documents_use_the_specific_vehicle_plate_request(string $requestType, string $requested, string $orPlate, string $crPlate): void
    {
        $vehicle = $this->vehicle($requestType, $requested);
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($this->pair($orPlate, $crPlate), $vehicle));
        $this->assertSame(self::VEHICLE['plate_assignment'], $vehicle['plate_assignment']);
    }

    public static function matchingRequestedPlates(): array
    {
        return [
            'special full characters ignoring spaces' => ['special', 'NEW 1234', 'NEW1234', 'N E W 1 2 3 4'],
            'special multiple spaces and tabs' => ['special', 'NEW1234', "NEW\t1234", 'NEW   1234'],
            'special leading zero preserved' => ['special', 'ABC 0123', 'ABC0123', 'ABC 0123'],
            'special printed punctuation kept' => ['special', 'ABC-1234', 'ABC-1234', 'A B C - 1 2 3 4'],
            'ending ignores different prefixes' => ['ending', '7', 'ABC 1237', 'XYZ 7897'],
            'ending only final digit of legacy full plate' => ['ending', 'OLD 9997', 'ABC1237', 'XYZ7777'],
            'ending zero stays valid' => ['ending', '0', 'ABC 1230', 'XYZ 7890'],
        ];
    }

    #[DataProvider('mismatchedRequestedPlates')]
    public function test_wrong_requested_plate_is_reported_for_the_affected_document(string $type, string $requestType, string $requested, string $printed): void
    {
        $vehicle = $this->vehicle($requestType, $requested);
        $matching = $requestType === 'special' ? $requested : 'ABC 0007';
        $files = $this->pair($matching, $matching);
        $files[$type] = $this->file($type, $printed);
        try {
            app(RegistrationDocumentVerification::class)->validateFiles($files, $vehicle);
            $this->fail('A wrong requested plate was silently accepted.');
        } catch (RegistrationOverrideRequired $exception) {
            $this->assertCount(1, $exception->mismatches);
            $mismatch = $exception->mismatches[0];
            $this->assertSame('plate_assignment', $mismatch['field']);
            $this->assertSame('plate_request', $mismatch['comparison']);
            $this->assertSame($type, $mismatch['document_type']);
            $this->assertSame($requestType === 'special' ? 'Special plate request' : 'Plate ending request', $mismatch['label']);
            $this->assertSame($requestType === 'special' ? preg_replace('/\s+/', '', $requested) : '7', $mismatch['current']);
            $this->assertSame($printed, $mismatch['proposed']);
        }
        try {
            app(RegistrationDocumentVerification::class)->validateFiles($files, $vehicle, mismatchAcknowledged: true);
            $this->fail('A plate number mismatch must not be accepted even when acknowledged.');
        } catch (ValidationException $exception) {
            $this->assertNotInstanceOf(RegistrationOverrideRequired::class, $exception);
            $this->assertArrayHasKey($type, $exception->errors());
        }
        $this->assertSame(self::VEHICLE['plate_assignment'], $vehicle['plate_assignment']);
    }

    public static function mismatchedRequestedPlates(): array
    {
        $cases = [];
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $cases[$type.' special wrong character'] = [$type, 'special', 'NEW1234', 'NEW1235'];
            $cases[$type.' special no substring acceptance'] = [$type, 'special', 'NEW1234', 'XNEW1234'];
            $cases[$type.' special punctuation matters'] = [$type, 'special', 'ABC-1234', 'ABC1234'];
            $cases[$type.' special leading zero matters'] = [$type, 'special', 'ABC0123', 'ABC123'];
            $cases[$type.' ending must be final not prefix'] = [$type, 'ending', '7', '7ABC1234'];
            $cases[$type.' ending must be final not middle'] = [$type, 'ending', '7', 'ABC1734'];
        }

        return $cases;
    }

    public function test_missing_system_plate_can_use_a_valid_request_without_filling_system_data(): void
    {
        $vehicle = [...$this->vehicle('special', 'ABC1234'), 'plate_assignment' => ''];
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($this->pair('ABC1234', 'ABC 1234'), $vehicle));
        $this->assertSame('', $vehicle['plate_assignment']);
    }

    public function test_a_spaced_plate_in_the_cr_identifier_table_does_not_shift_engine_and_chassis_values(): void
    {
        $files = $this->pair('ABC1234', 'ABC1234');
        $files['certificate_of_registration'] = $this->rawFile('certificate_of_registration',
            "CERTIFICATE OF REGISTRATION\nNAME: SAMPLE CUSTOMER\nADDRESS: 10 SAMPLE STREET, MAKATI CITY\n".
            "PLATE NO.       ENGINE NO.       CHASSIS NO.\nABC   1234        ENGINE123        CHASSIS123\n".
            "FILE NO: 123456789\nCOLOR: WHITE");
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('special', 'ABC1234')));
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('ending', '4')));
    }

    public function test_multiple_inline_labels_preserve_the_entire_plate_value_on_both_documents(): void
    {
        $files = [];
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $contents = str_replace("FILE NO: 123456789\nPLATE NO: ABC1234", 'PLATE NO: ABC   1234      FILE NO: 123456789', $this->text($type, 'ABC1234'));
            $files[$type] = $this->rawFile($type, $contents);
        }
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('special', 'ABC1234')));
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('ending', '4')));
    }

    public function test_a_plate_value_below_its_label_preserves_internal_spaces_on_both_documents(): void
    {
        $files = [];
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $contents = str_replace('PLATE NO: ABC1234', "PLATE NO\nABC   1234", $this->text($type, 'ABC1234'));
            $files[$type] = $this->rawFile($type, $contents);
        }
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('special', 'ABC1234')));
    }

    public function test_without_a_request_the_plate_is_not_checked_against_the_system_vehicle(): void
    {
        $files = $this->pair('ABC1234', 'ABC1234');
        $this->assertSame([], app(RegistrationDocumentVerification::class)->validateFiles($files, self::VEHICLE));
        $this->expectException(RegistrationOverrideRequired::class);
        app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('special', 'XYZ 9999'));
    }

    #[DataProvider('invalidPlateDocuments')]
    public function test_plate_requests_do_not_bypass_missing_or_conflicting_document_values(string $type, string $extra, bool $omitPlate): void
    {
        $files = $this->pair('ABC1237', 'XYZ7897');
        $contents = $this->text($type, 'ABC1237');
        if ($omitPlate) {
            $contents = str_replace("\nPLATE NO: ABC1237", '', $contents);
        }
        $files[$type] = $this->rawFile($type, $contents.$extra);
        try {
            app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('ending', '7'), mismatchAcknowledged: true);
            $this->fail('Invalid printed plates were accepted with a request.');
        } catch (ValidationException $exception) {
            $this->assertNotInstanceOf(RegistrationOverrideRequired::class, $exception);
            $this->assertArrayHasKey($type, $exception->errors());
        }
    }

    public static function invalidPlateDocuments(): array
    {
        return [
            'OR missing' => ['official_receipt', '', true],
            'CR missing' => ['certificate_of_registration', '', true],
            'OR conflicting same ending' => ['official_receipt', "\nPLATE NO: XYZ7897", false],
            'CR conflicting same ending' => ['certificate_of_registration', "\nPLATE NO: XYZ7897", false],
            'OR blank printed plate' => ['official_receipt', "\nPLATE NO:", false],
        ];
    }

    public function test_other_required_vehicle_fields_still_block_requested_plate_uploads(): void
    {
        $files = $this->pair('ABC1234', 'ABC1234');
        $files['certificate_of_registration'] = $this->rawFile('certificate_of_registration',
            str_replace('CHASSIS NO: CHASSIS123', 'CHASSIS NO: N/A', $this->text('certificate_of_registration', 'ABC1234')));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Chassis number not matched.');
        app(RegistrationDocumentVerification::class)->validateFiles($files, $this->vehicle('special', 'ABC1234'), mismatchAcknowledged: true);
    }

    public function test_single_document_entry_point_uses_the_same_plate_request_rule(): void
    {
        $file = $this->file('official_receipt', 'XYZ7897');
        app(RegistrationDocumentVerification::class)->validateDocument($file->getPathname(), 'application/pdf',
            $file->getClientOriginalName(), 'official_receipt', $this->vehicle('ending', '7'), 'official_receipt');
        $this->addToAssertionCount(1);
    }

    public function test_plate_character_normalization_ignores_whitespace_including_wrapped_ocr_values(): void
    {
        $matcher = app(RegistrationPlateRequest::class);
        $this->assertTrue($matcher->matches(['type' => 'special', 'value' => 'ABC1234'], "A B\tC\n1\u{00a0}2 3 4"));
        $this->assertFalse($matcher->matches(['type' => 'special', 'value' => 'ABC1234'], 'ABC-1234'));
        $this->assertTrue($matcher->matches(['type' => 'ending', 'value' => '7'], "ABC 1237\n"));
    }

    private function vehicle(string $type, string $value): array
    {
        return [...self::VEHICLE, '_plate_request' => ['type' => $type, 'value' => $value]];
    }

    private function pair(string $orPlate, string $crPlate): array
    {
        return ['official_receipt' => $this->file('official_receipt', $orPlate),
            'certificate_of_registration' => $this->file('certificate_of_registration', $crPlate)];
    }

    private function file(string $type, string $plate): UploadedFile
    {
        return $this->rawFile($type, $this->text($type, $plate));
    }

    private function rawFile(string $type, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('SAMPLE CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf', $contents);
    }

    private function text(string $type, string $plate): string
    {
        return ($type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION').
            "\nNAME: SAMPLE CUSTOMER\nADDRESS: 10 SAMPLE STREET, MAKATI CITY\nENGINE NO: ENGINE123\nCHASSIS NO: CHASSIS123\nFILE NO: 123456789\nPLATE NO: {$plate}\nCOLOR: WHITE";
    }
}
