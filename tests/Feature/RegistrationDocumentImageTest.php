<?php

namespace Tests\Feature;

use App\Services\RegistrationDocumentImage;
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
