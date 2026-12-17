<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedShowConsolidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        RfpRates::ensureModelFeeReferences();
    }

    public function test_separate_show_blade_views_are_removed(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/rfp/show.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/transfers/show.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/customer-transmittals/show.blade.php'));
        $this->assertFileExists(resource_path('views/lto/show.blade.php'));
        $this->assertFileExists(resource_path('views/customer-transmittals/print.blade.php'));
    }

    public function test_rfp_show_redirects_to_unified_lto_show_request_section(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'cs_no' => 'UNIFIED-RFP-01',
            'customer' => 'RFP CUSTOMER',
            'status' => 'Funds Requested',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-UNIFIED-001',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 001 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 1500,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 1500,
        ]);

        $expectedUrl = route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $rfp->id]).'#section-request';

        $this->actingAs($staff)
            ->get(route('rfp.show', $rfp))
            ->assertRedirect($expectedUrl);

        $this->actingAs($staff)
            ->followingRedirects()
            ->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertViewIs('lto.show')
            ->assertSee('id="section-vehicle"', false)
            ->assertSee('id="section-request"', false)
            ->assertSee('UNIFIED-RFP-01')
            ->assertSee('HON NCR 12 001 26');
    }

    public function test_transfer_show_redirects_to_unified_lto_show_for_both_source_and_destination(): void
    {
        $source = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $destination = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'SOUTH LUZON']);
        $unrelated = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'DAVAO']);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'cs_no' => 'UNIFIED-TR-01',
            'customer' => 'TRANSFER CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'SOUTH LUZON',
            'created_by' => $source->id,
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'from_area' => 'NCR',
            'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $source->id,
        ]);

        $expectedUrl = route('lto.show', [
            'record' => $record,
            'section' => 'transfer',
            'transfer_id' => $transfer->id,
            'from' => 'transfers',
        ]).'#section-transfer';

        foreach ([$source, $destination] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('transfers.show', $transfer))
                ->assertRedirect($expectedUrl);

            $this->actingAs($viewer)
                ->followingRedirects()
                ->get(route('transfers.show', $transfer))
                ->assertOk()
                ->assertViewIs('lto.show')
                ->assertSee('id="section-vehicle"', false)
                ->assertSee('id="section-transfer"', false)
                ->assertSee('UNIFIED-TR-01')
                ->assertDontSee('Edit Vehicle')
                ->assertDontSee('Delete Vehicle');
        }

        $this->actingAs($unrelated)
            ->get(route('transfers.show', $transfer))
            ->assertNotFound();
    }

    public function test_historical_transfer_without_vehicle_still_renders_on_unified_lto_show(): void
    {
        $source = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $transfer = AreaTransferRequest::create([
            'from_area' => 'NCR',
            'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_REJECTED,
            'requested_by' => $source->id,
        ]);

        $this->actingAs($source)
            ->get(route('transfers.show', $transfer))
            ->assertOk()
            ->assertViewIs('lto.show')
            ->assertViewHas('record', null)
            ->assertViewHas('vehicleTransfers', fn ($events) => $events->count() === 1)
            ->assertSee('id="section-transfer"', false);
    }

    public function test_transmittal_show_redirects_to_unified_lto_show_and_print_still_works(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'cs_no' => 'UNIFIED-TX-01',
            'customer' => 'TRANSMITTAL CUSTOMER',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-UNIFIED-TX',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 002 26',
            'status' => 'Registered',
            'requested_by' => $staff->id,
            'closed_at' => now(),
        ]);
        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 1500,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'registration_verified_at' => now(),
            'registration_verified_by' => $staff->id,
        ]);

        $disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($disk);
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $type,
                'disk' => $disk,
                'path' => $path,
                'original_name' => $name,
                'mime_type' => 'application/pdf',
                'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }

        $form = app(CustomerTransmittalWorkflow::class)->create($staff, [$record->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => true,
        ]);

        $expectedUrl = route('lto.show', [
            'record' => $record,
            'section' => 'transmittal',
            'transmittal_id' => $form->id,
            'from' => 'transmittals',
        ]).'#section-transmittal';

        $this->actingAs($staff)
            ->get(route('customer-transmittals.show', $form))
            ->assertRedirect($expectedUrl);

        $this->actingAs($staff)
            ->followingRedirects()
            ->get(route('customer-transmittals.show', $form))
            ->assertOk()
            ->assertViewIs('lto.show')
            ->assertSee('id="section-vehicle"', false)
            ->assertSee('id="section-transmittal"', false)
            ->assertSee('UNIFIED-TX-01');

        $this->actingAs($staff)
            ->get(route('customer-transmittals.print', $form))
            ->assertOk()
            ->assertViewIs('customer-transmittals.print');
    }

    public function test_rfp_section_switcher_labels_reg_and_sp_and_omits_parent_banner(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'cs_no' => 'UNIFIED-SP-01',
            'customer' => 'SP CUSTOMER',
            'status' => 'Funds Requested',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-001',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 010 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 1500,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id,
            'lto_record_id' => $record->id,
            'amount' => 1500,
        ]);

        $spRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-SP-001',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 011 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 500,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id,
            'lto_record_id' => $record->id,
            'amount' => 500,
        ]);

        foreach ([$regRfp, $spRfp] as $targetRfp) {
            $response = $this->actingAs($staff)
                ->get(route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $targetRfp->id]))
                ->assertOk()
                ->assertDontSee('rfp-short-payment-parent-banner', false)
                ->assertDontSee('unified-show-section-switcher no-print', false)
                ->assertSee($regRfp->request_series_code)
                ->assertSee($spRfp->request_series_code)
                ->assertSee('View RFP Registration')
                ->assertSee('View RFP Short Payment');

            $this->assertSame(2, substr_count($response->getContent(), '<button type="button" class="btn btn-primary" data-rfp-document-open='));
        }
    }
}
