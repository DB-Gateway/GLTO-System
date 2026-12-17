<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TransferredCustomerTransmittalTest extends TestCase
{
    use RefreshDatabase;

    public function test_returned_transfer_uses_area_transfers_accept_and_transmit_to_dealer_keeping_destination_series_code(): void
    {
        [$record, $rfp, $transfer, $originStaff, $destinationStaff, $destinationSupervisor] = $this->acceptTransfer(
            balance: 0,
            originArea: 'SOUTH LUZON',
            originBranch: 'HONDA CAINTA',
        );
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $otherSupervisor = $this->operator('CEBU', User::ROLE_LTO_SUPERVISOR);
        $otherDestinationStaff = $this->operator('NCR');
        $originDealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'region' => 'SOUTH LUZON',
            'branch' => 'HONDA CAINTA',
            'brand' => 'HONDA',
            'status' => 'active',
        ]);
        $centralAdmin = User::factory()->create([
            'role' => User::ROLE_CENTRAL_ADMIN,
            'region' => 'SOUTH LUZON',
            'status' => 'active',
        ]);
        $gm = User::factory()->create([
            'role' => User::ROLE_GM,
            'region' => 'SOUTH LUZON',
            'branch' => 'HONDA CAINTA',
            'brand' => 'HONDA',
            'status' => 'active',
        ]);

        $destinationSeriesCode = $rfp->request_series_code;
        $this->assertNotEmpty($destinationSeriesCode);
        $this->assertStringContainsString('NCR', $destinationSeriesCode);
        $this->assertSame($destinationSeriesCode, $record->fresh()->request_series_code);

        $item = $rfp->items()->sole();
        $registration = [$rfp, $item];
        $prepare = ['type' => 'transferred', 'record_ids' => [$record->id]];
        $plate = ['has_physical_plate' => true, 'physical_plate_confirmed' => true];
        $originalCr = ['has_original_cr' => true, 'original_cr_confirmed' => true];
        $registrationFiles = $this->registrationFiles();

        foreach ([$originSupervisor, $originStaff, $otherSupervisor, $otherDestinationStaff] as $viewer) {
            $this->actingAs($viewer)->postJson(route('rfp.registration.upload', $registration), $registrationFiles)
                ->assertForbidden();
            $this->patchJson(route('rfp.registration.original-cr', $registration), $originalCr)->assertForbidden();
            $this->patchJson(route('rfp.registration.physical-plate', $registration), $plate)->assertForbidden();
        }

        // Destination staff completes registration (Original CR, OR/CR, Physical Plate).
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.original-cr', $registration), $originalCr)->assertOk();
        $this->actingAs($destinationSupervisor)->postJson(route('customer-transmittals.store'), $prepare)->assertUnprocessable();

        $this->actingAs($destinationStaff)->post(route('rfp.registration.upload', $registration), $registrationFiles)
            ->assertSessionHasNoErrors();
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.physical-plate', $registration), $plate)->assertOk();
        $this->assertTrue($rfp->fresh()->registrationRequirementsComplete());
        $this->assertSame($destinationStaff->id, $record->fresh()->original_cr_confirmed_by);

        $destinationVehicle = $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('class="transfer-show-page"', false)
            ->assertSeeInOrder(['id="section-transfer"', 'id="section-request"'], false)
            ->assertDontSee('table-card rfp-section-body', false);
        $this->assertTransferredRegistrationTimeline($destinationVehicle->viewData('timelineSteps'));

        // Destination staff cannot create transferred transmittal; destination supervisor creates it.
        $attempt = $this->postJson(route('customer-transmittals.store'), $prepare);
        $this->assertContains($attempt->getStatusCode(), [403, 422]);

        $this->actingAs($destinationSupervisor)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => 'transferred']))
            ->assertOk()
            ->assertSee($record->cs_no)
            ->assertDontSee('Prepare Return')
            ->assertSee('data-transmittal-type="transferred"', false)
            ->assertSee('data-transfer-origin-area="SOUTH LUZON"', false)
            ->assertSee('data-transmittal-group-prepare', false);
        $this->actingAs($destinationSupervisor)->get(route('customer-transmittals.create', $prepare))->assertOk()
            ->assertViewHas('type', 'transferred');
        $this->postJson(route('customer-transmittals.store'), [...$prepare, 'type' => 'cash'])->assertUnprocessable();
        $this->post(route('customer-transmittals.store'), $prepare)->assertSessionHasNoErrors();

        $form = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($form);
        $this->assertNull($record->fresh()->customer_transmittal_id);
        $this->assertSame($form->id, $transfer->fresh()->return_transmittal_id);
        $this->assertSame(CustomerTransmittal::TYPE_TRANSFERRED, $form->type);
        $this->assertSame('origin_lto', $form->document_plan['destination']);
        $this->assertSame('NCR', $form->document_plan['from_area']);
        $this->assertSame('SOUTH LUZON', $form->document_plan['to_area']);
        $this->assertEqualsCanonicalizing(['or', 'cr_copy', 'original_cr', 'physical_plate'], $form->documentsForRecord($record));
        $this->assertSame($destinationSupervisor->id, $form->prepared_by);

        $showForm = route('customer-transmittals.show', $form);
        $preview = route('customer-transmittals.preview', $form);
        $receipt = route('lto.receipt', [$record, 'transmittal_stage' => 'combined']);
        $confirmReceipt = route('lto.receipt-confirmation.update', $record);

        // Before destination uploads the signed return transmittal, origin cannot see or accept it.
        $this->actingAs($originSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0)
            ->assertDontSee('dashboardTransferCustomerTransmittalTitle', false)
            ->assertDontSee('transfer_customer_pending', false);
        $this->get($showForm)->assertNotFound();
        $this->get($preview)->assertNotFound();
        $this->get($receipt)->assertForbidden();
        $this->patchJson($confirmReceipt, $this->receivedItems(true))->assertForbidden();
        $this->post(route('transfers.accept-return'), [
            'transfer_ids' => [$transfer->id],
            'destination' => 'dealer',
        ])->assertSessionHasErrors('transfer_ids');

        // Destination supervisor uploads signed return transmittal.
        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.upload', $form), [
            'document' => $this->pdf('signed-transfer.pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($form->fresh()->isTransmitted());
        $this->assertTrue($transfer->fresh()->isAwaitingReturnAcceptance());

        // Origin LTO (Supervisor & Staff): NO Customer Transmittal card; Transfer in counts returned transfer and points to Area Transfers.
        foreach ([$originSupervisor, $originStaff] as $viewer) {
            $dashboard = $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertViewHas('transferOutCount', 0)
                ->assertViewHas('transferInCount', 1)
                ->assertDontSee('dashboardTransferCustomerTransmittalTitle', false)
                ->assertDontSee('transfer_customer_pending', false)
                ->assertDontSee('transfer_customer_completed', false);
            $dashboardXpath = $this->xpath($dashboard->getContent());
            $transferCard = '//section[@aria-labelledby="dashboardTransfersTitle"]';
            $transferIn = $transferCard.'//a[.//span[normalize-space(.)="Transfer in"]]';
            $this->assertSame(0, $dashboardXpath->query('//section[@aria-labelledby="dashboardTransferCustomerTransmittalTitle"]')->length);
            $this->assertSame('0', $dashboardXpath->evaluate('normalize-space('.$transferCard.'//a[.//span[normalize-space(.)="Transfer out"]]//span[@class="dashboard-ongoing-status-count"])'));
            $this->assertSame('1', $dashboardXpath->evaluate('normalize-space('.$transferIn.'//span[@class="dashboard-ongoing-status-count"])'));
            $this->assertSame(
                route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']),
                $dashboardXpath->evaluate('string('.$transferIn.'/@href)')
            );

            // LTO users are forbidden from Dealer customer receiving endpoints.
            $this->get($receipt)->assertForbidden();
            $this->patchJson($confirmReceipt, $this->receivedItems(true))->assertForbidden();
            $this->post(route('lto.receipt-documents.upload', $record), [
                'transmittal_stage' => 'combined',
                'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
                'document' => $this->pdf('lto-forbidden-receipt.pdf'),
            ])->assertForbidden();

            // Returned transfer appears in Area Transfers with unified heading button (no inline cell button, no accept-return modal) and select-all modals.
            $transfersHtml = $this->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
                ->assertOk()
                ->assertSee($record->cs_no)
                ->assertSee('Returned · Awaiting Acceptance')
                ->assertSee('Transmit')
                ->assertDontSee('Accept and Transmit')
                ->assertDontSee('id="transferAcceptReturnModal"', false)
                ->assertSee('id="transferAcceptReturnForm"', false)
                ->assertSee('id="selectTransferActionModal"', false)
                ->assertSee('id="selectTransferGroupModal"', false)
                ->getContent();
            $transfersXpath = $this->xpath($transfersHtml);
            $this->assertSame(0, $transfersXpath->query('//table[@id="unifiedProcessingTable"]//button[@data-return-accept-trigger]')->length);
            $this->assertSame(1, $transfersXpath->query('//div[contains(@class,"unified-table-heading")]//button[@id="vehicleTransferPrepareBtn" and @data-transfer-prepare and @disabled]')->length);
            $this->assertSame('Transmit', $transfersXpath->evaluate('normalize-space(//button[@id="vehicleTransferPrepareBtn"]//span[@data-transfer-action-label])'));
            $this->assertSame(1, $transfersXpath->query('//input[@data-return-accept-box and @value="'.$transfer->id.'"]')->length);

            // Origin LTO views lto.show: transfer-show-page visible, table-card rfp-section-body removed,
            // and "Transmittal to SOUTH LUZON LTO" opens the signed transmittal modal uploaded by NCR LTO.
            $originVehicle = $this->get(route('lto.show', $record))->assertOk()
                ->assertSee('class="transfer-show-page"', false)
                ->assertDontSee('table-card rfp-section-body', false)
                ->assertDontSee('Registration in NCR')
                ->assertSee('Transmit')
                ->assertDontSee('Accept and Transmit')
                ->assertSee('Transmittal to SOUTH LUZON LTO')
                ->assertSee('Signed transmittal uploaded by NCR LTO');
            $vehicleXpath = $this->xpath($originVehicle->getContent());
            $modalId = 'transfer-return-transmittal-modal-'.$transfer->id.'-'.$form->id;
            $this->assertSame(1, $vehicleXpath->query('//button[@data-transfer-return-modal-open="'.$modalId.'" and contains(normalize-space(.), "Transmittal to SOUTH LUZON LTO")]')->length);
            $this->assertSame(1, $vehicleXpath->query('//div[@id="'.$modalId.'" and @data-transfer-return-modal]//iframe[@src="'.$preview.'"]')->length);

            // Signed transmittal PDF preview is readable by Origin LTO.
            $this->get($preview)->assertOk()->assertHeader('Content-Type', 'application/pdf');

            $originSteps = $originVehicle->viewData('timelineSteps');
            $this->assertTransferredRegistrationTimeline($originSteps);
            $this->assertSame([
                'Registration Request Submitted in NCR',
                'LTO Documents Processing',
                'Other LTO Dept. Back to SOUTH LUZON',
                'Return Accepted in SOUTH LUZON',
            ], array_column(array_slice($originSteps, -4), 'title'));
            $this->assertSame(['completed', 'current'], array_column(array_slice($originSteps, -2), 'status'));
        }

        // Unrelated area cannot see the return transfer or signed form.
        $this->actingAs($otherSupervisor)->get($preview)->assertNotFound();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('transferInCount', 0);

        // Origin Supervisor clicks "Accept and Transmit" -> directly navigates to Transmittals table defaulted to Dealer.
        $acceptResponse = $this->actingAs($originSupervisor)->post(route('transfers.accept-return'), [
            'transfer_ids' => [$transfer->id],
        ]);
        $acceptResponse->assertSessionHasNoErrors();
        $acceptLocation = (string) $acceptResponse->headers->get('Location');
        $this->assertStringContainsString('/customer-transmittals', $acceptLocation);
        $this->assertStringContainsString('transmittal_status=pending_transit', $acceptLocation);
        $this->assertStringContainsString('type=cash', $acceptLocation);
        $this->assertStringNotContainsString('accepted_record_ids', $acceptLocation);

        $transfer->refresh();
        $record->refresh();
        $this->assertTrue($transfer->isReturnAccepted());
        $this->assertSame($originSupervisor->id, $transfer->return_accepted_by);
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->assertSame('HONDA CAINTA', $record->branch);
        // Destination Series Code is KEPT!
        $this->assertSame($destinationSeriesCode, $record->request_series_code);

        // Origin Dashboard Transfer in drops to 0 after acceptance.
        $this->actingAs($originSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferInCount', 0);

        // Destination supervisor can no longer undo the signed return transmittal once origin accepted it.
        $this->actingAs($destinationSupervisor)->postJson(route('customer-transmittals.undo', $form))
            ->assertUnprocessable();
        $this->assertTrue($form->fresh()->isTransmitted());

        // Following redirect lands on customer-transmittals table defaulted to Dealer (cash) with vehicle listed.
        $transmittalLanding = $this->actingAs($originSupervisor)->get($acceptLocation)->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('id="transmittalGroupDestination"', false);
        $landingXpath = $this->xpath($transmittalLanding->getContent());
        $this->assertSame(1, $landingXpath->query('//select[@id="transmittalGroupDestination"]/option[@value="cash" and @selected]')->length);

        // Origin creates and uploads the normal Dealer Transmittal (preserving destination series code & keeping signed return modal).
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => 'cash',
            'include_destination' => 'dealer',
            'include_original_cr' => true,
            'include_physical_plate' => true,
        ])->assertSessionHasNoErrors();

        $dealerForm = $record->fresh()->customerTransmittal;
        $this->assertNotNull($dealerForm);
        $this->assertNotSame($form->id, $dealerForm->id);
        $this->assertSame($form->id, $record->fresh()->transferred_transmittal_id);
        $this->assertSame($destinationSeriesCode, $record->fresh()->request_series_code);

        $this->actingAs($originSupervisor)->post(route('customer-transmittals.upload', $dealerForm), [
            'document' => $this->pdf('signed-dealer-transmittal.pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($dealerForm->fresh()->isTransmitted());

        // Origin LTO STILL sees the "Transmittal to SOUTH LUZON LTO" signed modal button on lto.show after transmitting to Dealer!
        $originPostTransmittal = $this->actingAs($originSupervisor)->get(route('lto.show', $record))->assertOk()
            ->assertSee('class="transfer-show-page"', false)
            ->assertDontSee('table-card rfp-section-body', false)
            ->assertSee('Transmittal to SOUTH LUZON LTO')
            ->assertSee('Signed transmittal uploaded by NCR LTO');
        $postXpath = $this->xpath($originPostTransmittal->getContent());
        $modalId = 'transfer-return-transmittal-modal-'.$transfer->id.'-'.$form->id;
        $this->assertSame(1, $postXpath->query('//button[@data-transfer-return-modal-open="'.$modalId.'"]')->length);

        // Non-LTO users (Dealer, Central Admin, GM) NEVER see transfer-show-page, #section-transfer, or table-card rfp-section-body.
        foreach ([$originDealer, $centralAdmin, $gm] as $nonLto) {
            $this->actingAs($nonLto)->get(route('transfers.show', $transfer))->assertForbidden();
            $this->get($preview)->assertNotFound();
            $this->get(route('lto.show', [
                'record' => $record,
                'section' => 'transfer',
                'transfer_id' => $transfer->id,
            ]))->assertOk()
                ->assertDontSee('class="transfer-show-page"', false)
                ->assertDontSee('id="section-transfer"', false)
                ->assertDontSee('table-card rfp-section-body', false)
                ->assertDontSee('Transmittal to SOUTH LUZON LTO');
        }

        // Origin Dealer sees vehicle details with preserved destination Series Code, can preview OR/CR,
        // and completes standard Customer Receiving just like a normal RFP Registration Transmittal!
        $this->actingAs($originDealer)->get(route('lto.show', $record))->assertOk()
            ->assertSee('id="dealer-receipt-documents"', false)
            ->assertDontSee('class="transfer-show-page"', false)
            ->assertDontSee('table-card rfp-section-body', false);
        $this->actingAs($originDealer)->get(route('lto.index'))->assertOk()
            ->assertSee($destinationSeriesCode);

        foreach ($item->registrationDocuments()->get() as $regDoc) {
            $this->actingAs($originDealer)->get(route('rfp.registration.preview', [$rfp, $item, $regDoc]))->assertOk();
        }

        $this->actingAs($originDealer)->get($receipt)->assertOk()->assertSee($record->cs_no);
        $this->uploadCustomerReceipt($record);
        $receiptDoc = $record->dealerReceiptDocuments()->sole();
        $this->get(route('lto.receipt-documents.preview', [$record, $receiptDoc]))->assertOk();
        $this->patch($confirmReceipt, $this->receivedItems(true))->assertSessionHasNoErrors();

        $record->refresh();
        $this->assertTrue($record->dealerReceiptComplete());
        $this->assertSame($originDealer->id, $record->dealer_receipt_updated_by);
        $this->assertTrue($record->hasCompletedTransmittal());
        $this->assertSame($destinationSeriesCode, $record->request_series_code);
    }

    public function test_origin_accepts_and_transmits_financed_returned_transfer_to_cnc_and_dealer_keeping_destination_series_code(): void
    {
        [$record, $rfp, $transfer, $originStaff, $destinationStaff, $destinationSupervisor] = $this->acceptTransfer(
            balance: 250000,
            originArea: 'CEBU',
            originBranch: 'HONDA CEBU CITY',
        );
        $destinationSeriesCode = $rfp->request_series_code;
        $this->assertStringContainsString('NCR', $destinationSeriesCode);

        $item = $rfp->items()->sole();
        $registration = [$rfp, $item];
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.original-cr', $registration), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk();
        $this->post(route('rfp.registration.upload', $registration), [
            ...$this->registrationFiles(), 'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertSessionHasNoErrors();

        // Destination supervisor prepares & uploads signed return transmittal to CEBU LTO.
        $this->actingAs($destinationSupervisor)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
        ])->assertUnprocessable();
        $this->post(route('customer-transmittals.store'), [
            'type' => CustomerTransmittal::TYPE_TRANSFERRED,
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors();

        $returnForm = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);
        $this->assertSame($returnForm->id, $transfer->fresh()->return_transmittal_id);
        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.upload', $returnForm), [
            'document' => $this->pdf('signed-transfer-cebu.pdf'),
        ])->assertSessionHasNoErrors();

        // Origin Staff sees returned transfer in Area Transfers & accepts with destination = CNC.
        $this->actingAs($originStaff)->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('Transmit')
            ->assertDontSee('Accept and Transmit');

        $acceptResponse = $this->actingAs($originStaff)->post(route('transfers.accept-return'), [
            'transfer_ids' => [$transfer->id],
        ]);
        $acceptResponse->assertSessionHasNoErrors();
        $acceptLocation = (string) $acceptResponse->headers->get('Location');
        $this->assertStringContainsString('/customer-transmittals', $acceptLocation);
        $this->assertStringContainsString('transmittal_status=pending_transit', $acceptLocation);
        $this->assertStringContainsString('type=cash', $acceptLocation);
        $this->assertStringNotContainsString('accepted_record_ids', $acceptLocation);

        $transfer->refresh();
        $record->refresh();
        $this->assertTrue($transfer->isReturnAccepted());
        $this->assertSame('CEBU', $record->region);
        $this->assertSame('HONDA CEBU CITY', $record->branch);
        $this->assertSame($destinationSeriesCode, $record->request_series_code);

        // Landing on Transmittals table defaults to Dealer (cash), and switching to CNC (financing) also shows the financed vehicle.
        $dealerLanding = $this->actingAs($originStaff)->get($acceptLocation)->assertOk()
            ->assertSee($record->cs_no);
        $this->assertSame(1, $this->xpath($dealerLanding->getContent())->query('//select[@id="transmittalGroupDestination"]/option[@value="cash" and @selected]')->length);
        $cncLanding = $this->actingAs($originStaff)->get(route('customer-transmittals.index', [
            'transmittal_status' => 'pending_transit',
            'type' => CustomerTransmittal::TYPE_FINANCING,
        ]))->assertOk()->assertSee($record->cs_no);
        $this->assertSame(1, $this->xpath($cncLanding->getContent())->query('//select[@id="transmittalGroupDestination"]/option[@value="financing" and @selected]')->length);

        // Origin Staff prepares & uploads CNC Original CR transmittal AND Dealer OR/CR+Plate transmittal.
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
        ])->assertSessionHasNoErrors();
        $cncForm = $record->fresh()->originalCrTransmittal;
        $this->assertNotNull($cncForm);
        $this->assertTrue($cncForm->isCncDestination());
        $this->assertSame(['original_cr'], $cncForm->documentsForRecord($record));
        $this->actingAs($originStaff)->post(route('customer-transmittals.upload', $cncForm), [
            'document' => $this->pdf('signed-cnc.pdf'),
        ])->assertSessionHasNoErrors();

        $this->actingAs($originStaff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => 'cash',
            'include_destination' => 'dealer',
            'include_original_cr' => false,
            'include_physical_plate' => true,
        ])->assertSessionHasNoErrors();
        $dealerForm = $record->fresh()->customerTransmittal;
        $this->assertNotNull($dealerForm);
        $this->actingAs($originStaff)->post(route('customer-transmittals.upload', $dealerForm), [
            'document' => $this->pdf('signed-cebu-dealer.pdf'),
        ])->assertSessionHasNoErrors();

        // VisMin CNC sees vehicle & confirms Bank Transmittal; NEVER sees transfer-show-page or return form.
        $cnc = $this->operator(User::CNC_VISMIN, User::ROLE_CNC);
        $otherCnc = $this->operator(User::CNC_LUZON, User::ROLE_CNC);
        $bank = route('lto.bank-transmittal.update', $record);
        $bankConfirmation = ['completed' => true, 'confirmed' => true];

        $this->actingAs($otherCnc)->get(route('lto.show', $record))->assertNotFound();
        $this->patchJson($bank, $bankConfirmation)->assertNotFound();

        $this->actingAs($cnc)->get(route('transfers.show', $transfer))->assertForbidden();
        $this->get(route('customer-transmittals.preview', $returnForm))->assertNotFound();
        $this->get(route('lto.index'))->assertOk()->assertSee($destinationSeriesCode);
        $this->get(route('lto.show', [$record, 'section' => 'transfer', 'transfer_id' => $transfer->id]))->assertOk()
            ->assertDontSee('class="transfer-show-page"', false)
            ->assertDontSee('id="section-transfer"', false)
            ->assertDontSee('table-card rfp-section-body', false);
        $this->patchJson($bank, $bankConfirmation)->assertOk();
        $this->assertTrue($record->fresh()->hasBankTransmittalCompleted());

        // Origin Dealer (HONDA CEBU CITY) completes receiving (OR + CR Copy + Plate; no Original CR for financing).
        $originDealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'region' => 'CEBU',
            'branch' => 'HONDA CEBU CITY',
            'brand' => 'HONDA',
            'status' => 'active',
        ]);
        $this->actingAs($originDealer)->get(route('lto.show', $record))->assertOk()
            ->assertDontSee('class="transfer-show-page"', false)
            ->assertDontSee('table-card rfp-section-body', false);
        $this->get(route('lto.index'))->assertOk()->assertSee($destinationSeriesCode);
        $this->uploadCustomerReceipt($record);
        $this->patchJson(route('lto.receipt-confirmation.update', $record), $this->receivedItems(true))->assertUnprocessable();
        $this->patch(route('lto.receipt-confirmation.update', $record), $this->receivedItems(false))->assertSessionHasNoErrors();

        $record->refresh();
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertTrue($record->dealerReceiptComplete());
        $this->assertTrue($record->hasCompletedTransmittal());
        $this->assertSame($destinationSeriesCode, $record->request_series_code);

        // Origin Staff timeline shows return accepted + standard Dealer & CNC steps completed.
        $completedSteps = $this->actingAs($originStaff)->get(route('lto.show', $record))->assertOk()->viewData('timelineSteps');
        $titles = array_column($completedSteps, 'title');
        $this->assertContains('Other LTO Dept. Back to CEBU', $titles);
        $this->assertContains('Return Accepted in CEBU', $titles);
        $this->assertSame(array_fill(0, count($completedSteps), 'completed'), array_column($completedSteps, 'status'));
    }

    private function assertTransferredRegistrationTimeline(array $steps): void
    {
        $this->assertSame(range(1, count($steps)), array_column($steps, 'step_number'));
        $docStep = collect($steps)->firstWhere('title', 'LTO Documents Processing');
        $this->assertNotNull($docStep);
        $this->assertSame('completed', $docStep['status']);
        $this->assertSame([
            'Official Receipt (Copy)' => 'Yes',
            'Certificate of Registration (Copy)' => 'Yes',
            'Certificate of Registration (Original)' => 'Yes',
            'Physical Plate' => 'Yes',
        ], $docStep['requirements']);
    }

    private function acceptTransfer(int $balance = 0, string $originArea = 'SOUTH LUZON', string $originBranch = 'HONDA CAINTA'): array
    {
        ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 1000]);
        $originStaff = $this->operator($originArea);
        $destinationStaff = $this->operator('NCR');
        $destinationSupervisor = $this->operator('NCR', User::ROLE_LTO_SUPERVISOR);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'TRANSFER-'.(LtoRecord::count() + 1),
            'customer' => 'TRANSFER CUSTOMER', 'region' => $originArea, 'branch' => $originBranch,
            'engine_no' => 'ENGINE001', 'chassis_no' => 'CHASSIS001',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $originStaff->id,
            'outstanding_balance' => $balance,
            'transmittal_type' => $balance > 0 ? 'Financing' : 'Cash',
            'financing_company' => $balance > 0 ? 'BDO' : null,
        ]);

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'NCR',
        ])->assertSessionHas('success');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 1)
            ->assertViewHas('transferInCount', 0);
        $this->actingAs($destinationSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 1);
        $destinationIncomingHtml = $this->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertDontSee('Accept and Transmit')
            ->getContent();
        $destinationIncomingXpath = $this->xpath($destinationIncomingHtml);
        $this->assertSame('Accept', $destinationIncomingXpath->evaluate('normalize-space(//button[@id="vehicleTransferPrepareBtn"]//span[@data-transfer-action-label])'));
        $transfer = $record->transferRequests()->sole();
        $this->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferInCount', 0);
        $this->actingAs($originStaff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0);

        $this->actingAs($destinationStaff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return [$record->fresh(), PaymentRequest::sole(), $transfer->fresh(), $originStaff, $destinationStaff, $destinationSupervisor];
    }

    private function uploadCustomerReceipt(LtoRecord $record): void
    {
        $this->post(route('lto.receipt-documents.upload', $record), [
            'transmittal_stage' => 'combined', 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => $this->pdf('signed-receipt.pdf'),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function receivedItems(bool $originalCr): array
    {
        return [
            'transmittal_stage' => 'combined', 'received_or' => true, 'received_cr_photocopy' => true,
            'received_cr' => $originalCr, 'received_plate' => true, 'dealer_received_by' => LtoRecord::RECEIVED_BY_CUSTOMER,
        ];
    }

    private function registrationFiles(): array
    {
        $identity = '<p>ADDRESS: 123 SAMPLE STREET</p><p>PLATE NO: ABC 1234</p><p>FILE NO: 001234567890</p>';

        return [
            'official_receipt' => $this->registrationPdf('TRANSFER CUSTOMER OR.pdf',
                '<h1>OFFICIAL RECEIPT</h1><p>RECEIVED FROM: TRANSFER CUSTOMER</p>'.$identity,
            ),
            'certificate_of_registration' => $this->registrationPdf('TRANSFER CUSTOMER CR.pdf',
                '<h1>CERTIFICATE OF REGISTRATION</h1><p>REGISTERED OWNER: TRANSFER CUSTOMER</p>'.$identity
                .'<p>ENGINE NO.: ENGINE001</p><p>CHASSIS NO.: CHASSIS001</p>',
            ),
        ];
    }

    private function registrationPdf(string $name, string $html): UploadedFile
    {
        $pdf = new Dompdf;
        $pdf->loadHtml($html);
        $pdf->render();

        return UploadedFile::fake()->createWithContent($name, $pdf->output());
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function operator(string $area, string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => 'active']);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);

        return new \DOMXPath($dom);
    }
}
