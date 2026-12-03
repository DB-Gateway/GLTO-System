<?php

namespace Tests\Feature;

use App\Exceptions\RegistrationOverrideRequired;
use App\Models\VehicleRegistrationDocument;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationDocumentOverrideTest extends TestCase
{
    private const VEHICLE = [
        'customer' => 'SAMPLE CUSTOMER', 'engine_no' => 'ENGINE123', 'chassis_no' => 'CHASSIS123',
        'mv_file_no' => '123456789', 'plate_assignment' => 'ABC 1234',
        'address' => '10 SAMPLE STREET, MAKATI CITY', 'model' => 'OLD MODEL', 'color' => 'WHITE',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')
            ->andReturnUsing(fn ($path) => file_get_contents($path));
    }

    public function test_checks_single_document_independently(): void
    {
        $result = $this->verification()->validateFiles(['official_receipt' => $this->file('official_receipt')], self::VEHICLE);
        $this->assertSame([], $result);
    }

    #[DataProvider('documentMismatches')]
    public function test_each_readable_mismatch_needs_confirmation_for_either_document(string $type, string $field, string $value): void
    {
        $files = $this->pair();
        $files[$type] = $this->file($type, [$field => $value]);
        try {
            $this->verification()->validateFiles($files, self::VEHICLE, 'documents.');
            $this->fail('A mismatch was accepted without confirmation.');
        } catch (RegistrationOverrideRequired $exception) {
            $this->assertSame([[
                'field' => $field, 'label' => RegistrationDocumentVerification::FIELDS[$field],
                'current' => self::VEHICLE[$field], 'proposed' => $value, 'document_type' => $type,
            ]], $exception->mismatches);
            $this->assertArrayHasKey('documents.'.$type, $exception->errors());
            $request = Request::create('/registration', server: ['HTTP_ACCEPT' => 'application/json']);
            $response = $exception->render($request)->getData(true);
            $this->assertTrue($response['mismatch_required']);
            $this->assertSame($exception->mismatches, $response['mismatches']);
            $this->assertArrayNotHasKey('overrides', $response);
        }
        $this->assertSame([], $this->verification()->validateFiles($files, self::VEHICLE, mismatchAcknowledged: true));
    }

    public static function documentMismatches(): array
    {
        $cases = [];
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            foreach ([
                'customer' => 'OTHER CUSTOMER', 'engine_no' => 'OTHERENGINE', 'chassis_no' => 'OTHERCHASSIS',
                'color' => 'BLUE',
            ] as $field => $value) {
                $cases[$type.' '.$field] = [$type, $field, $value];
            }
        }

        return $cases;
    }

    public function test_both_or_and_cr_differences_are_reported_without_preferring_the_cr(): void
    {
        $files = [
            'official_receipt' => $this->file('official_receipt', ['engine_no' => 'ORENGINE999', 'color' => 'GREEN']),
            'certificate_of_registration' => $this->file('certificate_of_registration', ['engine_no' => 'CRENGINE999', 'color' => 'BLUE']),
        ];
        try {
            $this->verification()->validateFiles($files, self::VEHICLE);
            $this->fail('Different OR and CR details were silently accepted.');
        } catch (RegistrationOverrideRequired $exception) {
            $this->assertSame(['engine_no', 'engine_no', 'color', 'color'], array_column($exception->mismatches, 'field'));
            $this->assertSame(['ORENGINE999', 'CRENGINE999', 'GREEN', 'BLUE'], array_column($exception->mismatches, 'proposed'));
            $this->assertCount(2, $exception->errors()['official_receipt']);
            $this->assertCount(2, $exception->errors()['certificate_of_registration']);
        }
        $this->assertSame([], $this->verification()->validateFiles($files, self::VEHICLE, mismatchAcknowledged: true));
    }

    public function test_blank_or_different_mv_file_plate_without_request_and_address_require_no_confirmation(): void
    {
        $vehicle = [...self::VEHICLE, 'mv_file_no' => '', 'plate_assignment' => '', 'address' => ''];
        $files = $this->pair([
            'mv_file_no' => '999888777',
            'plate_assignment' => 'NEW 4321',
            'address' => '55 DOCUMENT AVENUE, MAKATI CITY',
        ]);
        $this->assertSame([], $this->verification()->validateFiles($files, $vehicle));
        $this->assertSame([
            'mv_file_no' => '999888777',
            'plate_assignment' => 'NEW 4321',
            'address' => '55 DOCUMENT AVENUE, MAKATI CITY',
        ], $this->verification()->extractedVehicleAttributes($files, [], $vehicle));
        $this->assertSame('', $vehicle['address']);
    }

    public function test_model_differences_do_not_change_existing_identity_validation(): void
    {
        foreach (['', 'N/A', 'DIFFERENT MODEL'] as $model) {
            $this->assertSame([], $this->verification()->validateFiles($this->pair(['model' => $model]), self::VEHICLE));
        }
    }

    #[DataProvider('invalidDocuments')]
    public function test_confirmation_cannot_bypass_invalid_or_unreadable_fields(string $type, string $search, string $replacement): void
    {
        $files = $this->pair(['color' => 'BLUE']);
        $files[$type] = $this->rawFile($type, str_replace($search, $replacement, $this->text($type, ['color' => 'BLUE'])));
        try {
            $this->verification()->validateFiles($files, self::VEHICLE, mismatchAcknowledged: true);
            $this->fail('An invalid document was accepted after confirmation.');
        } catch (ValidationException $exception) {
            $this->assertNotInstanceOf(RegistrationOverrideRequired::class, $exception);
            $this->assertArrayHasKey($type, $exception->errors());
        }
    }

    public static function invalidDocuments(): array
    {
        return [
            'placeholder color' => ['certificate_of_registration', 'COLOR: BLUE', 'COLOR: N/A'],
            'conflicting color' => ['certificate_of_registration', 'COLOR: BLUE', "COLOR: BLUE\nCOLOR: GREEN"],
            'blank printed OR engine' => ['official_receipt', 'ENGINE NO: ENGINE123', 'ENGINE NO:'],
            'missing required OR plate' => ['official_receipt', 'PLATE NO: ABC 1234', ''],
            'wrong document type' => ['official_receipt', 'OFFICIAL RECEIPT', 'CERTIFICATE OF REGISTRATION'],
            'invalid customer case' => ['official_receipt', 'NAME: SAMPLE CUSTOMER', 'NAME: Sample Customer'],
        ];
    }

    public function test_invalid_file_prevents_mismatch_prompt(): void
    {
        $files = $this->pair(['color' => 'BLUE']);
        $files['official_receipt'] = $this->rawFile('official_receipt', 'UNREADABLE SCAN');
        try {
            $this->verification()->validateFiles($files, self::VEHICLE);
            $this->fail('An invalid file was offered for confirmation.');
        } catch (ValidationException $exception) {
            $this->assertNotInstanceOf(RegistrationOverrideRequired::class, $exception);
            $this->assertArrayHasKey('official_receipt', $exception->errors());
        }
    }

    public function test_confirmation_cannot_bypass_filename_validation(): void
    {
        $files = $this->pair();
        $files['official_receipt'] = UploadedFile::fake()->createWithContent('OTHER CUSTOMER OR.pdf', $this->text('official_receipt'));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Filename not matched.');
        $this->verification()->validateFiles($files, self::VEHICLE, mismatchAcknowledged: true);
    }

    public function test_saved_or_is_checked_with_a_replacement_cr(): void
    {
        Storage::disk('local')->put('registration/or.pdf', $this->text('official_receipt', ['color' => 'GREEN']));
        $saved = new VehicleRegistrationDocument([
            'disk' => 'local', 'path' => 'registration/or.pdf', 'mime_type' => 'application/pdf',
            'original_name' => 'SAMPLE CUSTOMER OR.pdf', 'document_type' => 'official_receipt',
        ]);
        $files = ['certificate_of_registration' => $this->file('certificate_of_registration')];
        try {
            $this->verification()->validateFiles($files, self::VEHICLE, storedDocuments: [$saved]);
            $this->fail('The saved OR mismatch was ignored.');
        } catch (RegistrationOverrideRequired $exception) {
            $this->assertSame('official_receipt', $exception->mismatches[0]['document_type']);
            $this->assertSame('GREEN', $exception->mismatches[0]['proposed']);
        }
        $this->assertSame([], $this->verification()->validateFiles($files, self::VEHICLE, mismatchAcknowledged: true, storedDocuments: [$saved]));
    }

    public function test_confirmation_is_not_cached_for_the_next_pair(): void
    {
        $verification = $this->verification();
        $this->assertSame([], $verification->validateFiles($this->pair(['color' => 'BLUE']), self::VEHICLE, mismatchAcknowledged: true));
        $this->expectException(RegistrationOverrideRequired::class);
        $verification->validateFiles($this->pair(['color' => 'BLACK']), self::VEHICLE);
    }

    public function test_regular_form_mismatches_use_the_validation_redirect(): void
    {
        $exception = new RegistrationOverrideRequired(['official_receipt' => ['Color not matched.']], []);
        $this->assertNull($exception->render(Request::create('/registration')));
        $this->assertNull($exception->response);
    }

    public function test_table_model_color_and_model_homes_address_are_extracted_separately(): void
    {
        $fields = $this->verification()->extractFields("ADDRESS: BLOCK 10 LOT 13\nMODEL HOMES SUBDIVISION, MAKATI CITY\nSERIES / MODEL       COLOR\nMIRAGE G4           COOL SILVER METALLIC\nYEAR MODEL: 2026");
        $this->assertSame(['BLOCK 10 LOT 13 MODEL HOMES SUBDIVISION, MAKATI CITY'], $fields['address']);
        $this->assertSame(['MIRAGE G4'], $fields['model']);
        $this->assertSame(['COOL SILVER METALLIC'], $fields['color']);
    }

    private function verification(): RegistrationDocumentVerification
    {
        return app(RegistrationDocumentVerification::class);
    }

    private function pair(array $changes = []): array
    {
        return ['official_receipt' => $this->file('official_receipt', $changes),
            'certificate_of_registration' => $this->file('certificate_of_registration', $changes)];
    }

    private function file(string $type, array $changes = []): UploadedFile
    {
        return $this->rawFile($type, $this->text($type, $changes));
    }

    private function rawFile(string $type, string $text): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('SAMPLE CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf', $text);
    }

    private function text(string $type, array $changes = []): string
    {
        $vehicle = array_replace(self::VEHICLE, $changes);

        return ($type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION').
            "\nNAME: {$vehicle['customer']}\nADDRESS: {$vehicle['address']}\nPLATE NO: {$vehicle['plate_assignment']}\nFILE NO: {$vehicle['mv_file_no']}".
            "\nENGINE NO: {$vehicle['engine_no']}\nCHASSIS NO: {$vehicle['chassis_no']}\nMODEL: {$vehicle['model']}\nCOLOR: {$vehicle['color']}";
    }
}
