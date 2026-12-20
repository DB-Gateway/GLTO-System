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
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerTransmittalDestinationFilterTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'transmittal_dest_filter_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    private function createReadyVehicle(User $staff, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_merge([
            'cs_no' => 'DF-'.Str::upper(Str::random(8)),
            'brand' => 'HONDA',
            'model' => 'CITY',
            'customer' => 'FILTER TEST CUSTOMER',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'engine_no' => 'ENG-'.Str::random(6),
            'chassis_no' => 'CHS-'.Str::random(6),
            'plate_assignment' => 'ABC 1234',
            'mv_file_no' => '1301-0001234',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'has_physical_plate' => true,
            'physical_plate_confirmed_at' => now(),
            'physical_plate_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ], $overrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(),
            'brand' => $record->brand,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => $record->region,
            'request_series_code' => 'REG HON 11 '.random_int(1000, 9999).' 26',
            'status' => 'Registered',
            'requested_by' => $staff->id,
            'closed_at' => now(),
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 3500,
            'registration_verified_at' => now(),
            'registration_verified_by' => $staff->id,
        ]);

        foreach ([
            VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf',
            VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf',
        ] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($this->disk)->put($path, '%PDF-1.4 Test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $type,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => $name,
                'mime_type' => 'application/pdf',
                'size' => 14,
                'uploaded_by' => $staff->id,
            ]);
        }

        return $record;
    }

    public function test_destination_filter_shows_only_matching_dealer_or_cnc_requests_in_units_table(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $signedPdf = fn (string $name = 'signed.pdf') => UploadedFile::fake()->createWithContent($name, '%PDF-1.4 Signed');

        // 1. Unprepared Cash (Step 1 -> Dealer only)
        $unpreparedCash = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-CASH-STEP1',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
        ]);

        // 2. Unprepared Financing (Step 1 MUST go to Dealer first; NOT CNC)
        $unpreparedFin = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-FIN-STEP1',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 250000,
            'financing_company' => 'BDO',
        ]);

        // 3. Financing with Step 1 Dealer OR/CR (no plate) done, now ready for Step 2 Physical Plate -> Dealer
        $finStep2DealerPlate = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-FIN-STEP2-DEALER-PLATE',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 220000,
            'financing_company' => 'BPI',
            'has_physical_plate' => false,
            'physical_plate_confirmed_at' => null,
            'physical_plate_confirmed_by' => null,
        ]);
        $step1NoPlate = $workflow->create($staff, [$finStep2DealerPlate->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $workflow->upload($step1NoPlate, $staff, $signedPdf('step1-no-plate.pdf'));
        $finStep2DealerPlate->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'has_physical_plate' => true,
            'physical_plate_confirmed_at' => now(),
            'physical_plate_confirmed_by' => $staff->id,
        ]);

        // 4. Financing with Step 1 Dealer OR/CR+Plate done & Dealer received -> Ready for Step 2 CNC Original CR
        $readyForCnc = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-READY-CNC',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'financing_company' => 'BDO',
        ]);
        $readyCncStep1 = $workflow->create($staff, [$readyForCnc->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $workflow->upload($readyCncStep1, $staff, $signedPdf('ready-cnc-step1.pdf'));
        $readyForCnc->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);

        // 5. Financing with Dealer done, awaiting Original CR confirmation for CNC
        $awaitingCncOrigCr = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-AWAIT-CNC-CR',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 280000,
            'financing_company' => 'MBTC',
            'has_original_cr' => false,
            'original_cr_confirmed_at' => null,
            'original_cr_confirmed_by' => null,
        ]);
        $awaitStep1 = $workflow->create($staff, [$awaitingCncOrigCr->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $workflow->upload($awaitStep1, $staff, $signedPdf('await-cnc-step1.pdf'));
        $awaitingCncOrigCr->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);

        // 6. Financing with pending Step 2 CNC form (Dealer done, CNC form awaiting signed scan)
        $pendingCncForm = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-PENDING-CNC-FORM',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 310000,
            'financing_company' => 'BPI',
        ]);
        $pendingCncStep1 = $workflow->create($staff, [$pendingCncForm->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $workflow->upload($pendingCncStep1, $staff, $signedPdf('pending-cnc-step1.pdf'));
        $pendingCncForm->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $workflow->create($staff, [$pendingCncForm->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name);

        // 7. Completed Financing (both Dealer AND CNC completed)
        $completedFin = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-COMPLETED-BOTH',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 190000,
            'financing_company' => 'BDO',
        ]);
        $doneStep1 = $workflow->create($staff, [$completedFin->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $workflow->upload($doneStep1, $staff, $signedPdf('done-step1.pdf'));
        $completedFin->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $doneCncForm = $workflow->create($staff, [$completedFin->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name);
        $workflow->upload($doneCncForm, $staff, $signedPdf('done-cnc.pdf'));
        $completedFin->refresh()->update([
            'bank_transmittal_completed_at' => now(),
            'bank_transmittal_completed_by' => $cnc->id,
        ]);

        // 8. Legacy Financing Step 1 form (CNC only, never went to Dealer)
        $legacyCnc = $this->createReadyVehicle($staff, [
            'cs_no' => 'UNIT-LEGACY-CNC',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 150000,
            'financing_company' => 'RCBC',
        ]);
        $workflow->create($staff, [$legacyCnc->id], CustomerTransmittal::TYPE_FINANCING, 'CNC Rep', $staff->name);

        $this->actingAs($staff);

        // ALL filter shows every unit and includes data-user-id for selection persistence
        $allResp = $this->get(route('customer-transmittals.index'))->assertOk();
        $allResp->assertSee('data-user-id="'.$staff->id.'"', false);
        $allIds = $allResp->viewData('units')->getCollection()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([
            $unpreparedCash->id,
            $unpreparedFin->id,
            $finStep2DealerPlate->id,
            $readyForCnc->id,
            $awaitingCncOrigCr->id,
            $pendingCncForm->id,
            $completedFin->id,
            $legacyCnc->id,
        ], $allIds);

        // DEALER filter (type=cash) shows all dealer-stage units, including financing
        // vehicles whose first handoff is still to the dealer; it excludes the
        // legacy CNC-only form.
        $dealerResp = $this->get(route('customer-transmittals.index', ['type' => 'cash']))->assertOk();
        $dealerIds = $dealerResp->viewData('units')->getCollection()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([
            $unpreparedCash->id,
            $unpreparedFin->id,
            $finStep2DealerPlate->id,
            $readyForCnc->id,
            $awaitingCncOrigCr->id,
            $pendingCncForm->id,
            $completedFin->id,
        ], $dealerIds);

        // CNC filter (type=financing) includes the financing audience, from
        // preparation through the CNC form and completion.
        $cncResp = $this->get(route('customer-transmittals.index', ['type' => 'financing']))->assertOk();
        $cncIds = $cncResp->viewData('units')->getCollection()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([
            $unpreparedFin->id,
            $finStep2DealerPlate->id,
            $readyForCnc->id,
            $awaitingCncOrigCr->id,
            $pendingCncForm->id,
            $completedFin->id,
            $legacyCnc->id,
        ], $cncIds);
    }

    public function test_destination_filter_in_forms_view_separates_legacy_cnc_plate_forms_from_dealer_forms(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $signedPdf = UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 Signed');

        $dealerUnit = $this->createReadyVehicle($staff, ['cs_no' => 'FORM-DEALER-01', 'outstanding_balance' => 0]);
        $dealerForm = $workflow->create($staff, [$dealerUnit->id], CustomerTransmittal::TYPE_CASH);

        $legacyCncUnit = $this->createReadyVehicle($staff, [
            'cs_no' => 'FORM-LEGACY-CNC-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 200000,
            'has_physical_plate' => false,
            'physical_plate_confirmed_at' => null,
            'physical_plate_confirmed_by' => null,
        ]);
        $cncStep1 = $workflow->create($staff, [$legacyCncUnit->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncStep1, $staff, $signedPdf);
        $legacyCncUnit->refresh()->update([
            'has_physical_plate' => true,
            'physical_plate_confirmed_at' => now(),
            'physical_plate_confirmed_by' => $staff->id,
            'bank_transmittal_completed_at' => now(),
            'bank_transmittal_completed_by' => $cnc->id,
        ]);
        $cncPlateForm = $workflow->create($staff, [$legacyCncUnit->id], CustomerTransmittal::TYPE_PHYSICAL_PLATE);

        $this->actingAs($staff);

        $dealerForms = $this->get(route('customer-transmittals.index', ['view' => 'forms', 'type' => 'cash']))
            ->assertOk()
            ->viewData('transmittals')->getCollection()->pluck('id')->all();
        $this->assertSame([$dealerForm->id], $dealerForms);

        $cncForms = $this->get(route('customer-transmittals.index', ['view' => 'forms', 'type' => 'financing']))
            ->assertOk()
            ->viewData('transmittals')->getCollection()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$cncStep1->id, $cncPlateForm->id], $cncForms);
    }
}
