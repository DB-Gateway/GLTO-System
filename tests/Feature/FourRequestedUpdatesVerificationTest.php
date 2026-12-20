<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\RfpSeries;
use App\Support\VehicleOtherRequestDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FourRequestedUpdatesVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function makeVehicle(User $actor, string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY 1.5 S CVT',
            'color' => 'WHITE',
            'cs_no' => $csNo,
            'customer' => 'CUSTOMER '.$csNo,
            'engine_no' => 'ENG-'.$csNo,
            'chassis_no' => 'CHS-'.$csNo,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'created_by' => $actor->id,
        ], $overrides));
    }

    private function makeRegisteredRfpVehicle(User $staff, string $csNo, string $rfpNumber, string $seriesCode, array $vehicleOverrides = []): array
    {
        $vehicle = $this->makeVehicle($staff, $csNo, array_merge([
            'status' => 'Closed',
            'yana_status' => 'Registered',
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'request_series_code' => $seriesCode,
        ], $vehicleOverrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => $rfpNumber,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => $seriesCode,
            'status' => 'Closed',
            'requested_by' => $staff->id,
            'approved_by' => $staff->id,
            'approved_date' => now(),
            'closed_by' => $staff->id,
            'closed_at' => now(),
            'total_amount' => 3500,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $vehicle->id,
            'amount' => 3500,
            'has_physical_plate' => (bool) $vehicle->has_physical_plate,
            'registration_verified_by' => $staff->id,
            'registration_verified_at' => now(),
        ]);

        foreach (['official_receipt', 'certificate_of_registration'] as $docType) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$docType}.pdf";
            Storage::disk('registration_documents')->put($path, '%PDF-1.4 test document');
            $item->registrationDocuments()->create([
                'document_type' => $docType,
                'disk' => 'registration_documents',
                'path' => $path,
                'original_name' => "{$csNo}-{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by' => $staff->id,
            ]);
        }

        return [$vehicle, $rfp, $item];
    }

    public function test_empty_short_payment_rows_are_hidden_in_group_filter_and_print_preview(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $vehA = $this->makeVehicle($staff, 'SPVAL01');
        $vehB = $this->makeVehicle($staff, 'SPEMP02');
        $payee = RfpRates::composerPayeesForArea('NCR', 'HONDA')[0] ?? 'LTO';

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-1001',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'HON NCR 12 001 26',
            'status' => 'Paid',
            'requested_by' => $staff->id,
        ]);
        foreach ([$vehA, $vehB] as $unit) {
            PaymentRequestItem::create([
                'payment_request_id' => $regRfp->id,
                'lto_record_id' => $unit->id,
                'amount' => 1500,
            ]);
        }

        // Start a group short payment draft for both vehicles
        $draftResp = $this->actingAs($staff)->postJson(route('rfp.short-payment-draft.store'), [
            'record_ids' => [$vehA->id, $vehB->id],
            'source_rfp_id' => $regRfp->id,
        ])->assertOk();
        $draftToken = $draftResp->json('token');

        // Enter a value ONLY for vehA and leave vehB completely empty in the composer autosave
        $this->actingAs($staff)->patchJson(route('rfp.short-payment-draft.update', $draftToken), [
            'short_payments' => [
                ['lto_record_id' => $vehA->id, 'item_name' => 'Penalty', 'item_description' => 'Late fee', 'amount' => '500.00'],
                ['lto_record_id' => $vehB->id, 'item_name' => '', 'item_description' => '', 'amount' => ''],
            ],
        ])->assertOk();

        // Filter: Pending Short Payment filter must ONLY include vehA (vehB hidden)
        $workflow = app(LtoRequestWorkflow::class);
        $pendingIds = $workflow->processingShortPaymentUnits(LtoRecord::query())->pluck('lto_records.id')->all();
        $this->assertSame([$vehA->id], $pendingIds);

        // Preview draft with vehA valued and vehB empty -> empty row ignored & vehB hidden from draft preview
        $suggested = RfpSeries::code('HONDA', 'NCR', '2026-12-10');
        $previewResp = $this->actingAs($staff)->post(route('rfp.draft.preview'), [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'from_region' => 'NCR',
            'from_department' => 'LTO NCR Department',
            'to_department' => 'Finance Department',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'requested_date' => '2026-12-10',
            'request_series_code' => $suggested,
            'request_series_code_manual' => '0',
            'short_payment_draft_token' => $draftToken,
            'convenience_fee' => '0.00',
            'record_ids' => [$vehA->id, $vehB->id],
            'short_payments' => [
                ['lto_record_id' => $vehA->id, 'item_name' => 'Penalty', 'item_description' => 'Late fee', 'amount' => '500.00'],
                ['lto_record_id' => $vehB->id, 'item_name' => '', 'item_description' => '', 'amount' => ''],
            ],
        ]);
        $previewResp->assertSessionHasNoErrors()->assertRedirect();
        $createUrl = $previewResp->headers->get('Location');

        // Print preview page only displays vehA, hides vehB
        $createPage = $this->actingAs($staff)->get($createUrl)->assertOk();
        $createPage->assertViewHas('selectedRecordIds', [(string) $vehA->id]);
        $createPage->assertSee('SPVAL01')->assertDontSee('SPEMP02');

        // Schedule rows helper also excludes any zero-total rows
        $shortRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-1002',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'HON NCR 12 002 26',
            'status' => 'For Approval',
            'requested_by' => $staff->id,
            'total_amount' => 500,
        ]);
        PaymentRequestItem::create(['payment_request_id' => $shortRfp->id, 'lto_record_id' => $vehA->id, 'short_type' => 'Penalty', 'amount' => 500]);
        PaymentRequestItem::create(['payment_request_id' => $shortRfp->id, 'lto_record_id' => $vehB->id, 'short_type' => 'Penalty', 'amount' => 0]);

        $scheduleRows = VehicleOtherRequestDetails::shortPaymentScheduleRows($shortRfp->fresh('items.record'));
        $this->assertCount(1, $scheduleRows);
        $this->assertSame($vehA->id, $scheduleRows->first()['lto_record_id']);
    }

    public function test_group_transmittal_shows_all_requests_and_vehicles_section_by_section_in_lto_show(): void
    {
        Storage::fake('registration_documents');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        [$veh1, $rfp1] = $this->makeRegisteredRfpVehicle($staff, 'GRP001', 'RFP-2026-12-2001', 'HON NCR 12 011 26');
        [$veh2, $rfp2] = $this->makeRegisteredRfpVehicle($staff, 'GRP002', 'RFP-2026-12-2002', 'HON NCR 12 012 26');

        $storeResp = $this->actingAs($staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$veh1->id, $veh2->id],
            'type' => CustomerTransmittal::TYPE_CASH,
            'prepared_by_name' => $staff->name,
            'received_by' => 'Dealer Rep',
        ]);
        $storeResp->assertSessionHasNoErrors()->assertRedirect();
        $transmittal = CustomerTransmittal::sole();

        // Visiting /lto/{veh1}?section=vehicle&transmittal_id={tx}&from=transmittals (even without group_view)
        // must show BOTH requests' containers and BOTH vehicles in rfp-registration-vehicles.
        $showResp = $this->actingAs($staff)->get(route('lto.show', [
            'record' => $veh1,
            'section' => 'vehicle',
            'transmittal_id' => $transmittal->id,
            'from' => 'transmittals',
        ]))->assertOk();

        $html = $showResp->getContent();
        $this->assertStringContainsString('HON NCR 12 011 26', $html);
        $this->assertStringContainsString('HON NCR 12 012 26', $html);
        $this->assertStringContainsString('CS GRP001', $html);
        $this->assertStringContainsString('CS GRP002', $html);
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'rfp-section-body rfp-registration-heading'));
        $this->assertStringContainsString('data-rfp-id="'.$rfp1->id.'"', $html);
        $this->assertStringContainsString('data-rfp-id="'.$rfp2->id.'"', $html);
    }

    public function test_dealer_can_independently_undo_or_cr_without_undoing_plate_and_resave_without_plate_error(): void
    {
        Storage::fake('registration_documents');

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'brand' => 'HONDA',
            'password' => Hash::make('secret123'),
        ]);

        [$vehicle] = $this->makeRegisteredRfpVehicle($staff, 'DLRUNDO1', 'RFP-2026-12-3001', 'HON NCR 12 021 26', [
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'outstanding_balance' => 0,
        ]);

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        // Step 1: OR/CR transmittal transmitted to Dealer
        $orCrForm = $txWorkflow->create($staff, [$vehicle->id], CustomerTransmittal::TYPE_CASH, 'Dealer', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => false,
        ]);
        $this->actingAs($staff)->post(route('customer-transmittals.upload', $orCrForm), [
            'document' => UploadedFile::fake()->create('or-cr-signed.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        // Step 2: Physical Plate transmittal transmitted to Dealer
        $plateForm = $txWorkflow->create($staff, [$vehicle->id], CustomerTransmittal::TYPE_PHYSICAL_PLATE, 'Dealer', $staff->name);
        $this->actingAs($staff)->post(route('customer-transmittals.upload', $plateForm), [
            'document' => UploadedFile::fake()->create('plate-signed.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        // Dealer uploads signed receipts and saves BOTH stages
        $this->actingAs($dealer)->post(route('lto.receipt-documents.upload', $vehicle), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'transmittal_stage' => 'or_cr',
            'dealer_received_by' => 'customer',
            'document' => UploadedFile::fake()->create('dealer-orcr.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->actingAs($dealer)->patch(route('lto.receipt-confirmation.update', $vehicle), [
            'transmittal_stage' => 'or_cr',
            'received_or' => '1',
            'received_cr' => '1',
            'received_cr_photocopy' => '1',
            'received_plate' => '0',
            'dealer_received_by' => 'customer',
        ])->assertSessionHasNoErrors();

        $this->actingAs($dealer)->post(route('lto.receipt-documents.upload', $vehicle), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'transmittal_stage' => 'plate',
            'dealer_received_by' => 'customer',
            'document' => UploadedFile::fake()->create('dealer-plate.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->actingAs($dealer)->patch(route('lto.receipt-confirmation.update', $vehicle), [
            'transmittal_stage' => 'plate',
            'received_or' => '0',
            'received_cr' => '0',
            'received_cr_photocopy' => '0',
            'received_plate' => '1',
            'dealer_received_by' => 'customer',
        ])->assertSessionHasNoErrors();

        $stages = app(DealerReceivingStage::class);
        $vehicle->refresh();
        $this->assertTrue($stages->saved($vehicle, 'or_cr'));
        $this->assertTrue($stages->saved($vehicle, 'plate'));

        // Both undo forms must be present in the HTML so either stage can be undone from its modal
        $bothSavedHtml = $this->actingAs($dealer)->get(route('lto.show', $vehicle))->assertOk()->getContent();
        $this->assertStringContainsString('id="dealer-receipt-undo-form-'.$vehicle->id.'-or_cr"', $bothSavedHtml);
        $this->assertStringContainsString('id="dealer-receipt-undo-form-'.$vehicle->id.'-plate"', $bothSavedHtml);

        // Undo OR/CR WITHOUT undoing Physical Plate
        $this->actingAs($dealer)->post(route('lto.receipt-confirmation.undo', $vehicle), [
            'transmittal_stage' => 'or_cr',
            'password' => 'secret123',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $vehicle->refresh();
        $this->assertFalse($stages->saved($vehicle, 'or_cr'));
        $this->assertTrue($stages->saved($vehicle, 'plate'));
        $this->assertNotNull($vehicle->dealer_received_plate_at);

        // Reloading shows dealer-step-3-card for or_cr again (not hidden)
        $afterUndoHtml = $this->actingAs($dealer)->get(route('lto.show', $vehicle))->assertOk()->getContent();
        $this->assertStringContainsString('dealer-step-card dealer-step-3-card', $afterUndoHtml);
        $this->assertStringContainsString('rfp-direct-download-icon', $afterUndoHtml);

        // Re-saving OR/CR succeeds cleanly without any Physical Plate error and preserves plate
        $this->actingAs($dealer)->patch(route('lto.receipt-confirmation.update', $vehicle), [
            'transmittal_stage' => 'or_cr',
            'received_or' => '1',
            'received_cr' => '1',
            'received_cr_photocopy' => '1',
            'received_plate' => '0',
            'dealer_received_by' => 'customer',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $vehicle->refresh();
        $this->assertTrue($stages->saved($vehicle, 'or_cr'));
        $this->assertTrue($stages->saved($vehicle, 'plate'));
        $this->assertNotNull($vehicle->dealer_received_plate_at);
    }

    public function test_lto_transmittal_button_only_displays_in_top_actions_once_uploaded_and_hides_upload_card(): void
    {
        Storage::fake('registration_documents');

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        [$vehicle] = $this->makeRegisteredRfpVehicle($staff, 'LTOUP01', 'RFP-2026-12-4001', 'HON NCR 12 031 26');

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $form = $txWorkflow->create($staff, [$vehicle->id], CustomerTransmittal::TYPE_CASH, 'Dealer', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => true,
        ]);

        // BEFORE upload: button must NOT appear in vehicle-show-actions rfp-actions; upload box IS visible
        $beforeHtml = $this->actingAs($staff)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'transmittal',
            'transmittal_id' => $form->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        preg_match('/<div class="vehicle-show-actions rfp-actions">.*?<\/div>/s', $beforeHtml, $beforeActionsMatch);
        $this->assertStringNotContainsString('data-transmittal-document-open', $beforeActionsMatch[0] ?? '');
        $this->assertStringNotContainsString('id="signedTransmittal" hidden', $beforeHtml);
        $this->assertStringContainsString('Upload Signed Transmittal', $beforeHtml);

        // Upload signed transmittal scan
        $this->actingAs($staff)->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->create('signed-tx.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        // AFTER upload: button STRICTLY appears in vehicle-show-actions rfp-actions; upload container is hidden; modal has Undo
        $afterHtml = $this->actingAs($staff)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'transmittal',
            'transmittal_id' => $form->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        preg_match('/<div class="vehicle-show-actions rfp-actions">.*?<\/div>/s', $afterHtml, $afterActionsMatch);
        $this->assertStringContainsString('data-transmittal-document-open="transmittal-document-modal"', $afterActionsMatch[0] ?? '');
        $this->assertMatchesRegularExpression('/rfp-registration-grid-container--embedded[^>]*hidden style="display:none;"/', $afterHtml);
        $this->assertStringContainsString(route('customer-transmittals.undo', $form), $afterHtml);

        // Undo from modal brings upload container back and removes top action button
        $this->actingAs($staff)->post(route('customer-transmittals.undo', $form), [
            'return_record_id' => $vehicle->id,
            'from' => 'transmittals',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $revertedHtml = $this->actingAs($staff)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'transmittal',
            'transmittal_id' => $form->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        preg_match('/<div class="vehicle-show-actions rfp-actions">.*?<\/div>/s', $revertedHtml, $revertedActionsMatch);
        $this->assertStringNotContainsString('data-transmittal-document-open', $revertedActionsMatch[0] ?? '');
        $this->assertDoesNotMatchRegularExpression('/rfp-registration-grid-container--embedded[^>]*hidden style="display:none;"/', $revertedHtml);
    }

    public function test_cnc_bank_company_transmittal_moves_to_header_button_with_modal_undo_once_uploaded(): void
    {
        Storage::fake('registration_documents');

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        [$vehicle] = $this->makeRegisteredRfpVehicle($staff, 'CNCUP01', 'RFP-2026-12-5001', 'HON NCR 12 041 26', [
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 150000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $txWorkflow->create($staff, [$vehicle->id], CustomerTransmittal::TYPE_FINANCING, 'CNC Team', $staff->name, [
            'destination' => 'cnc',
            'original_cr' => true,
            'physical_plate' => false,
        ]);
        $this->actingAs($staff)->post(route('customer-transmittals.upload', $cncForm), [
            'document' => UploadedFile::fake()->create('cnc-signed.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        // BEFORE CNC uploads Bank/Company receipt: upload card is visible, no Bank/Company button in header
        $beforeHtml = $this->actingAs($cnc)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'vehicle',
            'transmittal_id' => $cncForm->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-undo-form="cnc-bank-receipt-undo-form-'.$cncForm->id.'"', $beforeHtml);
        $this->assertStringContainsString('Upload document', $beforeHtml);
        $this->assertDoesNotMatchRegularExpression('/dealer-step-card dealer-step-3-card[^>]*hidden style="display:none;"/', $beforeHtml);

        // CNC uploads Bank/Company receipt
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt_form' => $cncForm->id,
            'return_record_id' => $vehicle->id,
            'bank_receipt' => UploadedFile::fake()->create('bank-receipt.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        // AFTER upload: header shows button with data-undo-form, upload card is hidden
        $afterHtml = $this->actingAs($cnc)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'vehicle',
            'transmittal_id' => $cncForm->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('data-undo-form="cnc-bank-receipt-undo-form-'.$cncForm->id.'"', $afterHtml);
        $this->assertStringContainsString('id="cnc-bank-receipt-undo-form-'.$cncForm->id.'"', $afterHtml);
        $this->assertMatchesRegularExpression('/dealer-step-card dealer-step-3-card[^>]*hidden style="display:none;"/', $afterHtml);

        // Undoing reverts upload and restores the upload card
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.undo', $cncForm), [
            'return_record_id' => $vehicle->id,
        ])->assertSessionHasNoErrors();

        $revertedHtml = $this->actingAs($cnc)->get(route('lto.show', [
            'record' => $vehicle,
            'section' => 'vehicle',
            'transmittal_id' => $cncForm->id,
            'from' => 'transmittals',
        ]))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-undo-form="cnc-bank-receipt-undo-form-'.$cncForm->id.'"', $revertedHtml);
        $this->assertDoesNotMatchRegularExpression('/dealer-step-card dealer-step-3-card[^>]*hidden style="display:none;"/', $revertedHtml);
    }
}
