<?php

namespace Tests\Feature;

use App\Services\RegistrationDocumentImage;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use App\Services\RegistrationIdentifierOcr;
use Tests\TestCase;

class RegistrationDocumentImageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/registration-image-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_small_scans_are_enlarged_and_grayscaled_without_changing_the_original(): void
    {
        $path = $this->image(400, 600);
        $hash = hash_file('sha256', $path);
        $output = app(RegistrationDocumentImage::class)->prepare($path, $this->directory.'/prepared.png');
        $this->assertSame([1200, 1800], array_slice(getimagesize($output), 0, 2));
        $this->assertSame($hash, hash_file('sha256', $path));
        $image = imagecreatefrompng($output);
        $pixel = imagecolorsforindex($image, imagecolorat($image, 20, 20));
        $this->assertSame($pixel['red'], $pixel['green']);
        $this->assertSame($pixel['red'], $pixel['blue']);
        imagedestroy($image);
    }

    public function test_uncertain_chassis_is_read_from_its_own_cell_and_never_replaced_with_the_vin(): void
    {
        $original = 'MRH123OABC4567890';
        $vin = 'MRH1230ABC4567890';
        $actualCell = 'MRH1230ABC4567899';
        $text = "CERTIFICATE OF REGISTRATION\nENGINE NO.    CHASSIS NO.    VIN\nENGINE123456    {$original}    {$vin}\nFILE NO.";
        $tsv = $this->identifierTable($original, 30, $vin);
        $reads = 0;
        $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
            function ($crop, $mode, $identifiers) use (&$reads, $actualCell) {
                $reads++;
                $this->assertSame(7, $mode);
                $this->assertTrue($identifiers);
                // The crop includes only the chassis value and a small white border.
                $this->assertSame([286, 77], array_slice(getimagesize($crop), 0, 2));

                return $actualCell;
            });
        $this->assertSame(1, $reads);
        $this->assertStringContainsString("ENGINE123456    {$actualCell}    {$vin}", $result);
        $this->assertStringNotContainsString($original, $result);
    }

    public function test_confident_but_different_chassis_remains_different_from_the_vin(): void
    {
        $original = 'MRH1230ABC4567899';
        $vin = 'MRH1230ABC4567890';
        $text = "CERTIFICATE OF REGISTRATION\n{$original}    {$vin}";
        $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text,
            $this->identifierTable($original, 95, $vin), $this->directory, function () {
                $this->fail('A confident field must not be replaced using another column.');
            });
        $this->assertSame($text, $result);
    }

    public function test_receipt_title_is_added_only_when_the_printed_title_crop_is_recognized(): void
    {
        $text = "RECEIVED FROM\nDELA CRUZ, JUAN\nADDRESS\n123 SAMPLE STREET";
        $tsv = $this->word('RECEIVED', 200, 500, 100, 20, 95)."\n".$this->word('FROM', 310, 500, 50, 20, 95);
        foreach (['OFFICIAL RECEIPT' => true, 'Unreadable title' => false] as $read => $accepted) {
            $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
                function ($crop, $mode, $identifiers) use ($read) {
                    $this->assertSame(6, $mode);
                    $this->assertFalse($identifiers);
                    $this->assertFileExists($crop);

                    return $read;
                });
            $this->assertSame($accepted ? "OFFICIAL RECEIPT\n".$text : $text, $result);
        }
    }

    public function test_multiline_cr_color_is_reread_from_its_own_table_cell(): void
    {
        $text = "CERTIFICATE OF REGISTRATION\nPASSENGER CAPACITY      COLOR      TYPE OF FUEL\n7      sage pen ge      GAS\nSERIES      GROSS WEIGHT\nBR-V VX CVT      1850";
        $tsv = implode("\n", [
            $this->word('COLOR', 300, 500, 90, 40, 95),
            $this->word('TYPE', 600, 502, 60, 20, 95),
            $this->word('FUEL', 700, 501, 60, 20, 95),
            $this->word('sage', 330, 540, 60, 55, 25),
            $this->word('pen', 400, 545, 60, 50, 25),
            $this->word('ge', 480, 542, 60, 52, 30),
            $this->word('GAS', 620, 550, 60, 25, 95),
            $this->word('SERIES', 300, 630, 90, 40, 95),
        ]);
        $reads = 0;
        $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
            function ($crop, $mode, $identifiers) use (&$reads) {
                $reads++;
                $this->assertSame(6, $mode);
                $this->assertFalse($identifiers);
                $this->assertFileExists($crop);

                return "PREMIUM OPAL WHITE\nSILVER PEARL";
            });
        $this->assertSame(1, $reads);
        $this->assertStringContainsString('7      PREMIUM OPAL WHITE SILVER PEARL      GAS', $result);
        $this->assertStringContainsString('BR-V VX CVT      1850', $result);
    }

    public function test_two_line_cr_color_split_across_columns_is_bound_inline_to_color_heading(): void
    {
        $text = "CERTIFICATE OF REGISTRATION\nPASSENGER CAPACITY      COLOR      TYPE OF FUEL      CLASSIFICATION\n7      GREEN BRONZE METALLIC      GAS      PRIVATE - (PVT)\nWITH BLACK ROOF\nSERIES      GROSS WEIGHT\nXPANDER CROSS 1.5G 2WD      1840";
        $tsv = implode("\n", [
            $this->word('COLOR', 300, 500, 90, 20, 95),
            $this->word('TYPE', 650, 502, 60, 20, 95),
            $this->word('FUEL', 750, 501, 60, 20, 95),
            $this->word('GREEN', 305, 530, 80, 22, 95),
            $this->word('BRONZE', 390, 530, 90, 22, 95),
            $this->word('METALLIC', 485, 530, 110, 22, 95),
            $this->word('WITH', 340, 560, 60, 22, 95),
            $this->word('BLACK', 410, 560, 80, 22, 95),
            $this->word('ROOF', 495, 560, 70, 22, 95),
            $this->word('GAS', 680, 545, 60, 25, 95),
            $this->word('SERIES', 300, 620, 90, 20, 95),
        ]);

        $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
            fn () => "GREEN BRONZE METALLIC\nWITH BLACK ROOF");

        $fields = app(RegistrationDocumentVerification::class)->extractFields($result);
        $this->assertSame(['GREEN BRONZE METALLIC WITH BLACK ROOF'], $fields['color'] ?? []);

        // Also verify when full-page OCR missed the color cell words completely.
        $emptyCellText = "CERTIFICATE OF REGISTRATION\nPASSENGER CAPACITY      COLOR      TYPE OF FUEL      CLASSIFICATION\n7\nSERIES      GROSS WEIGHT\nXPANDER CROSS 1.5G 2WD      1840";
        $emptyCellTsv = implode("\n", [
            $this->word('COLOR', 300, 500, 90, 20, 95),
            $this->word('TYPE', 650, 502, 60, 20, 95),
            $this->word('SERIES', 300, 620, 90, 20, 95),
        ]);

        $emptyResult = app(RegistrationDocumentImage::class)->refine($this->image(), $emptyCellText, $emptyCellTsv, $this->directory,
            fn () => "GREEN BRONZE METALLIC\nWITH BLACK ROOF");

        $emptyFields = app(RegistrationDocumentVerification::class)->extractFields($emptyResult);
        $this->assertSame(['GREEN BRONZE METALLIC WITH BLACK ROOF'], $emptyFields['color'] ?? []);
    }

    public function test_fractured_cr_color_header_row_still_binds_color_inline_without_bypassing_blank_cells(): void
    {
        // Scanned CR PDFs can fracture PASSENGER CAPACITY / COLOR / TYPE OF FUEL / CLASSIFICATION
        // onto separate lines while keeping values on a single lower row.
        $text = "CERTIFICATE OF REGISTRATION\nPASSENGER CAPACITY\n\nCOLOR\n\nTYPE OF FUEL\n\nCLASSIFICATION\n\n5      GREY      ELECTRIC      PRIVATE - (PVT)\nBODY TYPE      SERIES      GROSS WEIGHT\nHATCHBACK      EX2 PRO      2205";
        $tsv = implode("\n", [
            $this->word('COLOR', 300, 500, 90, 20, 95),
            $this->word('TYPE', 650, 502, 60, 20, 95),
            $this->word('FUEL', 750, 501, 60, 20, 95),
            $this->word('GREY', 340, 540, 70, 22, 95),
            $this->word('ELECTRIC', 680, 540, 110, 22, 95),
            $this->word('SERIES', 300, 620, 90, 20, 95),
        ]);

        $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
            fn () => 'GREY');

        $fields = app(RegistrationDocumentVerification::class)->extractFields($result);
        $this->assertSame(['GREY'], $fields['color'] ?? []);

        // When the cropped COLOR cell is blank/whited-out, nothing is bound and validation still sees color as missing.
        $blankResult = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
            fn () => '');

        $blankFields = app(RegistrationDocumentVerification::class)->extractFields($blankResult);
        $this->assertArrayHasKey('color', $blankFields);
        $this->assertSame([], $blankFields['color']);
    }

    public function test_missing_faint_color_heading_and_or_qr_noise_customer_are_recovered(): void
    {
        $crText = "CERTIFICATE OF REGISTRATION\nPASSENGER CAPACITY      TYPE OF FUEL      CLASSIFICATION\n5      GREEN      ELECTRIC      PRIVATE - (PVT)\nBODY TYPE      SERIES      GROSS WEIGHT      NET WEIGHT\nWAGON      J5 EV MAX      2185      N/A";
        $crTsv = implode("\n", [
            $this->word('PASSENGER', 100, 500, 120, 20, 95),
            $this->word('TYPE', 700, 500, 60, 20, 95),
            $this->word('FUEL', 780, 500, 60, 20, 95),
            $this->word('SERIES', 380, 620, 90, 20, 95),
        ]);

        // Recover printed color when COLOR heading was dropped by full-page OCR.
        $call = 0;
        $recoveredCr = app(RegistrationDocumentImage::class)->refine($this->image(), $crText, $crTsv, $this->directory,
            function () use (&$call): string {
                return ++$call === 1 ? 'COLOR' : 'GREEN';
            });
        $fields = app(RegistrationDocumentVerification::class)->extractFields($recoveredCr);
        $this->assertSame(['GREEN'], $fields['color'] ?? []);

        // When COLOR heading is confirmed on the form but color value was whited out, emit empty color so validation catches it.
        $call2 = 0;
        $whitedOutCr = app(RegistrationDocumentImage::class)->refine($this->image(), $crText, $crTsv, $this->directory,
            function () use (&$call2): string {
                return ++$call2 === 1 ? 'COLOR' : 'cl]';
            });
        $blankFields = app(RegistrationDocumentVerification::class)->extractFields($whitedOutCr);
        $this->assertArrayHasKey('color', $blankFields);
        $this->assertSame([], $blankFields['color']);

        // Recover bold underlined OR customer name even when QR noise (`"`) sits between RECEIVED FROM and ADDRESS.
        $orText = "OFFICIAL RECEIPT\nRECEIVED FROM (Last Name, First Name Middle Name)\n\"\nADDRESS (No. Street, Barangay)\n123 Main St";
        $orTsv = implode("\n", [
            $this->word('RECEIVED', 100, 300, 110, 20, 95),
            $this->word('ADDRESS', 100, 420, 110, 20, 95),
        ]);
        $recoveredOr = app(RegistrationDocumentImage::class)->refine($this->image(), $orText, $orTsv, $this->directory,
            fn (): string => 'GONZALES, ARISTON BUENAFLOR');
        $orFields = app(RegistrationDocumentVerification::class)->extractFields($recoveredOr);
        $this->assertSame(['GONZALES, ARISTON BUENAFLOR'], $orFields['customer'] ?? []);
    }

    public function test_or_right_column_qr_code_tokens_are_stripped_from_header_without_weakening_whited_out_name_checks(): void
    {
        $orText = implode("\n", [
            'Field Office: MANDALUYONG DISTRICT OFFICE       TIN: 000865491001',
            'Office Code: 1336                               Date: 10/20/2026 2:01 PM',
            'OFFICIAL RECEIPT     1336-000001081110                        Rea]',
            'RECEIVED FROM (Last Name, First Name Middle Name)                                           "',
            'GONZALES, ARISTON BUENAFLOR                                      a;        a        ;',
            'ADDRESS (No. Street, Barangay, Municipality, Zip Code, Province)            a       A       be :',
            'Pius        J',
            '',
            '6-B San Roque St Jonaville Subd, Nagkaisang Nayon, Quezon',
            'City, 1125, Metro Manila, Second District',
            'TIN (Tax Identification Number)   LTO Client ID / LTO BUSINESS ID',
            'Plate No: NHX 4187',
            'File No: 133626008964641',
            'Color: GREY',
        ]);

        $orTsv = implode("\n", [
            $this->wordAtLine('TIN:', 780, 330, 35, 14, 95, 1),
            $this->wordAtLine('Date:', 780, 360, 42, 14, 95, 2),
            $this->wordAtLine('OFFICIAL', 230, 400, 90, 18, 95, 3),
            $this->wordAtLine('RECEIPT', 330, 400, 90, 18, 95, 3),
            $this->wordAtLine('1336-000001081110', 460, 400, 180, 18, 95, 3),
            $this->wordAtLine('Rea]', 868, 396, 170, 20, 21, 3),
            $this->wordAtLine('RECEIVED', 230, 455, 95, 14, 95, 4),
            $this->wordAtLine('FROM', 330, 455, 55, 14, 95, 4),
            $this->wordAtLine('(Last', 390, 455, 45, 14, 95, 4),
            $this->wordAtLine('Name,', 440, 455, 55, 14, 95, 4),
            $this->wordAtLine('First', 500, 455, 45, 14, 95, 4),
            $this->wordAtLine('Name', 550, 455, 50, 14, 95, 4),
            $this->wordAtLine('Middle', 605, 455, 55, 14, 95, 4),
            $this->wordAtLine('Name)', 665, 455, 55, 14, 95, 4),
            $this->wordAtLine('"', 974, 452, 8, 12, 0, 4),
            $this->wordAtLine('GONZALES,', 230, 485, 110, 16, 95, 5),
            $this->wordAtLine('ARISTON', 350, 485, 90, 16, 95, 5),
            $this->wordAtLine('BUENAFLOR', 450, 485, 120, 16, 95, 5),
            $this->wordAtLine('a;', 872, 478, 22, 16, 25, 5),
            $this->wordAtLine('a', 952, 478, 10, 16, 49, 5),
            $this->wordAtLine(';', 1016, 478, 8, 16, 75, 5),
            $this->wordAtLine('ADDRESS', 230, 525, 85, 14, 95, 6),
            $this->wordAtLine('(No.', 320, 525, 35, 14, 95, 6),
            $this->wordAtLine('Street,', 360, 525, 60, 14, 95, 6),
            $this->wordAtLine('Barangay,', 425, 525, 80, 14, 95, 6),
            $this->wordAtLine('Municipality,', 510, 525, 100, 14, 95, 6),
            $this->wordAtLine('Zip', 615, 525, 30, 14, 95, 6),
            $this->wordAtLine('Code,', 650, 525, 45, 14, 95, 6),
            $this->wordAtLine('Province)', 700, 525, 72, 14, 95, 6),
            $this->wordAtLine('a', 868, 505, 25, 18, 31, 6),
            $this->wordAtLine('A', 952, 538, 12, 18, 53, 6),
            $this->wordAtLine('be', 1016, 526, 18, 18, 58, 6),
            $this->wordAtLine(':', 1038, 538, 6, 18, 43, 6),
            $this->wordAtLine('Pius', 896, 550, 52, 18, 57, 7),
            $this->wordAtLine('J', 1034, 552, 10, 18, 50, 7),
            $this->wordAtLine('6-B', 230, 555, 35, 16, 95, 8),
            $this->wordAtLine('Quezon', 750, 555, 74, 16, 95, 8),
            $this->wordAtLine('TIN', 230, 615, 35, 14, 95, 9),
        ]);

        $refined = app(RegistrationDocumentImage::class)->refine($this->image(), $orText, $orTsv, $this->directory, fn (): string => '');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($refined);

        $this->assertSame(['GONZALES, ARISTON BUENAFLOR'], $fields['customer'] ?? []);
        $this->assertSame(
            ['6-B San Roque St Jonaville Subd, Nagkaisang Nayon, Quezon City, 1125, Metro Manila, Second District'],
            $fields['address'] ?? []
        );
        $this->assertSame(['NHX 4187'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['133626008964641'], $fields['mv_file_no'] ?? []);
        $this->assertSame(['GREY'], $fields['color'] ?? []);

        // Genuine whited-out customer name inside the left text column must remain untouched.
        $whitedOutOr = str_replace(
            'GONZALES, ARISTON BUENAFLOR                                      a;        a        ;',
            'ROJAS,               LAGANG                                      a;        a        ;',
            $orText
        );
        $whitedOutTsv = str_replace(
            [
                $this->wordAtLine('GONZALES,', 230, 485, 110, 16, 95, 5),
                $this->wordAtLine('ARISTON', 350, 485, 90, 16, 95, 5),
                $this->wordAtLine('BUENAFLOR', 450, 485, 120, 16, 95, 5),
            ],
            [
                $this->wordAtLine('ROJAS,', 230, 485, 80, 16, 95, 5),
                '',
                $this->wordAtLine('LAGANG', 450, 485, 90, 16, 95, 5),
            ],
            $orTsv
        );

        $refinedWhitedOut = app(RegistrationDocumentImage::class)->refine($this->image(), $whitedOutOr, $whitedOutTsv, $this->directory, fn (): string => '');
        $whitedOutFields = app(RegistrationDocumentVerification::class)->extractFields($refinedWhitedOut);
        $this->assertSame(['ROJAS,               LAGANG'], $whitedOutFields['customer'] ?? []);
    }

    public function test_crooked_or_split_payment_details_blocks_bind_row_aligned_values(): void
    {
        $orText = "OFFICIAL RECEIPT\nRECEIVED FROM (Last Name, First Name Middle Name)\nGONZALES, ARISTON BUENAFLOR\nADDRESS\n6-B San Roque St, Quezon City\nPAYMENT DETAILS    BREAKDOWN OF PAYMENT\nPlate No:\nFile No:\nColor:\nYear Model:\nNHX 4187\n133626008964641\nGREY\n2026";
        $orTsv = implode("\n", [
            $this->word('Plate', 200, 700, 70, 28, 95),
            $this->word('No:', 280, 702, 45, 26, 95),
            $this->word('NHX', 360, 702, 70, 26, 95),
            $this->word('4187', 440, 702, 80, 26, 95),
            $this->word('File', 250, 745, 45, 20, 95),
            $this->word('No:', 300, 745, 40, 20, 95),
            $this->word('133626008964641', 360, 746, 180, 20, 95),
            $this->word('Color:', 260, 840, 60, 20, 95),
            $this->word('GREY', 360, 841, 60, 20, 95),
            $this->word('Year', 250, 880, 50, 20, 95),
            $this->word('Cost', 700, 700, 50, 20, 95),
            $this->word('MVUC', 700, 745, 65, 20, 95),
            $this->word('PHP', 900, 745, 50, 20, 95),
        ]);

        $refined = app(RegistrationDocumentImage::class)->refine($this->image(), $orText, $orTsv, $this->directory, fn (): string => '');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($refined);

        $this->assertSame(['NHX 4187'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['133626008964641'], $fields['mv_file_no'] ?? []);
        $this->assertSame(['GREY'], $fields['color'] ?? []);

        // Blank whited-out color row must remain empty and never absorb right-hand payment column text.
        $blankColorTsv = str_replace($this->word('GREY', 360, 841, 60, 20, 95), $this->word('PHP', 720, 841, 50, 20, 95), $orTsv);
        $refinedBlank = app(RegistrationDocumentImage::class)->refine($this->image(), $orText, $blankColorTsv, $this->directory, fn (): string => '');
        $blankFields = app(RegistrationDocumentVerification::class)->extractFields($refinedBlank);
        $this->assertSame([], $blankFields['color'] ?? []);
    }

    public function test_prepare_deskews_tilted_scan_and_leaves_straight_scan_unrotated(): void
    {
        $im = imagecreatetruecolor(800, 1000);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 20, 20, 20);
        imagefill($im, 0, 0, $white);
        for ($y = 140; $y <= 860; $y += 60) {
            imagefilledrectangle($im, 100, $y, 700, $y + 3, $black);
        }
        $straightPath = $this->directory.'/straight-grid.png';
        imagepng($im, $straightPath);

        $tilted = imagerotate($im, -4.5, $white);
        imagedestroy($im);
        $tiltedPath = $this->directory.'/tilted-grid.png';
        imagepng($tilted, $tiltedPath);
        imagedestroy($tilted);

        $images = app(RegistrationDocumentImage::class);
        $straightOut = $this->directory.'/prepared-straight.png';
        $images->prepare($straightPath, $straightOut);
        $this->assertFalse($images->wasDeskewed($straightOut));

        $tiltedOut = $this->directory.'/prepared-tilted.png';
        $images->prepare($tiltedPath, $tiltedOut);
        $this->assertTrue($images->wasDeskewed($tiltedOut));
    }

    public function test_certificate_title_is_recovered_when_white_on_dark_banner_disappears(): void
    {
        $text = "PLATE NO.    ENGINE NO.    CHASSIS NO.    VIN\nNNZ 7907    ENGINE123456    MRH1230ABC4567890    MRH1230ABC4567890\nFILE NO.";
        $tsv = implode("\n", [
            $this->word('PLATE', 100, 400, 60, 15, 95),
            $this->word('ENGINE', 300, 400, 80, 15, 95),
            $this->word('CHASSIS', 600, 400, 90, 15, 95),
            $this->word('VIN', 900, 400, 30, 15, 95),
            $this->word('FILE', 100, 480, 40, 15, 95),
            $this->word('ENGINE123456', 340, 440, 130, 25, 95),
            $this->word('MRH1230ABC4567890', 630, 440, 230, 25, 95),
            $this->word('MRH1230ABC4567890', 950, 440, 220, 25, 95),
        ]);
        foreach (['CERTIFICATE OF REGISTRATION' => true, 'Unreadable header' => false] as $read => $accepted) {
            $result = app(RegistrationDocumentImage::class)->refine($this->image(), $text, $tsv, $this->directory,
                function ($crop, $mode, $identifiers) use ($read) {
                    $this->assertSame(6, $mode);
                    $this->assertFalse($identifiers);
                    $this->assertFileExists($crop);

                    return $read;
                });
            $this->assertSame($accepted ? "CERTIFICATE OF REGISTRATION\n".$text : $text, $result);
        }
    }

    public function test_high_confidence_confusable_identifiers_are_reread_from_their_own_cells_and_fractured_rows_stay_aligned(): void
    {
        $image = $this->inkedImage(1200, 1600, [
            [330, 435, 190, 20],
            [630, 435, 220, 20],
        ]);
        // Fractured layout where PLATE NO. moved off the ENGINE NO. / CHASSIS NO. / VIN line.
        $text = "CERTIFICATE OF REGISTRATION\nPLATE NO.\n\nENGINE NO.      CHASSIS NO.      VIN\nNNZ 7907      BHE15MFZT9800013640      LB3KX15G1V3009814      LB3KX1SG1VS009814\nFILE NO.\n133626009372608";
        $tsv = implode("\n", [
            $this->word('PLATE', 100, 400, 60, 15, 95),
            $this->word('ENGINE', 300, 400, 80, 15, 95),
            $this->word('CHASSIS', 600, 400, 90, 15, 95),
            $this->word('VIN', 900, 400, 30, 15, 95),
            $this->word('FILE', 100, 480, 40, 15, 95),
            $this->word('NNZ', 120, 440, 45, 22, 95),
            $this->word('7907', 175, 440, 50, 22, 95),
            $this->word('BHE15MFZT9800013640', 330, 440, 190, 20, 91),
            $this->word('LB3KX15G1V3009814', 630, 440, 220, 20, 92),
            $this->word('LB3KX1SG1VS009814', 940, 440, 220, 25, 95),
        ]);

        $renderCalls = 0;
        $renderResponses = [
            $this->fakeHocr('BHE15MFZT9B00013640', 95.0),
            $this->fakeHocr('LB3KX1SG1VS009814', 95.0),
        ];
        $result = app(RegistrationDocumentImage::class)->refine(
            $image,
            $text,
            $tsv,
            $this->directory,
            fn () => '',
            $image,
            function (string $crop, int $mode) use (&$renderCalls, $renderResponses): string {
                $this->assertFileExists($crop);
                $this->assertContains($mode, [6, 7]);
                if ($mode === 6) {
                    return '';
                }

                return $renderResponses[$renderCalls++] ?? '';
            }
        );

        $fields = app(RegistrationDocumentVerification::class)->extractFields($result);
        $this->assertSame(['NNZ 7907'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['BHE15MFZT9B00013640'], $fields['engine_no'] ?? []);
        $this->assertSame(['LB3KX1SG1VS009814'], $fields['chassis_no'] ?? []);
    }

    public function test_small_text_cr_ocr_distinguishes_b_vs_8_and_s_vs_5_vs_3_without_hiding_real_typos(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $fontBold = $this->systemFont(true);
        $fontRegular = $this->systemFont(false);
        if (! is_file($privateTesseract) || $fontBold === null || $fontRegular === null || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Local Tesseract OCR and system TTF fonts are required for end-to-end small-text OCR verification.');
        }

        $cases = [
            'small matching B and S' => [900, 'BHE15MFZT9B00013640', 'LB3KX1SG1VS009814', 'LB3KX1SG1VS009814'],
            'small genuine 8, 5, and 3 typos while VIN stays unchanged' => [1100, 'BHE15MFZT9800013640', 'LB3KX15G1V3009814', 'LB3KX1SG1VS009814'],
            'letter-sandwiched 8 and coupled zeros (S002, X00)' => [1100, 'TZ160XS002T8RFPM6PJ', 'LB3EH1SF7VX004847', 'LB3EH1SF7VX004847'],
            'genuine B typo between letters (TBR) is not converted to 8' => [1100, 'TZ160XS002TBRFPM6PJ', 'LB3EH1SF7VX004847', 'LB3EH1SF7VX004847'],
            'coupled triple zeros after letters and genuine O before double zeros' => [1100, 'BHE15DFNT6UA0001237', 'ABC123O00456789', 'ABC123O00456789'],
        ];

        $reader = app(RegistrationDocumentText::class);
        $verifier = app(RegistrationDocumentVerification::class);
        foreach ($cases as $label => [$width, $engine, $chassis, $vin]) {
            $path = $this->renderSmallTextCr($width, $engine, $chassis, $vin, $fontBold, $fontRegular);
            $text = $reader->extract($path, 'image/jpeg');
            $fields = $verifier->extractFields($text);

            $this->assertSame([$engine], $fields['engine_no'] ?? [], "Engine mismatch on {$label}");
            $this->assertSame([$chassis], $fields['chassis_no'] ?? [], "Chassis mismatch on {$label}");
        }
    }

    public function test_ctc_overlapping_double_emission_of_o_and_zero_is_collapsed_to_one_glyph(): void
    {
        $imagePath = $this->inkedImage(720, 120, [[40, 30, 560, 40]]);
        $source = imagecreatefrompng($imagePath);
        try {
            // Simulate Tesseract 5 CTC emitting an overlapping narrow 'O' (x=281..296) on top of '0' (x=285..310).
            $hocr = "<div class='ocr_page'><span class='ocr_line'><span class='ocrx_word' title='bbox 40 30 660 67; x_wconf 92'>"
                ."<span class='ocrx_cinfo' title='x_bboxes 68 30 97 67; x_conf 99.0'>T</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 99 30 128 67; x_conf 98.8'>Z</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 135 30 149 67; x_conf 99.0'>1</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 160 30 185 67; x_conf 98.9'>6</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 189 30 214 67; x_conf 99.0'>0</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 216 30 249 67; x_conf 98.9'>X</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 252 30 281 67; x_conf 99.0'>S</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 281 30 296 67; x_conf 97.5'>O</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 285 30 310 67; x_conf 92.1'>0</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 314 30 338 67; x_conf 97.3'>0</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 343 30 367 67; x_conf 98.9'>2</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 370 30 400 67; x_conf 98.7'>T</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 403 30 427 67; x_conf 98.2'>8</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 433 30 465 67; x_conf 99.0'>R</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 470 30 495 67; x_conf 98.8'>F</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 500 30 528 67; x_conf 99.0'>P</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 533 30 569 67; x_conf 99.0'>M</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 576 30 600 67; x_conf 98.6'>6</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 606 30 634 67; x_conf 99.0'>P</span>"
                ."<span class='ocrx_cinfo' title='x_bboxes 638 30 658 67; x_conf 98.4'>J</span>"
                .'</span></span></div>';

            $cropIndex = 0;
            $result = app(RegistrationIdentifierOcr::class)->readCell(
                $source,
                [0, 0, 720, 120],
                $this->directory,
                $cropIndex,
                fn (string $crop, int $mode): string => $mode === 7 ? $hocr : ''
            );

            $this->assertSame('TZ160XS002T8RFPM6PJ', $result);
        } finally {
            imagedestroy($source);
        }
    }

    public function test_near_one_x_identifier_cell_does_not_read_out_of_bounds(): void
    {
        // A 318x60 cell with inkHeight=35 produces scale=36/35 (~1.0286), which skips
        // imagescale() (abs(scale - 1.0) <= 0.05) and previously looped past imagesx($im).
        $imagePath = $this->inkedImage(318, 60, [[16, 12, 280, 35]]);
        $source = imagecreatefrompng($imagePath);
        try {
            $cropIndex = 0;
            $result = app(RegistrationIdentifierOcr::class)->readCell(
                $source,
                [0, 0, 318, 60],
                $this->directory,
                $cropIndex,
                fn (string $crop, int $mode): string => $mode === 7 ? $this->fakeHocr('PAEA13RJTSA020867', 96.0) : ''
            );

            $this->assertSame('PAEA13RJTSA020867', $result);
        } finally {
            imagedestroy($source);
        }
    }

    private function fakeHocr(string $word, float $wconf): string
    {
        $spans = [];
        $x = 40;
        foreach (str_split($word) as $char) {
            $spans[] = "<span class='ocrx_cinfo' title='x_bboxes {$x} 30 ".($x + 18)." 64; x_conf 99.0'>{$char}</span>";
            $x += 20;
        }

        return "<div class='ocr_page'><span class='ocr_line'><span class='ocrx_word' title='bbox 40 30 {$x} 64; x_wconf {$wconf}'>".implode('', $spans).'</span></span></div>';
    }

    private function inkedImage(int $width, int $height, array $darkRects): string
    {
        $path = $this->directory.'/inked-'.bin2hex(random_bytes(4)).'.png';
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 248, 248, 248));
        $ink = imagecolorallocate($image, 25, 25, 25);
        foreach ($darkRects as [$x, $y, $w, $h]) {
            imagefilledrectangle($image, $x, $y, $x + $w, $y + $h, $ink);
        }
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function systemFont(bool $bold): ?string
    {
        $candidates = $bold
            ? ['C:/Windows/Fonts/arialbd.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf']
            : ['C:/Windows/Fonts/arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf'];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function renderSmallTextCr(int $targetWidth, string $engine, string $chassis, string $vin, string $fontBold, string $fontRegular): string
    {
        $w = 2400;
        $h = 3394;
        $im = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($im, 250, 250, 250);
        $black = imagecolorallocate($im, 25, 25, 25);
        $grid = imagecolorallocate($im, 60, 60, 60);
        imagefill($im, 0, 0, $white);

        imagettftext($im, 42, 0, 620, 320, $black, $fontBold, 'REPUBLIC OF THE PHILIPPINES');
        imagettftext($im, 54, 0, 480, 460, $black, $fontBold, 'LAND TRANSPORTATION OFFICE');
        imagefilledrectangle($im, 160, 680, 920, 770, $black);
        imagettftext($im, 28, 0, 195, 738, $white, $fontBold, 'CERTIFICATE OF REGISTRATION');

        $left = 160;
        $right = 2240;
        $colW = 520;
        foreach ([820, 970, 1120, 1270, 1420] as $ry) {
            imageline($im, $left, $ry, $right, $ry, $grid);
        }
        foreach ([0, 1, 2, 3, 4] as $ci) {
            $cx = $left + $ci * $colW;
            imageline($im, $cx, 820, $cx, 1420, $grid);
        }

        imagettftext($im, 19, 0, $left + 14, 855, $black, $fontRegular, 'PLATE NO.');
        imagettftext($im, 19, 0, $left + $colW + 14, 855, $black, $fontRegular, 'ENGINE NO.');
        imagettftext($im, 19, 0, $left + $colW * 2 + 14, 855, $black, $fontRegular, 'CHASSIS NO.');
        imagettftext($im, 19, 0, $left + $colW * 3 + 14, 855, $black, $fontRegular, 'VIN');

        imagettftext($im, 32, 0, $left + 120, 932, $black, $fontBold, 'NNZ 7907');
        imagettftext($im, 22, 0, $left + $colW + 38, 930, $black, $fontBold, $engine);
        imagettftext($im, 22, 0, $left + $colW * 2 + 52, 930, $black, $fontBold, $chassis);
        imagettftext($im, 31, 0, $left + $colW * 3 + 16, 932, $black, $fontBold, $vin);

        imagettftext($im, 19, 0, $left + 14, 1005, $black, $fontRegular, 'FILE NO.');
        imagettftext($im, 19, 0, $left + $colW + 14, 1005, $black, $fontRegular, 'VEHICLE TYPE');
        imagettftext($im, 19, 0, $left + $colW * 2 + 14, 1005, $black, $fontRegular, 'VEHICLE CATEGORY');
        imagettftext($im, 19, 0, $left + $colW * 3 + 14, 1005, $black, $fontRegular, 'MAKE/BRAND');
        imagettftext($im, 30, 0, $left + 40, 1080, $black, $fontBold, '133626009372608');
        imagettftext($im, 19, 0, $left + 14, 1460, $black, $fontRegular, "OWNER'S NAME");
        imagettftext($im, 28, 0, $left + 20, 1540, $black, $fontBold, 'ASAEL JHEEJ MANLOIR ALABANZA DUMAGUING');

        imagefilter($im, IMG_FILTER_GAUSSIAN_BLUR);
        $targetHeight = (int) round($h * ($targetWidth / $w));
        $scaled = imagecreatetruecolor($targetWidth, $targetHeight);
        imagecopyresampled($scaled, $im, 0, 0, 0, 0, $targetWidth, $targetHeight, $w, $h);
        imagedestroy($im);

        $path = $this->directory.'/synthetic-cr-'.bin2hex(random_bytes(4)).'.jpg';
        imagejpeg($scaled, $path, 78);
        imagedestroy($scaled);

        return $path;
    }

    private function identifierTable(string $chassis, int $confidence, string $vin): string
    {
        return implode("\n", [
            $this->word('ENGINE', 300, 400, 80, 15, 95),
            $this->word('CHASSIS', 600, 400, 90, 15, 95),
            $this->word('VIN', 900, 400, 30, 15, 95),
            $this->word('FILE', 100, 480, 40, 15, 95),
            $this->word('ENGINE123456', 340, 440, 130, 25, 95),
            $this->word($chassis, 630, 440, 230, 25, $confidence),
            $this->word($vin, 950, 440, 220, 25, 95),
        ]);
    }

    private function word(string $text, int $x, int $y, int $w, int $h, int $confidence): string
    {
        return implode("\t", [5, 1, 1, 1, 1, 1, $x, $y, $w, $h, $confidence, $text]);
    }

    private function wordAtLine(string $text, int $x, int $y, int $w, int $h, int $confidence, int $line): string
    {
        return implode("\t", [5, 1, 1, 1, $line, 1, $x, $y, $w, $h, $confidence, $text]);
    }

    private function image(int $width = 1200, int $height = 1600): string
    {
        $path = $this->directory.'/scan.png';
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 180, 200, 220));
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }
}
