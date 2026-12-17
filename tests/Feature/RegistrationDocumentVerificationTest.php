<?php

namespace Tests\Feature;

use App\Exceptions\RegistrationOverrideRequired;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationDocumentVerificationTest extends TestCase
{
    private const VEHICLE = [
        'customer' => 'ABRAM LANCE PASCUAL CUVINAR',
        'engine_no' => 'L15ZB1645349', 'chassis_no' => 'MRHGN2690ST062922',
        'mv_file_no' => '133626006547206', 'plate_assignment' => 'NJG 7837',
        'model' => 'MIRAGE', 'color' => 'COOL SILVER METALLIC',
        'address' => 'NO.22 3RD ST., PALIPARAN SUBD., SANTO NIÑO, MARIKINA CITY, METRO MANILA, SECOND DISTRICT, 1800',
    ];

    private const OR_TEXT = "OFFICIAL RECEIPT     1336-000000895802\nRECEIVED FROM (Last Name, First Name Middle Name)\nCUVINAR, ABRAM LANCE PASCUAL\n\nADDRESS (No. Street, Barangay, Municipality, Zip Code, Province)\n\nNo.22 3rd St. Paliparan Subd., Santo Niño, Marikina City,\n1800, Metro Manila, Second District\n\nTIN (Tax Identification Number)\nPlate No: NJG 7837\n|     File No: 133626006547206      Transfer Fee     PHP 50.00\n";

    private const CR_TEXT = "CERTIFICATE OF REGISTRATION\nPLATE NO.       ENGINE NO.       CHASSIS NO.         VIN\nNJG 7837        L15ZB1645349      MRHGN2690ST062922    MRHGN2690ST062922\nFILE NO.         VEHICLE TYPE          VEHICLE CATEGORY    MAKE/BRAND\n133626006547206  PASSENGER CAR         M1                  HONDA\nOWNER'S NAME\n\nABRAM LANCE PASCUAL CUVINAR\n\nOWNER'S ADDRESS\n\nNO.22 3RD ST., PALIPARAN SUBD., SANTO NINO, MARIKINA CITY, METRO MANILA, SECOND\nDISTRICT, 1800\n\nENCUMBERED TO\nN/A\nThis certificate accompanies the Official Receipt as proof of payment.\n";

    #[DataProvider('matchingDocuments')]
    public function test_matches_labelled_document_contents(string $type, string $text, string $filename): void
    {
        $this->verify($text, $type, $filename);
        $this->addToAssertionCount(1);
    }

    public static function matchingDocuments(): array
    {
        return [
            'OR surname first and postcode before province' => ['official_receipt', self::OR_TEXT, self::VEHICLE['customer'].' OR.pdf'],
            'CR column headings and values' => ['certificate_of_registration', self::CR_TEXT, self::VEHICLE['customer'].' CR.pdf'],
            'OCR comma in file heading' => ['certificate_of_registration', str_replace('FILE NO.', 'FILE NO,', self::CR_TEXT), self::VEHICLE['customer'].' CR.pdf'],
            'customer name alone and uppercase extension' => ['official_receipt', self::OR_TEXT, self::VEHICLE['customer'].'.PDF'],
            'inline CR fields' => ['certificate_of_registration', "CERTIFICATE OF REGISTRATION\nNAME: ABRAM LANCE PASCUAL CUVINAR\nADDRESS: ".self::VEHICLE['address']."\nENGINE NUMBER: L15ZB1645349\nCHASSIS NUMBER: MRHGN2690ST062922\nMV FILE NUMBER: 133626006547206\nPLATE NUMBER: NJG7837", self::VEHICLE['customer'].' CR.pdf'],
        ];
    }

    #[DataProvider('mismatchedFields')]
    public function test_rejects_mismatched_or_missing_data_and_identifiers_in_unrelated_notes(string $field, string $replacement, ?array $plateRequest = null): void
    {
        $text = str_replace(self::VEHICLE[$field], $replacement, self::CR_TEXT);
        // Expected values in unrelated notes must not repair a wrong labelled field.
        $text .= "\nReference values: ".self::VEHICLE[$field];
        $vehicle = $plateRequest ? [...self::VEHICLE, '_plate_request' => $plateRequest] : self::VEHICLE;
        try {
            $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
            $this->fail('A mismatch was accepted.');
        } catch (ValidationException $exception) {
            $this->assertContains(match ($field) {
                'mv_file_no' => 'MV file no. not clear.',
                'plate_assignment' => 'Plate no. not clear.',
                default => RegistrationDocumentVerification::FIELDS[$field].' not matched.',
            }, $exception->errors()['certificate_of_registration']);
        }
    }

    public static function mismatchedFields(): array
    {
        return [
            'name missing middle name' => ['customer', 'ABRAM LANCE CUVINAR'],
            'engine substring' => ['engine_no', 'XL15ZB16453499'],
            'chassis changed' => ['chassis_no', 'MRHGN2690ST062923'],
            'requested special plate substring' => ['plate_assignment', 'XNJG 78379', ['type' => 'special', 'value' => 'NJG 7837']],
            'requested ending plate digit' => ['plate_assignment', 'NJG 7838', ['type' => 'ending', 'value' => '7']],
        ];
    }

    #[DataProvider('mismatchedReceiptFields')]
    public function test_or_checks_each_printed_field_against_the_system_just_like_cr(string $field, string $text, ?array $plateRequest = null): void
    {
        $vehicle = $plateRequest ? [...self::VEHICLE, '_plate_request' => $plateRequest] : self::VEHICLE;
        try {
            $this->verify($text, 'official_receipt', self::VEHICLE['customer'].' OR.pdf', $vehicle);
            $this->fail('A mismatched receipt field was accepted.');
        } catch (ValidationException $exception) {
            $this->assertContains(match ($field) {
                'mv_file_no' => 'MV file no. not clear.',
                'plate_assignment' => 'Plate no. not clear.',
                default => RegistrationDocumentVerification::FIELDS[$field].' not matched.',
            }, $exception->errors()['official_receipt']);
        }
    }

    public static function mismatchedReceiptFields(): array
    {
        return [
            'customer' => ['customer', str_replace('CUVINAR, ABRAM LANCE PASCUAL', 'CUVINAR, ANOTHER CUSTOMER', self::OR_TEXT)],
            'requested special plate' => ['plate_assignment', str_replace('NJG 7837', 'NJG 7838', self::OR_TEXT), ['type' => 'special', 'value' => 'NJG 7837']],
            'requested ending plate' => ['plate_assignment', str_replace('NJG 7837', 'NJG 7838', self::OR_TEXT), ['type' => 'ending', 'value' => '7']],
            'printed engine' => ['engine_no', self::OR_TEXT."\nENGINE NO: L15ZB1645350"],
            'printed chassis' => ['chassis_no', self::OR_TEXT."\nCHASSIS NO: MRHGN2690ST062923"],
            'printed color' => ['color', self::OR_TEXT."\nCOLOR: WHITE"],
        ];
    }

    #[DataProvider('emptyReceiptIdentifiers')]
    public function test_or_rejects_a_printed_identifier_label_without_a_value(string $label, string $field): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(RegistrationDocumentVerification::FIELDS[$field].' not matched.');
        $this->verify(self::OR_TEXT."\n{$label}:\nCOLOR: ".self::VEHICLE['color'],
            'official_receipt', self::VEHICLE['customer'].' OR.pdf');
    }

    public static function emptyReceiptIdentifiers(): array
    {
        return [
            'blank engine' => ['ENGINE NO', 'engine_no'],
            'blank chassis' => ['CHASSIS NO', 'chassis_no'],
        ];
    }

    public function test_or_rejects_conflicting_printed_identifiers_even_when_one_matches_the_system(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Engine number not matched.');
        $this->verify(self::OR_TEXT."\nENGINE NO: ".self::VEHICLE['engine_no']."\nENGINE NO: L15ZB1645350",
            'official_receipt', self::VEHICLE['customer'].' OR.pdf');
    }

    #[DataProvider('arbitraryFilenames')]
    public function test_allows_arbitrary_filenames_when_document_contents_match(string $filename): void
    {
        $this->verify(self::OR_TEXT, 'official_receipt', $filename, self::VEHICLE);
        $this->addToAssertionCount(1);
    }

    public static function arbitraryFilenames(): array
    {
        return [
            'lowercase stem' => ['Abram Lance Pascual Cuvinar OR.pdf'],
            'missing middle name' => ['ABRAM LANCE CUVINAR OR.pdf'],
            'wrong document suffix' => [self::VEHICLE['customer'].' CR.pdf'],
            'different customer' => ['ANOTHER CUSTOMER OR.pdf'],
            'generic scan name' => ['scan_001.pdf'],
        ];
    }

    public function test_rejects_lowercase_system_customer_name(): void
    {
        $vehicle = self::VEHICLE;
        $vehicle['customer'] = 'Abram Lance Pascual Cuvinar';
        $this->expectException(ValidationException::class);
        $this->verify(self::OR_TEXT, 'official_receipt', 'scan_001.pdf', $vehicle);
    }

    public function test_individual_document_validation_ignores_the_printed_model(): void
    {
        $this->verify(self::CR_TEXT."\nMODEL: DIFFERENT MODEL\nCOLOR: ".self::VEHICLE['color'],
            'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
        $this->addToAssertionCount(1);
    }

    public function test_individual_document_validation_still_rejects_the_wrong_color(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Color not matched.');
        $this->verify(self::CR_TEXT."\nMODEL: DIFFERENT MODEL\nCOLOR: WRONG COLOR",
            'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
    }

    public function test_document_name_must_also_be_uppercase(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Customer name not matched.');
        $this->verify(str_replace('CUVINAR, ABRAM LANCE PASCUAL', 'Cuvinar, Abram Lance Pascual', self::OR_TEXT), 'official_receipt', self::VEHICLE['customer'].' OR.pdf');
    }

    public function test_cr_cannot_be_uploaded_as_or_even_if_its_footer_mentions_official_receipt(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Official Receipt not matched.');
        $this->verify(self::CR_TEXT, 'official_receipt', self::VEHICLE['customer'].' OR.pdf');
    }

    public function test_cr_requires_engine_and_chassis_labels(): void
    {
        $this->expectException(ValidationException::class);
        $this->verify(str_replace('ENGINE NO.', 'MOTOR DATA', self::CR_TEXT), 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
    }

    public function test_same_address_words_with_changed_house_and_street_numbers_fail(): void
    {
        $text = self::CR_TEXT."\nADDRESS: ".str_replace('NO.22 3RD ST.', 'NO.3 22RD ST.', self::VEHICLE['address']);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Address');
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
    }

    public function test_four_digit_house_number_cannot_be_moved_like_a_postcode(): void
    {
        $text = str_replace(
            'NO.22 3RD ST., PALIPARAN SUBD., SANTO NINO, MARIKINA CITY, METRO MANILA, SECOND'."\nDISTRICT, 1800",
            "1234 SAMPLE STREET, MAKATI CITY\nADDRESS: SAMPLE STREET, MAKATI CITY 1234",
            self::CR_TEXT
        );
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Address');
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
    }

    public function test_inline_addresses_can_wrap_and_names_can_have_multiple_spaces(): void
    {
        $vehicle = self::VEHICLE;
        $vehicle['address'] = '1234 SAMPLE STREET, MAKATI CITY';
        $text = str_replace("OWNER'S ADDRESS\n\nNO.22 3RD ST., PALIPARAN SUBD., SANTO NINO, MARIKINA CITY, METRO MANILA, SECOND\nDISTRICT, 1800", "OWNER'S ADDRESS: 1234  SAMPLE  STREET,\nMAKATI  CITY", self::CR_TEXT);
        $text = str_replace(self::VEHICLE['customer'], 'ABRAM  LANCE  PASCUAL  CUVINAR', $text);
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('followingVehicleFields')]
    public function test_address_stops_at_other_vehicle_fields_even_with_repeated_address_labels(bool $inline, string $followingField): void
    {
        $vehicle = self::VEHICLE;
        $vehicle['address'] = 'BLOCK 10 LOT 13';
        $address = $inline ? 'ADDRESS: BLOCK 10 LOT 13' : "ADDRESS\nBLOCK 10 LOT 13";
        $text = "CERTIFICATE OF REGISTRATION\nPLATE NO.: NJG 7837\nENGINE NO.: L15ZB1645349\nCHASSIS NO.: MRHGN2690ST062922\nFILE NO.: 133626006547206\nOWNER'S NAME: ABRAM LANCE PASCUAL CUVINAR\nOWNER'S ADDRESS: BLOCK 10 LOT 13\n".$address."\n".$followingField."\nSERIES / MODEL: MIRAGE\nCOLOR: COOL SILVER METALLIC\nBRANCH: MITSUBISHI SUCAT";
        $fields = app(RegistrationDocumentVerification::class)->extractFields($text);
        $this->assertSame(['BLOCK 10 LOT 13'], $fields['address']);
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
        $this->addToAssertionCount(1);
    }

    public static function followingVehicleFields(): array
    {
        return [
            'inline address before make' => [true, 'MAKE / BRAND: MITSUBISHI'],
            'address below label before make' => [false, 'MAKE / BRAND: MITSUBISHI'],
            'inline address before series' => [true, 'SERIES / MODEL: MIRAGE'],
            'address below label before color' => [false, 'COLOR: COOL SILVER METALLIC'],
            'inline address before unpunctuated field' => [true, 'VEHICLE TYPE'],
        ];
    }

    public function test_a_genuinely_different_second_address_still_rejects_the_document(): void
    {
        $vehicle = self::VEHICLE;
        $vehicle['address'] = 'BLOCK 10 LOT 13';
        $text = "CERTIFICATE OF REGISTRATION\nPLATE NO.: NJG 7837\nENGINE NO.: L15ZB1645349\nCHASSIS NO.: MRHGN2690ST062922\nFILE NO.: 133626006547206\nOWNER'S NAME: ABRAM LANCE PASCUAL CUVINAR\nOWNER'S ADDRESS: BLOCK 10 LOT 13\nADDRESS: BLOCK 10 LOT 14\nMAKE / BRAND: MITSUBISHI";
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Address not matched.');
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
    }

    #[DataProvider('scanAddresses')]
    public function test_scanned_address_formatting_preserves_wrapped_lines_and_common_abbreviations(string $expected, string $actual): void
    {
        $text = "OFFICIAL RECEIPT\nRECEIVED FROM\nCUVINAR, ABRAM LANCE PASCUAL\nADDRESS: {$expected}\nADDRESS\n\n{$actual}\n\nTIN (Tax Identification Number)\nPLATE NO: NJG 7837\nFILE NO: 133626006547206";
        $this->verify($text, 'official_receipt', self::VEHICLE['customer'].' OR.jpg');
        $this->addToAssertionCount(1);
    }

    public static function scanAddresses(): array
    {
        return [
            'blank line before province' => ['TOWER C UNIT 203 SAMPLE RESIDENCE, IBAYO, MARILAO, BULACAN, 3019', "Tower C Unit 203 Sample Residence, Ibayo, Marilao, 3019,\n\nBulacan"],
            'blank line before wrapped municipality' => ['BLK 6 LOT 4B SAMPLE STREET, GULOD MALAYA, SAN MATEO, RIZAL, 1850', "Bik 6 Lot 4b Sample Street, Gulod Malaya, San\n\nMateo, 1850, Rizal"],
            'block and lot abbreviations' => ['BLOCK 37 LOT 7 SAMPLE STREET, TAYABAS CITY, QUEZON, 4327', 'B37 L7 Sample St, Tayabas City, 4327, Quezon'],
            'postcode in a municipality without city' => ['2 SAMPLE STREET, LIBIS (POB.), BINANGONAN, RIZAL, 1940', '2 Sample St, Libis (Pob.), Binangonan, 1940, Rizal'],
            'short municipality address' => ['CATUNGI, BOLINAO, PANGASINAN, 2406', '-, Catungi, Bolinao, 2406, Pangasinan'],
            'empty CR address slots' => ['511 CATTLEYA ST LAKEVIEW HOMES, PUTATAN, MUNTINLUPA CITY', '511 Cattleya St Lakeview Homes Putatan, Muntinlupa City, -,-,-,--,'],
            'empty slots between real address segments' => ['511 CATTLEYA ST, PUTATAN, MUNTINLUPA CITY', '-,511 Cattleya St,-,--,Putatan,-,Muntinlupa City,--,'],
            'same house number and postcode' => ['1234 SAMPLE STREET, MAKATI CITY, METRO MANILA, 1234', '1234 Sample St, Makati City, 1234, Metro Manila'],
        ];
    }

    public function test_inline_scanned_address_continues_across_a_blank_line_and_stops_at_the_next_field(): void
    {
        $fields = app(RegistrationDocumentVerification::class)->extractFields("ADDRESS: 123 SAMPLE STREET,\n\nMAKATI CITY\n\nENCUMBERED TO\nN/A");
        $this->assertSame(['123 SAMPLE STREET MAKATI CITY'], $fields['address']);
    }

    public function test_address_cleanup_preserves_real_hyphenated_house_and_street_numbers(): void
    {
        $parser = app(RegistrationDocumentVerification::class);
        $this->assertSame('511-513 SAMPLE-ST, MAKATI CITY', $parser->cleanAddress('-,511-513 SAMPLE-ST,-,--,MAKATI CITY, —, –, ,'));
        $this->assertTrue($parser->matches('address', '511 SAMPLE STREET, MAKATI CITY', '511 Sample St, Makati City, -,-,-,--,'));
        $this->assertFalse($parser->matches('address', '511 SAMPLE STREET, MAKATI CITY', '512 Sample St, Makati City, -,-,-,--,'));
    }

    #[DataProvider('differentScanAddresses')]
    public function test_scan_normalization_does_not_hide_changed_house_unit_or_lot_numbers(string $expected, string $actual): void
    {
        $text = "OFFICIAL RECEIPT\nRECEIVED FROM\nCUVINAR, ABRAM LANCE PASCUAL\nADDRESS: {$expected}\nADDRESS\n{$actual}\nTIN\nPLATE NO: NJG 7837\nFILE NO: 133626006547206";
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Address not matched.');
        $this->verify($text, 'official_receipt', self::VEHICLE['customer'].' OR.jpg');
    }

    public static function differentScanAddresses(): array
    {
        return [
            'house number lost where postcode is the same number' => ['1234 SAMPLE STREET, MAKATI CITY, METRO MANILA, 1234', 'SAMPLE STREET, MAKATI CITY, 1234, METRO MANILA'],
            'unit moved into postcode position' => ['TOWER A UNIT 1234, SAMPLE STREET, MAKATI CITY', 'TOWER A UNIT, SAMPLE STREET, MAKATI CITY, 1234'],
            'different lot' => ['BLOCK 6 LOT 4B SAMPLE STREET, SAN MATEO, RIZAL, 1850', 'Bik 6 Lot 5b Sample St, San Mateo, 1850, Rizal'],
            'block alias requires a number' => ['BIK PARK, SAMPLE STREET, MAKATI CITY', 'BLK PARK, SAMPLE STREET, MAKATI CITY'],
        ];
    }

    public function test_a_wrapped_address_can_contain_a_word_also_used_in_a_vehicle_label(): void
    {
        $vehicle = self::VEHICLE;
        $vehicle['address'] = 'BLOCK 10 LOT 13 MODEL HOMES SUBDIVISION, MAKATI CITY';
        $text = "CERTIFICATE OF REGISTRATION\nPLATE NO.: NJG 7837\nENGINE NO.: L15ZB1645349\nCHASSIS NO.: MRHGN2690ST062922\nFILE NO.: 133626006547206\nOWNER'S NAME: ABRAM LANCE PASCUAL CUVINAR\nADDRESS: BLOCK 10 LOT 13\nMODEL HOMES SUBDIVISION, MAKATI CITY\nMAKE / BRAND: MITSUBISHI";
        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
        $this->addToAssertionCount(1);
    }

    public function test_all_entered_fields_are_required_before_even_an_or_upload(): void
    {
        $vehicle = self::VEHICLE;
        unset($vehicle['engine_no'], $vehicle['address']);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Engine number not matched.');
        $this->verify(self::OR_TEXT, 'official_receipt', self::VEHICLE['customer'].' OR.pdf', $vehicle);
    }

    public function test_blank_or_different_system_mv_file_plate_and_address_are_allowed_when_document_values_are_valid(): void
    {
        $vehicle = [
            ...self::VEHICLE,
            'mv_file_no' => '--',
            'plate_assignment' => '',
            'address' => 'DIFFERENT SYSTEM ADDRESS',
        ];
        $this->verify(self::OR_TEXT, 'official_receipt', self::VEHICLE['customer'].' OR.pdf', $vehicle);
        $this->verify(self::CR_TEXT, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf', $vehicle);
        $this->addToAssertionCount(2);
    }

    public function test_document_placeholder_plate_still_fails_validation(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Plate no. not clear.');
        $this->verify(str_replace('NJG 7837', '--', self::OR_TEXT), 'official_receipt', self::VEHICLE['customer'].' OR.pdf');
    }

    public function test_unreadable_document_fails_closed_with_a_field_error(): void
    {
        $reader = $this->mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->once()->andThrow(new \RuntimeException('OCR is unavailable.'));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('OCR is unavailable.');
        app(RegistrationDocumentVerification::class)->validateDocument(__FILE__, 'application/pdf', self::VEHICLE['customer'].' OR.pdf', 'official_receipt', self::VEHICLE, 'closed_documents.2.official_receipt');
    }

    public function test_cr_chassis_mismatch_falls_back_to_matching_vin_and_passes(): void
    {
        // Only the CHASSIS NO. column is misread; VIN matches the system chassis number.
        $text = preg_replace('/MRHGN2690ST062922/', 'MRHGN269OST062922', self::CR_TEXT, 1);

        $this->verify($text, 'certificate_of_registration', self::VEHICLE['customer'].' CR.pdf');
        $this->addToAssertionCount(1);
    }

    public function test_cr_inline_vin_acts_as_backup_when_chassis_mismatches_or_is_blank(): void
    {
        $mismatchedChassisText = "CERTIFICATE OF REGISTRATION\nPLATE NO.: NJG 7837\nENGINE NO.: L15ZB1645349\nCHASSIS NO.: MRHGN269OST062922\nVIN: MRHGN2690ST062922\nFILE NO.: 133626006547206\nOWNER'S NAME: ABRAM LANCE PASCUAL CUVINAR\nADDRESS: ".self::VEHICLE['address'];
        $blankChassisText = "CERTIFICATE OF REGISTRATION\nPLATE NO.: NJG 7837\nENGINE NO.: L15ZB1645349\nCHASSIS NO.:\nVIN: MRHGN2690ST062922\nFILE NO.: 133626006547206\nOWNER'S NAME: ABRAM LANCE PASCUAL CUVINAR\nADDRESS: ".self::VEHICLE['address'];

        $this->verify($mismatchedChassisText, 'certificate_of_registration', 'cr-1.pdf');
        $this->verify($blankChassisText, 'certificate_of_registration', 'cr-2.pdf');
        $this->addToAssertionCount(2);
    }

    public function test_import_validation_uses_vin_backup_for_chassis_and_prompts_when_both_mismatch(): void
    {
        $matchingVinCr = preg_replace('/MRHGN2690ST062922/', 'MRHGN269OST062922', self::CR_TEXT, 1);
        $bothMismatchCr = str_replace('MRHGN2690ST062922', 'MRHGN2690ST062999', self::CR_TEXT);

        $orPath = tempnam(sys_get_temp_dir(), 'vin-or-');
        $crPassPath = tempnam(sys_get_temp_dir(), 'vin-cr-pass-');
        $crFailPath = tempnam(sys_get_temp_dir(), 'vin-cr-fail-');
        file_put_contents($orPath, "%PDF-1.4\n%OR\n");
        file_put_contents($crPassPath, "%PDF-1.4\n%CR-PASS\n");
        file_put_contents($crFailPath, "%PDF-1.4\n%CR-FAIL\n");

        try {
            $reader = $this->mock(RegistrationDocumentText::class);
            $reader->shouldReceive('extract')->andReturnUsing(function (string $path) use ($orPath, $crPassPath, $matchingVinCr, $bothMismatchCr): string {
                if (realpath($path) === realpath($orPath)) {
                    return self::OR_TEXT;
                }

                return realpath($path) === realpath($crPassPath) ? $matchingVinCr : $bothMismatchCr;
            });

            $verifier = app(RegistrationDocumentVerification::class);

            // When CHASSIS NO. mismatches but VIN matches the system value, validation passes without prompt.
            $verifier->validateFiles(
                [
                    'official_receipt' => new UploadedFile($orPath, 'or.pdf', 'application/pdf', null, true),
                    'certificate_of_registration' => new UploadedFile($crPassPath, 'cr.pdf', 'application/pdf', null, true),
                ],
                self::VEHICLE,
                'closed_documents.2.'
            );
            $this->addToAssertionCount(1);

            // When neither CHASSIS NO. nor VIN matches the system value, validation prompts with a mismatch.
            try {
                $verifier->validateFiles(
                    [
                        'official_receipt' => new UploadedFile($orPath, 'or.pdf', 'application/pdf', null, true),
                        'certificate_of_registration' => new UploadedFile($crFailPath, 'cr.pdf', 'application/pdf', null, true),
                    ],
                    self::VEHICLE,
                    'closed_documents.2.'
                );
                $this->fail('Expected RegistrationOverrideRequired when both CHASSIS NO. and VIN mismatch.');
            } catch (RegistrationOverrideRequired $exception) {
                $this->assertArrayHasKey('closed_documents.2.certificate_of_registration', $exception->errors());
                $this->assertSame('chassis_no', $exception->mismatches[0]['field'] ?? null);
                $this->assertSame('MRHGN2690ST062999', $exception->mismatches[0]['proposed'] ?? null);
            }
        } finally {
            @unlink($orPath);
            @unlink($crPassPath);
            @unlink($crFailPath);
        }
    }

    public function test_two_line_cr_color_table_cell_is_extracted_and_still_prompts_when_mismatched(): void
    {
        $vehicle = [
            ...self::VEHICLE,
            'color' => 'Green Bronze Metallic with Black Roof',
        ];

        // Exact LTO CR OCR layout where line 1 of a 2-line color sits higher than
        // vertically centered neighbor cells (7 / GAS / PRIVATE - (PVT)).
        $topFirstCr = self::CR_TEXT."\nPASSENGER CAPACITY                COLOR                                    TYPE OF FUEL                           CLASSIFICATION\n\nGREEN BRONZE METALLIC\nE                         WITH BLACK ROOF                       GAS                     PRIVATE - (PVT)\n\nBODY TYPE                                   SERIES                                        GROSS WEIGHT                            NET WEIGHT\nWAGON                                       XPANDER CROSS 1.5G 2WD                        1840                                    N/A";
        $this->verify($topFirstCr, 'certificate_of_registration', 'cr-top-first.pdf', $vehicle);

        // Alternative layout where line 2 wraps below the main value row.
        $bottomWrapCr = self::CR_TEXT."\nPASSENGER CAPACITY      COLOR      TYPE OF FUEL      CLASSIFICATION\n7      GREEN BRONZE METALLIC      GAS      PRIVATE - (PVT)\nWITH BLACK ROOF\nBODY TYPE      SERIES      GROSS WEIGHT      NET WEIGHT\nWAGON      XPANDER CROSS 1.5G 2WD      1840      N/A";
        $this->verify($bottomWrapCr, 'certificate_of_registration', 'cr-bottom-wrap.pdf', $vehicle);

        // A genuinely different 2-line color must still fail validation with the extracted CR color.
        $wrongColorCr = str_replace('GREEN BRONZE METALLIC', 'SILVER METALLIC', $topFirstCr);
        try {
            $this->verify($wrongColorCr, 'certificate_of_registration', 'cr-wrong-color.pdf', $vehicle);
            $this->fail('Expected mismatched 2-line CR color to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Color not matched.', $exception->errors()['certificate_of_registration']);
        }
    }

    public function test_inline_color_does_not_duplicate_identical_next_line_while_preserving_validations(): void
    {
        $vehicle = [
            ...self::VEHICLE,
            'color' => 'Titanium Gray Metallic',
        ];

        $crText = self::CR_TEXT."\nCOLOR: TITANIUM GRAY METALLIC\nTITANIUM GRAY METALLIC\nTYPE OF FUEL\nGAS";
        $fields = app(RegistrationDocumentVerification::class)->extractFields($crText);
        $this->assertSame(['TITANIUM GRAY METALLIC'], $fields['color']);

        // Matching color passes without being doubled.
        $this->verify($crText, 'certificate_of_registration', 'cr-titanium.pdf', $vehicle);

        // Mismatched color still triggers Color not matched.
        try {
            $this->verify($crText, 'certificate_of_registration', 'cr-titanium.pdf', [...$vehicle, 'color' => 'Pearl White']);
            $this->fail('Expected mismatched color to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Color not matched.', $exception->errors()['certificate_of_registration']);
        }
    }

    public function test_scanned_image_or_handles_wide_spaced_color_semicolons_and_qr_noise(): void
    {
        $orWideColor = "OFFICIAL RECEIPT\nRECEIVED FROM (Last Name, First Name Middle Name)\n21+\nDELA CRUZ, JUAN SANTOS\nADDRESS (No. Street, Barangay, Municipality, Zip Code, Province)\n123 Rizal St, Cebu City\nPlate No: ABC 1234\nFile No: 133626008687478\nColor:               WHITE\nYear Model; 2026";
        $fields = app(RegistrationDocumentVerification::class)->extractFields($orWideColor);
        $this->assertSame(['DELA CRUZ, JUAN SANTOS'], $fields['customer'] ?? []);
        $this->assertSame(['WHITE'], $fields['color'] ?? []);

        $orSemicolonColor = "OFFICIAL RECEIPT\nRECEIVED FROM (Last Name, First Name Middle Name)\nDELA CRUZ, JUAN SANTOS\nADDRESS (No. Street, Barangay, Municipality, Zip Code, Province)\n123 Rizal St, Cebu City\nPlate No: ABC 1234\nFile No: 133626008687478\nColor; METEOROID GRAY\nYear Model: 2026";
        $semiFields = app(RegistrationDocumentVerification::class)->extractFields($orSemicolonColor);
        $this->assertSame(['METEOROID GRAY'], $semiFields['color'] ?? []);

        try {
            $this->verify($orSemicolonColor, 'official_receipt', 'or-fault.jpg', [
                ...self::VEHICLE,
                'color' => 'METEOROID GRAY METALLIC',
            ]);
            $this->fail('Expected semicolon-delimited mismatched OR color to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Color not matched.', $exception->errors()['official_receipt']);
        }
    }

    public function test_or_inline_and_trailing_qr_noise_does_not_corrupt_customer_or_address_on_pdf_or_image(): void
    {
        $vehicle = [
            ...self::VEHICLE,
            'customer' => 'ARISTON BUENAFLOR GONZALES',
            'plate_assignment' => 'NHX 4187',
            'mv_file_no' => '133626008964641',
            'color' => 'GREY',
            'address' => '6-B San Roque St Jonaville Subd, Nagkaisang Nayon, Quezon City, 1125, Metro Manila, Second District',
        ];

        $orWithQrNoise = implode("\n", [
            'OFFICIAL RECEIPT     1336-000001081110',
            'RECEIVED FROM (Last Name, First Name Middle Name)                                           "',
            'GONZALES, ARISTON BUENAFLOR                                      a;        a        ;',
            'ADDRESS (No. Street, Barangay, Municipality, Zip Code, Province)            a       A       be :',
            '6-B San Roque St Jonaville Subd, Nagkaisang Nayon, Quezon         a  A  be :',
            'City, 1125, Metro Manila, Second District',
            'TIN (Tax Identification Number)',
            'Plate No: NHX 4187',
            'File No: 133626008964641',
            'Color: GREY',
        ]);

        $fields = app(RegistrationDocumentVerification::class)->extractFields($orWithQrNoise);
        $this->assertSame(['GONZALES, ARISTON BUENAFLOR'], $fields['customer'] ?? []);
        $this->assertSame(
            ['6-B San Roque St Jonaville Subd, Nagkaisang Nayon, Quezon City, 1125, Metro Manila, Second District'],
            $fields['address'] ?? []
        );

        // Both PDF and JPG validation paths must pass cleanly.
        $this->verify($orWithQrNoise, 'official_receipt', 'ARISTON GONZALES OR.pdf', $vehicle);
        $reader = $this->mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->andReturn($orWithQrNoise);
        app(RegistrationDocumentVerification::class)->validateDocument(__FILE__, 'image/jpeg', 'ARISTON GONZALES OR.jpg', 'official_receipt', $vehicle, 'official_receipt');

        // A genuinely whited-out middle/first name separated by a wide gap must still fail validation.
        $whitedOutNameOr = str_replace(
            'GONZALES, ARISTON BUENAFLOR                                      a;        a        ;',
            'GONZALES,               BUENAFLOR',
            $orWithQrNoise
        );
        try {
            $this->verify($whitedOutNameOr, 'official_receipt', 'ARISTON GONZALES OR.jpg', $vehicle);
            $this->fail('Expected whited-out customer name to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Customer name not matched.', $exception->errors()['official_receipt']);
        }

        // A completely blank whited-out customer name with only QR punctuation must still fail validation.
        $blankNameOr = str_replace(
            "GONZALES, ARISTON BUENAFLOR                                      a;        a        ;\n",
            '',
            $orWithQrNoise
        );
        try {
            $this->verify($blankNameOr, 'official_receipt', 'ARISTON GONZALES OR.pdf', $vehicle);
            $this->fail('Expected blank customer name with QR quote noise to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Customer name not matched.', $exception->errors()['official_receipt']);
        }
    }

    public function test_pdf_and_image_use_separate_validation_functions(): void
    {
        $plainCr = preg_replace('/^CERTIFICATE OF REGISTRATION\R/u', '', self::CR_TEXT);
        $plainOr = preg_replace('/^OFFICIAL RECEIPT[^\n]*\R/u', '', self::OR_TEXT);

        // PDF validation checks placed character fields against the system without requiring the visual template banner.
        $reader = $this->mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->andReturn($plainCr);
        app(RegistrationDocumentVerification::class)->validateDocument(
            __FILE__, 'application/pdf', 'cr.pdf', 'certificate_of_registration', self::VEHICLE, 'certificate_of_registration'
        );

        $reader2 = $this->mock(RegistrationDocumentText::class);
        $reader2->shouldReceive('extract')->andReturn($plainOr);
        app(RegistrationDocumentVerification::class)->validateDocument(
            __FILE__, 'application/pdf', 'or.pdf', 'official_receipt', self::VEHICLE, 'official_receipt'
        );

        // PDF validation still rejects mismatched character values against the system.
        $wrongCustomerCr = str_replace(self::VEHICLE['customer'], 'OTHER CUSTOMER', $plainCr);
        $reader3 = $this->mock(RegistrationDocumentText::class);
        $reader3->shouldReceive('extract')->andReturn($wrongCustomerCr);
        try {
            app(RegistrationDocumentVerification::class)->validateDocument(
                __FILE__, 'application/pdf', 'cr.pdf', 'certificate_of_registration', self::VEHICLE, 'certificate_of_registration'
            );
            $this->fail('PDF validation accepted a wrong customer name.');
        } catch (ValidationException $exception) {
            $this->assertContains('Customer name not matched.', $exception->errors()['certificate_of_registration']);
        }

        // Image validation remains untouched and still requires the OR/CR title.
        $reader4 = $this->mock(RegistrationDocumentText::class);
        $reader4->shouldReceive('extract')->andReturn($plainCr);
        try {
            app(RegistrationDocumentVerification::class)->validateDocument(
                __FILE__, 'image/jpeg', 'cr.jpg', 'certificate_of_registration', self::VEHICLE, 'certificate_of_registration'
            );
            $this->fail('Untouched image validation should still require the CR title.');
        } catch (ValidationException $exception) {
            $this->assertContains('Certificate of Registration not matched.', $exception->errors()['certificate_of_registration']);
        }

        // PDF validation still rejects an OR uploaded in the CR slot.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate of Registration not matched.');
        $this->verify(self::OR_TEXT, 'certificate_of_registration', 'or-in-cr-slot.pdf');
    }

    public function test_pdf_validation_rejects_scribbled_plate_characters_without_altering_image_validation(): void
    {
        $scribbledPlateCr = str_replace('NJG 7837', 'GNV 64%b».', self::CR_TEXT);
        $reader = $this->mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->andReturn($scribbledPlateCr);

        try {
            app(RegistrationDocumentVerification::class)->validateDocument(
                __FILE__,
                'application/pdf',
                'scribbled-cr.pdf',
                'certificate_of_registration',
                self::VEHICLE,
                'certificate_of_registration'
            );
            $this->fail('Expected scribbled PDF plate characters to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertContains('Plate no. not clear.', $exception->errors()['certificate_of_registration'] ?? []);
        }
    }

    private function verify(string $text, string $type, string $filename, array $vehicle = self::VEHICLE): void
    {
        $reader = $this->mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->andReturn($text);
        app(RegistrationDocumentVerification::class)->validateDocument(__FILE__, 'application/pdf', $filename, $type, $vehicle, $type);
    }
}
