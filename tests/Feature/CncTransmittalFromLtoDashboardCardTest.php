<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CncTransmittalFromLtoDashboardCardTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($this->disk);
    }

    private function createRfpVehicle(User $staff, string $csNo, array $overrides = [], bool $withOrCr = true): LtoRecord
    {
        $record = LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'color' => 'WHITE',
            'customer' => 'CUSTOMER '.$csNo,
            'cs_no' => $csNo,
            'engine_no' => 'ENG-'.$csNo,
            'chassis_no' => 'CHS-'.$csNo,
            'status' => 'Processing',
            'yana_status' => 'Processing',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 350000,
            'financing_company' => 'BDO',
            'has_original_cr' => false,
            'has_physical_plate' => false,
            'created_by' => $staff->id,
        ], $overrides));

        if (! $withOrCr) {
            return $record;
        }

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.$csNo,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 '.$record->id.' 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 5000,
            'has_physical_plate' => (bool) $record->has_physical_plate,
            'has_original_cr' => (bool) $record->has_original_cr,
        ]);

        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$docType}.pdf";
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$docType);
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $docType,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => "{$csNo}-{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 128,
                'uploaded_by' => $staff->id,
            ]);
        }

        return $record;
    }

    public function test_cnc_transmittal_from_lto_card_tracks_only_outstanding_cr_original_and_disregards_dealer_physical_plate(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'brand' => 'HONDA']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $txWorkflow = app(CustomerTransmittalWorkflow::class);

        // Cash / zero-balance vehicle should never be counted by CNC
        $this->createRfpVehicle($staff, 'CNC-CASH-01', [
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'financing_company' => null,
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);

        // Outstanding vehicle that is NOT ready for transmittal yet (Encoded, no OR/CR)
        $this->createRfpVehicle($staff, 'CNC-ENC-01', [
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'outstanding_balance' => 420000,
        ], withOrCr: false);

        // Outstanding vehicle ready for transmittal, without Physical Plate confirmed yet
        $financed = $this->createRfpVehicle($staff, 'CNC-ORIG-01', [
            'outstanding_balance' => 500000,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'has_physical_plate' => false,
        ]);

        // 1. Before Original CR is transmitted to CNC (even after Dealer OR/CR is transmitted & signed): CNC stays Pending=1, Completed=0
        $dealerOrCrForm = $txWorkflow->create($staff, [$financed->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $txWorkflow->upload($dealerOrCrForm, $staff, UploadedFile::fake()->createWithContent('dealer-orcr.pdf', '%PDF-1.4 dealer orcr'));

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 0)
            ->assertSee('Awaiting the signed Original CR transmittal from LTO')
            ->assertSee('LTO transmitted Original CR to CNC and uploaded the signed scan');

        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$financed->id]);
        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === []);

        // 2. Preparing the CNC Original CR form (unsigned / Pending) keeps CNC in Pending=1, Completed=0
        $cncForm = $txWorkflow->create($staff, [$financed->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name, [
            'destination' => 'cnc',
            'original_cr' => true,
            'physical_plate' => false,
        ]);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);

        // 3. Uploading the signed scan for CR Original to CNC immediately marks CNC Transmittal from LTO as Completed=1, Pending=0,
        //    EVEN THOUGH Physical Plate is NOT confirmed and NOT transmitted to Dealer!
        $txWorkflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-origcr.pdf', '%PDF-1.4 cnc origcr'));

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);

        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === []);
        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$financed->id]);

        // Meanwhile, Dealer & LTO still keep the vehicle Pending because Physical Plate to Dealer is not yet transmitted
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 2) // cash + financed
            ->assertViewHas('ltoTransmittalCompletedCount', 0);
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 2)
            ->assertViewHas('transmittedCount', 0);

        // 4. Even if Physical Plate is later confirmed & a Dealer Physical Plate form is prepared (unsigned), CNC remains Completed=1
        $financed->update(['has_physical_plate' => true]);
        $txWorkflow->create($staff, [$financed->id], CustomerTransmittal::TYPE_PHYSICAL_PLATE, 'Dealer Rep', $staff->name);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 1);

        // 5. Undoing the signed CNC Original CR scan returns CNC Transmittal from LTO to Pending=1, Completed=0
        $txWorkflow->undo($cncForm->fresh(), $staff);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 0);

        // 6. Re-signing CR Original to CNC and confirming Bank/Company Transmittal completes CNC Bank Transmittal too,
        //    without waiting for Dealer Physical Plate transmittal to be signed!
        $txWorkflow->upload($cncForm->fresh(), $staff, UploadedFile::fake()->createWithContent('cnc-origcr-resigned.pdf', '%PDF-1.4 resigned'));
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $financed), [
            'completed' => true,
            'confirmed' => true,
        ])->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('display_status', 'Transmitted');

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 1);
    }

    public function test_cnc_stays_pending_when_physical_plate_is_transmitted_to_dealer_but_cr_original_is_not_signed_to_cnc(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $txWorkflow = app(CustomerTransmittalWorkflow::class);

        $financed = $this->createRfpVehicle($staff, 'CNC-PLATE-ONLY-01', [
            'outstanding_balance' => 450000,
            'has_original_cr' => false,
            'has_physical_plate' => true,
        ]);

        // Dealer gets signed OR/CR + Physical Plate, while CR Original has NOT been confirmed or transmitted to CNC
        $dealerForm = $txWorkflow->create($staff, [$financed->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $txWorkflow->upload($dealerForm, $staff, UploadedFile::fake()->createWithContent('dealer-with-plate.pdf', '%PDF-1.4 dealer plate'));

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);

        // Even after confirming Original CR and preparing the CNC form without uploading its signed scan, it stays Pending
        $financed->update([
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
        ]);
        $txWorkflow->create($staff, [$financed->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name, [
            'destination' => 'cnc',
            'original_cr' => true,
            'physical_plate' => false,
        ]);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);
    }
}
