<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\ManualVehicleEntry;
use App\Services\RegistrationDocumentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ManualVehicleEntryTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    private const OR_TEXT = "OFFICIAL RECEIPT\nRECEIVED FROM: JUAN DELA CRUZ\nMV FILE NO.: 999999\n";

    private const CR_TEXT = "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: JUAN DELA CRUZ\nENGINE NO.: ENG00123\nCHASSIS NO.: CHAS00123\nMV FILE NO.: 999999\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA']));
    }

    public function test_manual_entry_requires_a_verified_pair_and_review(): void
    {
        $this->post(route('lto.store'), $this->payload())->assertSessionHasErrors('official_receipt');
        $this->postJson(route('lto.manual-document.extract'), ['official_receipt' => $this->pdf('OR.pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors('certificate_of_registration');
        $this->get(route('lto.create'))->assertOk()->assertSee('Read documents')->assertSee('data-details-lock', false)
            ->assertSee('data-details-fields disabled', false)->assertSee('name="certificate_of_registration"', false);
        $token = $this->stage();
        $this->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'entry_reviewed' => '0'])
            ->assertSessionHasErrors('entry_reviewed');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_extraction_fills_only_readable_labelled_entry_fields_and_previews_both_sources(): void
    {
        $text = self::CR_TEXT."COLOR: WHITE\nSERIES/MODEL: CITY\nDELIVERY DATE: 11/13/2026\nBU: H001\nSITE: H001-Vehicle\nCS NUMBER: CS123\nOUTSTANDING BALANCE: PHP 1,200.00\nDATE: 01/01/2020\n";
        $token = $this->stage($text);
        $source = session(ManualVehicleEntry::SESSION_KEY);
        $this->assertSame('2026-11-13', $source['extracted_values']['release_date']);
        $this->assertSame('1200.00', $source['extracted_values']['outstanding_balance']);
        $this->assertSame('CS123', $source['extracted_values']['cs_no']);
        $this->assertArrayNotHasKey('business_unit', $source['extracted_values']);
        foreach ($source['documents'] as $type => $document) {
            Storage::disk($document['disk'])->assertExists($document['path']);
            $this->get(route('lto.manual-document.preview', ['document_token' => $token, 'type' => $type]))
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->getJson(route('lto.manual-document.preview', ['document_token' => 'forged']))
            ->assertUnprocessable()->assertJsonValidationErrors('official_receipt');
        $this->get(route('lto.create'))->assertOk()->assertSee('OR and CR matched.')->assertSee('value="CS123"', false);
    }

    public function test_save_retains_both_documents_without_completing_registration(): void
    {
        $token = $this->stage();
        $staged = session(ManualVehicleEntry::SESSION_KEY);
        $this->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'transmittal_type' => 'Financing', 'entry_reviewed' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));
        $record = LtoRecord::sole();
        $this->assertSame('Financing', $record->transmittal_type);
        $this->assertSame('HONDA MAKATI', $record->branch);
        $this->assertSame('For Request', $record->yana_status);
        $this->assertFalse($record->wasImportedClosed());
        $this->assertFalse($record->hasOfficialReceipt());
        $this->assertCount(2, $record->manualSourceDocuments);
        foreach ($record->manualSourceDocuments as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
            $this->get(route('lto.manual-source.preview', ['record' => $record, 'document' => $document->id]))->assertOk();
        }
        foreach ($staged['documents'] as $document) {
            Storage::disk($document['disk'])->assertMissing($document['path']);
        }
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Manual entry OR/CR source')->assertSee('OR.pdf')->assertSee('CR.pdf');
        $this->get(route('lto.manual-source.preview', ['record' => $record, 'document' => 99999]))->assertNotFound();
    }

    public function test_missing_details_keep_the_verified_pair_for_correction(): void
    {
        $token = $this->stage();
        $this->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'engine_no' => '', 'release_date' => '', 'entry_reviewed' => '1'])
            ->assertSessionHasErrors(['engine_no', 'release_date']);
        $this->assertDatabaseEmpty('lto_records');
        foreach (session(ManualVehicleEntry::SESSION_KEY)['documents'] as $document) {
            Storage::disk($document['disk'])->assertExists($document['path']);
        }
        $this->get(route('lto.create'))->assertOk()->assertSee('OR and CR matched.');
    }

    public function test_manual_business_unit_cannot_assign_an_entry_outside_staff_area(): void
    {
        $token = $this->stage();
        $this->post(route('lto.store'), [...$this->payload(), 'business_unit' => 'HONDA CEBU CITY', 'document_token' => $token, 'entry_reviewed' => '1'])
            ->assertSessionHasErrors('region');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_view_only_accounts_cannot_stage_manual_documents(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']))
            ->postJson(route('lto.manual-document.extract'), $this->files())->assertForbidden();
    }

    public function test_extraction_never_invents_delivery_dates_or_missing_business_data(): void
    {
        $values = app(ManualVehicleEntry::class)->extractValues("OFFICIAL RECEIPT\nDATE: 11/13/2026\nRECEIVED FROM: JUAN DELA CRUZ\nPLATE NO.: NAA 1234\nENCUMBERED TO\nEXAMPLE BANK\n");
        $this->assertSame('JUAN DELA CRUZ', $values['customer']);
        $this->assertSame('EXAMPLE BANK', $values['financing_company']);
        foreach (['release_date', 'outstanding_balance', 'plate_assignment', 'transmittal_type'] as $field) {
            $this->assertArrayNotHasKey($field, $values);
        }
    }

    public function test_unreadable_document_cannot_unlock_or_save_an_entry(): void
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->once()->andThrow(new RuntimeException('OCR unavailable.'));
        $this->postJson(route('lto.manual-document.extract'), $this->files())->assertUnprocessable()->assertJsonValidationErrors('official_receipt');
        $this->assertNull(session(ManualVehicleEntry::SESSION_KEY));
        $this->post(route('lto.store'), [...$this->payload(), 'entry_reviewed' => '1'])->assertSessionHasErrors('official_receipt');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_pair_rejects_wrong_types_different_owners_conflicting_identifiers_and_ambiguous_text(): void
    {
        $service = app(ManualVehicleEntry::class);
        $cases = [
            [self::CR_TEXT, self::CR_TEXT, 'Upload only'],
            [self::OR_TEXT, str_replace('JUAN DELA CRUZ', 'MARIA SANTOS', self::CR_TEXT), 'Customer name differs'],
            [self::OR_TEXT, str_replace('999999', '888888', self::CR_TEXT), 'MV file no. differs'],
            [self::OR_TEXT."ENGINE NO.: WRONG123\n", self::CR_TEXT, 'Engine number differs'],
            [self::OR_TEXT, self::CR_TEXT."ENGINE NO.: SECOND123\n", 'ambiguous'],
            [str_replace("MV FILE NO.: 999999\n", '', self::OR_TEXT), self::CR_TEXT, 'readable matching'],
            [self::OR_TEXT, str_replace('OWNER\'S NAME: JUAN DELA CRUZ', '', self::CR_TEXT), 'owner name'],
        ];
        foreach ($cases as [$or, $cr, $expected]) {
            try {
                $service->matchingValues(['official_receipt' => $or, 'certificate_of_registration' => $cr]);
                $this->fail('Invalid pair was accepted: '.$expected);
            } catch (ValidationException $exception) {
                $this->assertStringContainsString($expected, implode(' ', array_merge(...array_values($exception->errors()))));
            }
        }
    }

    public function test_pair_accepts_name_order_and_identifier_spacing_differences(): void
    {
        $values = app(ManualVehicleEntry::class)->matchingValues([
            'official_receipt' => str_replace(['JUAN DELA CRUZ', '999999'], ['DELA CRUZ, JUAN', '999-999'], self::OR_TEXT),
            'certificate_of_registration' => self::CR_TEXT,
        ]);
        $this->assertSame('JUAN DELA CRUZ', $values['customer']);
        $this->assertSame('ENG00123', $values['engine_no']);
    }

    public function test_matching_pair_ignores_empty_address_slots_and_reads_receipt_columns_and_wrapped_color(): void
    {
        $values = app(ManualVehicleEntry::class)->matchingValues([
            'official_receipt' => self::OR_TEXT."ADDRESS: 511 Cattleya St Lakeview Homes Putatan, Muntinlupa City\nTIN (Tax Identification Number)\nPlate No: NLP 3560       Fee\nColor: PREMIUM OPAL WHITE\nSILVER PEARL\nYear Model: 2026\n",
            'certificate_of_registration' => self::CR_TEXT."OWNER'S ADDRESS: 511 CATTLEYA ST LAKEVIEW HOMES, PUTATAN, MUNTINLUPA CITY, -, -, -, --,\nENCUMBERED TO\nN/A\nPLATE NO.: NLP 3560\nCOLOR: PREMIUM OPAL WHITE SILVER PEARL\n",
        ]);
        $this->assertSame('PREMIUM OPAL WHITE SILVER PEARL', $values['color']);
        $this->assertSame('JUAN DELA CRUZ', $values['customer']);
    }

    public function test_mismatch_reports_all_differing_fields_and_both_read_values(): void
    {
        try {
            app(ManualVehicleEntry::class)->matchingValues([
                'official_receipt' => self::OR_TEXT."ENGINE NO.: OTHER123\nPLATE NO.: ABC 1234\nADDRESS: 511 SAMPLE STREET, MAKATI CITY, -,-,--,\nTIN\n",
                'certificate_of_registration' => self::CR_TEXT."PLATE NO.: ABC 9999\nADDRESS: 512 SAMPLE STREET, MAKATI CITY\nENCUMBERED TO\nN/A\n",
            ]);
            $this->fail('A genuinely different vehicle or address must not pass.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors()['certificate_of_registration'];
            $this->assertCount(3, $errors);
            $this->assertStringContainsString('Engine number differs. OR: "OTHER123". CR: "ENG00123".', $errors[0]);
            $this->assertStringContainsString('Plate no. differs. OR: "ABC 1234". CR: "ABC 9999".', $errors[1]);
            $this->assertStringContainsString('Address differs.', $errors[2]);
            $this->assertStringContainsString('511 SAMPLE STREET', $errors[2]);
            $this->assertStringContainsString('512 SAMPLE STREET', $errors[2]);
        }
    }

    public function test_unassigned_plate_and_blank_optional_fields_do_not_block_a_readable_matching_pair(): void
    {
        $values = app(ManualVehicleEntry::class)->matchingValues([
            'official_receipt' => self::OR_TEXT."PLATE NO.: N/A\nCOLOR: N/A\n",
            'certificate_of_registration' => self::CR_TEXT."PLATE NO.: ABC 1234\nCOLOR: WHITE\n",
        ]);
        $this->assertSame('ENG00123', $values['engine_no']);
        $this->assertSame('WHITE', $values['color']);
    }

    public function test_images_are_read_locally_and_preserve_their_preview_types(): void
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()->with(\Mockery::type('string'), 'image/png')->andReturn(self::OR_TEXT, self::CR_TEXT);
        $response = $this->postJson(route('lto.manual-document.extract'), [
            'official_receipt' => UploadedFile::fake()->image('OR.png', 32, 32),
            'certificate_of_registration' => UploadedFile::fake()->image('CR.png', 32, 32),
        ])->assertOk()->assertJsonPath('documents.certificate_of_registration.mime_type', 'image/png');
        $this->get($response->json('documents.certificate_of_registration.preview_url'))
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_successful_replacement_removes_both_previous_files_and_failed_replacement_keeps_them(): void
    {
        $token = $this->stage();
        $old = session(ManualVehicleEntry::SESSION_KEY);
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()->andReturn(self::OR_TEXT, str_replace('999999', '888888', self::CR_TEXT));
        $this->postJson(route('lto.manual-document.extract'), $this->files())->assertUnprocessable();
        $this->assertSame($token, session(ManualVehicleEntry::SESSION_KEY)['token']);
        foreach ($old['documents'] as $document) {
            Storage::disk($document['disk'])->assertExists($document['path']);
        }
        $new = $this->stage(str_replace("ENGINE NO.: ENG00123\n", '', self::CR_TEXT));
        $this->assertNotSame($token, $new);
        foreach ($old['documents'] as $document) {
            Storage::disk($document['disk'])->assertMissing($document['path']);
        }
        $this->assertArrayNotHasKey('engine_no', session(ManualVehicleEntry::SESSION_KEY)['extracted_values']);
        $this->getJson(route('lto.manual-document.preview', ['document_token' => $token]))->assertUnprocessable();
    }

    public function test_other_staff_cannot_read_staged_or_saved_sources(): void
    {
        $owner = auth()->user();
        $token = $this->stage();
        $other = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($other)->getJson(route('lto.manual-document.preview', ['document_token' => $token]))->assertUnprocessable();
        $this->actingAs($owner)->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'entry_reviewed' => '1'])->assertSessionHasNoErrors();
        $record = LtoRecord::sole();
        foreach ($record->manualSourceDocuments as $document) {
            $this->actingAs($other)->get(route('lto.manual-source.preview', ['record' => $record, 'document' => $document->id]))->assertNotFound();
            $this->actingAs($owner)->get(route('lto.manual-source.preview', ['record' => $record, 'document' => $document->id]))->assertOk();
        }
    }

    public function test_expired_legacy_and_missing_sources_cannot_be_used_to_save(): void
    {
        $token = $this->stage();
        $source = session(ManualVehicleEntry::SESSION_KEY);
        foreach ([['expires_at' => 0], ['pair_verified' => false]] as $change) {
            $this->withSession([ManualVehicleEntry::SESSION_KEY => [...$source, ...$change]])
                ->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'entry_reviewed' => '1'])->assertSessionHasErrors('official_receipt');
        }
        $document = $source['documents']['certificate_of_registration'];
        Storage::disk($document['disk'])->delete($document['path']);
        $this->withSession([ManualVehicleEntry::SESSION_KEY => $source])
            ->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'entry_reviewed' => '1'])->assertSessionHasErrors('official_receipt');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_both_sources_are_cleaned_only_after_vehicle_deletion_commits(): void
    {
        $token = $this->stage();
        $this->post(route('lto.store'), [...$this->payload(), 'document_token' => $token, 'entry_reviewed' => '1'])->assertSessionHasNoErrors();
        $record = LtoRecord::sole();
        $documents = $record->manualSourceDocuments;
        try {
            DB::transaction(function () use ($record, $documents) {
                $record->delete();
                foreach ($documents as $document) {
                    Storage::disk($document->disk)->assertExists($document->path);
                }
                throw new RuntimeException('Rollback source deletion.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Rollback source deletion.', $exception->getMessage());
        }
        $this->assertDatabaseCount('manual_vehicle_documents', 2);
        foreach ($documents as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
        }
        DB::transaction(fn () => LtoRecord::findOrFail($record->id)->delete());
        $this->assertDatabaseEmpty('manual_vehicle_documents');
        foreach ($documents as $document) {
            Storage::disk($document->disk)->assertMissing($document->path);
        }
    }

    private function stage(string $cr = self::CR_TEXT): string
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()->andReturn(self::OR_TEXT, $cr);

        return $this->postJson(route('lto.manual-document.extract'), $this->files())->assertOk()
            ->assertJsonPath('matched', true)->assertJsonPath('values.customer', 'JUAN DELA CRUZ')->json('token');
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    private function files(): array
    {
        return ['official_receipt' => $this->pdf('OR.pdf'), 'certificate_of_registration' => $this->pdf('CR.pdf')];
    }

    private function payload(): array
    {
        return ['bu' => 'H001', 'site' => 'H001-Vehicle', 'release_date' => '2026-11-13', 'model' => 'CITY', 'color' => 'WHITE',
            'cs_no' => 'MANUAL001', 'engine_no' => 'ENG00123', 'chassis_no' => 'CHAS00123', 'financing_company' => 'N/A',
            'customer' => 'JUAN DELA CRUZ', 'business_unit' => 'HONDA MAKATI', 'outstanding_balance' => '0.00', 'transmittal_type' => 'Cash'];
    }
}
