<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class HideReadyToPrepareTransmittalCardTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'hide_ready_prepare_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_unprepared_ready_to_prepare_transmittal_card_is_hidden_for_all_lto_users_until_prepared_for_upload(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => null]);

        $ltoUsers = [$staff, $supervisor, $ltoAdmin];
        $workflow = app(CustomerTransmittalWorkflow::class);

        // Scenario 1: Dealer transmittal prepared (not yet transmitted), CNC Original CR is ready but NOT prepared yet.
        $vehicle1 = $this->readyImportedVehicle($staff, [
            'cs_no' => 'HIDE-RTP-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 200000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);
        $dealerForm = $workflow->create($staff, [$vehicle1->id], CustomerTransmittal::TYPE_CASH, null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);

        foreach ($ltoUsers as $ltoUser) {
            $showHtml = $this->actingAs($ltoUser)->get(route('customer-transmittals.show', $dealerForm))
                ->assertOk()
                ->assertSee('rfp-registration-files--single', false)
                ->assertDontSee('Ready to Prepare')
                ->assertDontSee('Prepare Original CR Form')
                ->assertDontSee('data-prepare-document-transmittal', false)
                ->getContent();

            $this->assertSame(1, substr_count($showHtml, 'data-transmittal-document-step='));
            $this->assertStringNotContainsString('data-transmittal-destination="CNC"', $showHtml);

            // Also verify embedded transmittal view inside vehicle show page.
            $vehicleHtml = $this->actingAs($ltoUser)->get(route('lto.show', [$vehicle1, 'section' => 'transmittal']))
                ->assertOk()
                ->assertDontSee('Ready to Prepare')
                ->assertDontSee('data-prepare-document-transmittal', false)
                ->getContent();
            $this->assertSame(1, substr_count($vehicleHtml, 'data-transmittal-document-step='));
        }

        // Once CNC Original CR transmittal IS prepared (now ready for upload of signed transmittal), BOTH cards appear for upload-capable LTO users.
        $cncForm = $workflow->create($staff, [$vehicle1->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);

        foreach ([$staff, $supervisor] as $ltoUser) {
            $bothHtml = $this->actingAs($ltoUser)->get(route('customer-transmittals.show', $dealerForm))
                ->assertOk()
                ->assertSee('rfp-registration-files--multi', false)
                ->assertDontSee('Ready to Prepare')
                ->assertSee('data-transmittal-destination="Dealer"', false)
                ->assertSee('data-transmittal-destination="CNC"', false)
                ->assertSee(route('customer-transmittals.upload', $dealerForm), false)
                ->assertSee(route('customer-transmittals.upload', $cncForm), false)
                ->getContent();

            $this->assertSame(2, substr_count($bothHtml, 'data-transmittal-document-step='));
        }

        // LTO Admin (read-only) also never sees Ready to Prepare.
        $this->actingAs($ltoAdmin)->get(route('customer-transmittals.show', $dealerForm))
            ->assertOk()
            ->assertDontSee('Ready to Prepare')
            ->assertDontSee('data-prepare-document-transmittal', false);

        // Scenario 2: CNC transmittal prepared first (not yet transmitted), Dealer initial transmittal NOT prepared yet.
        $vehicle2 = $this->readyImportedVehicle($staff, [
            'cs_no' => 'HIDE-RTP-02',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 180000,
            'financing_company' => 'BPI',
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);
        $cncFirstForm = $workflow->create($staff, [$vehicle2->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);

        foreach ($ltoUsers as $ltoUser) {
            $cncOnlyHtml = $this->actingAs($ltoUser)->get(route('customer-transmittals.show', $cncFirstForm))
                ->assertOk()
                ->assertSee('rfp-registration-files--single', false)
                ->assertDontSee('Ready to Prepare')
                ->assertDontSee('data-prepare-document-transmittal', false)
                ->assertSee('data-transmittal-destination="CNC"', false)
                ->getContent();

            $this->assertSame(1, substr_count($cncOnlyHtml, 'data-transmittal-document-step='));
            $this->assertStringNotContainsString('data-transmittal-destination="Dealer"', $cncOnlyHtml);
        }

        // Scenario 3: Physical Plate follow-up is NOT shown as "Ready to Prepare" until prepared for upload.
        $vehicle3 = $this->readyImportedVehicle($staff, [
            'cs_no' => 'HIDE-RTP-03',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);
        $orCrForm = $workflow->create($staff, [$vehicle3->id], CustomerTransmittal::TYPE_CASH, null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => false,
        ]);
        $workflow->upload($orCrForm, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));
        $vehicle3->update(['has_physical_plate' => true]);

        foreach ($ltoUsers as $ltoUser) {
            $afterPlateConfirmedHtml = $this->actingAs($ltoUser)->get(route('customer-transmittals.show', $orCrForm))
                ->assertOk()
                ->assertSee('rfp-registration-files--single', false)
                ->assertDontSee('Ready to Prepare')
                ->assertDontSee('Prepare Physical Plate Form')
                ->getContent();

            $this->assertSame(1, substr_count($afterPlateConfirmedHtml, '<section class="transmittal-step-container'));
        }
    }

    private function readyImportedVehicle(User $staff, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_merge([
            'cs_no' => 'CS-'.Str::upper(Str::random(6)),
            'customer' => 'TEST CUSTOMER',
            'brand' => 'HONDA',
            'model' => 'CITY',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'engine_no' => 'ENG-'.Str::upper(Str::random(6)),
            'chassis_no' => 'CHS-'.Str::upper(Str::random(6)),
            'plate_assignment' => 'ABC 1234',
            'mv_file_no' => '1301-000001',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 200000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'has_physical_plate' => true,
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
            'created_by' => $staff->id,
            'updated_by' => $staff->id,
        ], $overrides));

        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $docType) {
            $path = "imported-docs/{$record->id}/{$docType}.pdf";
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$docType);
            ImportedRegistrationDocument::create([
                'lto_record_id' => $record->id,
                'document_type' => $docType,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 16,
                'uploaded_by' => $staff->id,
            ]);
        }

        return $record;
    }
}
