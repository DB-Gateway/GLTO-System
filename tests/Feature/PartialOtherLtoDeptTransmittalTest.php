<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PartialOtherLtoDeptTransmittalTest extends TestCase
{
    use RefreshDatabase;

    public function test_other_lto_dept_can_transmit_cash_vehicle_without_plate_or_original_cr_and_origin_confirms_later(): void
    {
        [$record, $rfp, $transfer, $originStaff, $destinationStaff, $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 0,
            originArea: 'SOUTH LUZON',
            originBranch: 'HONDA CAINTA',
            attachOrCr: false,
        );
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $prepare = ['type' => CustomerTransmittal::TYPE_TRANSFERRED, 'record_ids' => [$record->id]];

        // Still blocked before OR & CR Copy are uploaded.
        $this->actingAs($destinationSupervisor)
            ->postJson(route('customer-transmittals.store'), $prepare)
            ->assertUnprocessable();

        // Upload OR & CR Copy ONLY (has_physical_plate = false, has_original_cr = false).
        $this->attachRegistrationDocuments($rfp, $destinationStaff);

        // Destination Supervisor sees the vehicle selectable under Other LTO Dept.
        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => CustomerTransmittal::TYPE_TRANSFERRED]))
            ->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('data-transmittal-type="transferred"', false)
            ->assertSee('data-transfer-origin-area="SOUTH LUZON"', false);

        // Preview and create succeed without Physical Plate or Original CR confirmed.
        $previewHtml = $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.create', $prepare))
            ->assertOk()
            ->assertViewHas('type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->assertDontSee('Yes (for CNC)')
            ->getContent();
        $xpath = $this->xpath($previewHtml);
        $this->assertSame('Yes', trim($xpath->evaluate('string(//td[@data-preview-doc="received_or"])')));
        $this->assertSame('Yes', trim($xpath->evaluate('string(//td[@data-preview-doc="received_cr_photocopy"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_cr"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_plate"])')));

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();

        $returnForm = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);
        $this->assertSame(CustomerTransmittal::TYPE_TRANSFERRED, $returnForm->type);
        $this->assertSame(['or', 'cr_copy'], $returnForm->document_plan['documents']);
        $this->assertSame(['or', 'cr_copy'], $returnForm->documentsForRecord($record->fresh()));
        $this->assertFalse((bool) ($returnForm->vehicleSnapshot($record->id)['original_cr_for_cnc'] ?? false));

        // Destination Supervisor uploads signed return scan.
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $returnForm), ['document' => $this->pdf('signed-partial-return.pdf')])
            ->assertSessionHasNoErrors();
        $this->assertTrue($returnForm->fresh()->isTransmitted());
        // Partial return stays in Destination's Pending Transmittal until Plate & Original CR are also transmitted.
        $this->assertFalse($record->fresh()->hasCompletedTransmittal($destinationSupervisor));

        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee($record->cs_no);

        // Origin accepts the returned transfer.
        $this->actingAs($originSupervisor)
            ->post(route('transfers.accept-return'), ['transfer_ids' => [$transfer->id]])
            ->assertSessionHasNoErrors();

        $record->refresh();
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->assertFalse((bool) $record->has_physical_plate);
        $this->assertFalse((bool) $record->has_original_cr);

        // Origin sees vehicle in Pending Transmittal and sees confirmation controls on lto.show.
        $this->actingAs($originSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => CustomerTransmittal::TYPE_CASH]))
            ->assertOk()
            ->assertSee($record->cs_no);

        $this->actingAs($originSupervisor)
            ->get(route('lto.show', $record))
            ->assertOk()
            ->assertSee('data-saved-physical-plate', false)
            ->assertSee('data-saved-original-cr', false);

        // Origin transmits OR + CR Copy to Dealer immediately (without Plate or Original CR).
        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_CASH,
                'step_destination' => 'dealer',
                'include_original_cr' => false,
                'include_physical_plate' => false,
            ])
            ->assertSessionHasNoErrors();
        $dealerStep1 = $record->fresh()->customerTransmittal;
        $this->assertNotNull($dealerStep1);
        $this->assertSame(['or', 'cr_copy'], $dealerStep1->documentsForRecord($record->fresh()));

        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.upload', $dealerStep1), ['document' => $this->pdf('dealer-step1.pdf')])
            ->assertSessionHasNoErrors();

        // Still Pending Transmittal in Origin until Plate and Original CR are confirmed and transmitted.
        $this->actingAs($originSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee($record->cs_no);

        // Later, Origin confirms Physical Plate and Original CR directly on the returned vehicle.
        $this->actingAs($originSupervisor)
            ->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertOk()
            ->assertJson(['has_physical_plate' => true]);

        $this->actingAs($originSupervisor)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk()
            ->assertJson(['has_original_cr' => true]);

        // Origin can undo an un-transmitted confirmation before Dealer follow-up, then re-confirm.
        $this->actingAs($originSupervisor)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => false,
                'original_cr_confirmed' => true,
            ])
            ->assertOk()
            ->assertJson(['has_original_cr' => false]);
        $this->actingAs($originSupervisor)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        // Origin prepares & uploads follow-up Dealer transmittal for Original CR + Physical Plate.
        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE,
            ])
            ->assertSessionHasNoErrors();
        $followUp = $record->fresh()->physicalPlateTransmittal;
        $this->assertNotNull($followUp);
        $this->assertEqualsCanonicalizing(['original_cr', 'physical_plate'], $followUp->documentsForRecord($record->fresh()));

        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.upload', $followUp), ['document' => $this->pdf('dealer-followup.pdf')])
            ->assertSessionHasNoErrors();

        $this->assertTrue($record->fresh()->hasAllLtoDocumentsTransmitted());
    }

    public function test_other_lto_dept_financing_without_original_cr_does_not_mark_original_cr_for_cnc(): void
    {
        [$record, $rfp, $transfer, $originStaff, $destinationStaff, $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 250000,
            originArea: 'CEBU',
            originBranch: 'HONDA CEBU CITY',
            attachOrCr: true,
        );

        $prepare = ['type' => CustomerTransmittal::TYPE_TRANSFERRED, 'record_ids' => [$record->id]];

        $previewHtml = $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.create', $prepare))
            ->assertOk()
            ->assertDontSee('Yes (for CNC)')
            ->getContent();
        $xpath = $this->xpath($previewHtml);
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_cr"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_plate"])')));

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();

        $returnForm = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);
        $this->assertSame(['or', 'cr_copy'], $returnForm->documentsForRecord($record->fresh()));
        $this->assertFalse((bool) ($returnForm->vehicleSnapshot($record->id)['original_cr_for_cnc'] ?? false));

        // Upload signed scan -> Origin accepts -> Origin confirms Original CR later and transmits to CNC.
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $returnForm), ['document' => $this->pdf('cebu-return.pdf')])
            ->assertSessionHasNoErrors();

        $this->actingAs($originStaff)
            ->post(route('transfers.accept-return'), ['transfer_ids' => [$transfer->id]])
            ->assertSessionHasNoErrors();

        $this->actingAs($originStaff)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($originStaff)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
            ])
            ->assertSessionHasNoErrors();
        $cncForm = $record->fresh()->originalCrTransmittal;
        $this->assertNotNull($cncForm);
        $this->assertTrue($cncForm->isCncDestination());
    }

    public function test_mixed_partial_batch_and_refresh_and_signed_undo_guards(): void
    {
        [$cashPlateOnly, $rfpA, $transferA, $originStaff, $destinationStaff, $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 0,
            originArea: 'SOUTH LUZON',
            originBranch: 'HONDA CAINTA',
            attachOrCr: true,
        );
        [$finOrigCrOnly, $rfpB] = $this->setupTransferredRegistration(
            balance: 180000,
            originArea: 'SOUTH LUZON',
            originBranch: 'HONDA CAINTA',
            attachOrCr: true,
            existingOperators: [$originStaff, $destinationStaff, $destinationSupervisor],
        );

        // Cash vehicle has ONLY Physical Plate confirmed; Financing vehicle has ONLY Original CR confirmed.
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.physical-plate', [$rfpA, $rfpA->items()->sole()]), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertOk();
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.original-cr', [$rfpB, $rfpB->items()->sole()]), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), [
                'type' => CustomerTransmittal::TYPE_TRANSFERRED,
                'record_ids' => [$cashPlateOnly->id, $finOrigCrOnly->id],
            ])
            ->assertSessionHasNoErrors();

        $form = $cashPlateOnly->fresh()->transferredTransmittal;
        $this->assertNotNull($form);
        $this->assertSame($form->id, $finOrigCrOnly->fresh()->transferred_transmittal_id);
        $this->assertEqualsCanonicalizing(['or', 'cr_copy', 'physical_plate'], $form->documentsForRecord($cashPlateOnly->fresh()));
        $this->assertEqualsCanonicalizing(['or', 'cr_copy'], $form->documentsForRecord($finOrigCrOnly->fresh()));
        $this->assertFalse((bool) ($form->vehicleSnapshot($cashPlateOnly->id)['original_cr_for_cnc'] ?? false));
        $this->assertTrue((bool) ($form->vehicleSnapshot($finOrigCrOnly->id)['original_cr_for_cnc'] ?? false));

        // Confirming Original CR on the Cash vehicle BEFORE uploading signed scan requires refreshing the form.
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.original-cr', [$rfpA, $rfpA->items()->sole()]), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($destinationSupervisor)
            ->postJson(route('customer-transmittals.upload', $form), ['document' => $this->pdf('stale.pdf')])
            ->assertUnprocessable();

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.refresh', $form))
            ->assertSessionHasNoErrors();

        $form->refresh();
        $this->assertEqualsCanonicalizing(['or', 'cr_copy', 'original_cr', 'physical_plate'], $form->documentsForRecord($cashPlateOnly->fresh()));

        // Upload signed scan succeeds after refresh.
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $form), ['document' => $this->pdf('signed-batch.pdf')])
            ->assertSessionHasNoErrors();

        // Once signed scan is uploaded, undoing Plate or Original CR that was included in the signed return form is blocked.
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.physical-plate', [$rfpA, $rfpA->items()->sole()]), [
                'has_physical_plate' => false,
                'physical_plate_confirmed' => true,
            ])
            ->assertUnprocessable();
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.original-cr', [$rfpB, $rfpB->items()->sole()]), [
                'has_original_cr' => false,
                'original_cr_confirmed' => true,
            ])
            ->assertUnprocessable();
    }

    public function test_destination_can_transmit_twice_while_awaiting_acceptance_and_origin_counts_only_one_transfer_in(): void
    {
        [$record, , $transfer, , , $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 0,
            originArea: 'SOUTH LUZON',
            originBranch: 'HCBT',
            attachOrCr: true,
        );
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $prepare = ['record_ids' => [$record->id], 'type' => CustomerTransmittal::TYPE_TRANSFERRED];

        // Step 1: Destination transmits OR + CR Copy while Plate and Original CR are not yet confirmed.
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step1 = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($step1);
        $this->assertSame(1, $step1->stepNumber());
        $this->assertSame(['or', 'cr_copy'], $step1->document_plan['documents']);

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step1), ['document' => $this->pdf('return-step1.pdf')])
            ->assertSessionHasNoErrors();

        // While awaiting acceptance, Origin sees Transfer in count = 1.
        $this->actingAs($originSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 1);

        // Destination confirms Physical Plate while Origin has NOT yet accepted the return.
        $this->actingAs($destinationSupervisor)
            ->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertOk();

        // Destination can prepare a second Other LTO Dept. transmittal for Physical Plate only.
        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => CustomerTransmittal::TYPE_TRANSFERRED]))
            ->assertOk()
            ->assertSee($record->cs_no);

        $step2PreviewHtml = $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.create', $prepare))
            ->assertOk()
            ->assertViewHas('type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->getContent();
        $xpath = $this->xpath($step2PreviewHtml);
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_or"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_cr_photocopy"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//td[@data-preview-doc="received_cr"])')));
        $this->assertSame('Yes', trim($xpath->evaluate('string(//td[@data-preview-doc="received_plate"])')));

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step2 = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($step2);
        $this->assertNotSame($step1->id, $step2->id);
        $this->assertSame(2, $step2->stepNumber());
        $this->assertSame(['physical_plate'], $step2->document_plan['documents']);

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step2), ['document' => $this->pdf('return-step2-plate.pdf')])
            ->assertSessionHasNoErrors();

        // Both Step 1 and Step 2 are linked to the transfer, yet Origin counts ONLY ONE Transfer in!
        $this->assertCount(2, $transfer->fresh()->resolvedReturnTransmittals());

        $this->actingAs($originSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 1);

        $transfersIndex = $this->actingAs($originSupervisor)
            ->get(route('transfers.index', ['transfer_type' => 'in']))
            ->assertOk();
        $this->assertSame(1, $transfersIndex->viewData('transferEntries')->total());

        // Origin sees BOTH signed Other LTO Dept. transmittals on the transfer show view.
        $this->actingAs($originSupervisor)
            ->followingRedirects()
            ->get(route('transfers.show', $transfer))
            ->assertOk()
            ->assertSee($step1->reference())
            ->assertSee($step2->reference())
            ->assertSee('transfer-return-transmittal-modal-'.$transfer->id.'-'.$step1->id, false)
            ->assertSee('transfer-return-transmittal-modal-'.$transfer->id.'-'.$step2->id, false);

        // Origin can preview both signed PDFs.
        $this->actingAs($originSupervisor)->get(route('customer-transmittals.preview', $step1))->assertOk();
        $this->actingAs($originSupervisor)->get(route('customer-transmittals.preview', $step2))->assertOk();

        // Destination still has Original CR unconfirmed, so vehicle stays in Pending Transmittal.
        $this->assertFalse($record->fresh()->hasCompletedTransmittal($destinationSupervisor));

        // Step 3: Destination confirms Original CR and transmits it in a third Other LTO Dept. form.
        $this->actingAs($destinationSupervisor)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step3 = $record->fresh()->transferredTransmittal;
        $this->assertSame(3, $step3->stepNumber());
        $this->assertSame(['original_cr'], $step3->document_plan['documents']);

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step3), ['document' => $this->pdf('return-step3-orig-cr.pdf')])
            ->assertSessionHasNoErrors();

        // All 4 documents are now transmitted -> Destination moves vehicle to Completed Transmittal.
        $this->assertTrue($record->fresh()->hasCompletedTransmittal($destinationSupervisor));
        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
            ->assertOk()
            ->assertSee($record->cs_no);

        // Still counted as ONE Transfer in for Origin!
        $this->actingAs($originSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 1);

        // Origin accepts the single return once.
        $this->actingAs($originSupervisor)
            ->post(route('transfers.accept-return'), ['transfer_ids' => [$transfer->id]])
            ->assertSessionHasNoErrors();

        $this->actingAs($originSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 0);
    }

    public function test_financing_two_step_other_lto_dept_does_not_repeat_original_cr_for_cnc_on_plate_follow_up(): void
    {
        [$record, , $transfer, , , $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 500000,
            originArea: 'SOUTH LUZON',
            originBranch: 'HCBT',
            attachOrCr: true,
        );
        $this->actingAs($destinationSupervisor)
            ->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();
        $prepare = ['record_ids' => [$record->id], 'type' => CustomerTransmittal::TYPE_TRANSFERRED];

        // Step 1: OR + CR Copy + Original CR (for CNC).
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step1 = $record->fresh()->transferredTransmittal;
        $this->assertSame(['or', 'cr_copy', 'original_cr'], $step1->document_plan['documents']);
        $this->assertTrue((bool) ($step1->vehicleSnapshot($record->id)['original_cr_for_cnc'] ?? false));

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step1), ['document' => $this->pdf('fin-return-step1.pdf')])
            ->assertSessionHasNoErrors();

        // Confirm Physical Plate -> Step 2 should include only Physical Plate and NOT repeat Yes (for CNC).
        $this->actingAs($destinationSupervisor)
            ->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.create', $prepare))
            ->assertOk()
            ->assertDontSee('Yes (for CNC)');

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step2 = $record->fresh()->transferredTransmittal;
        $this->assertSame(['physical_plate'], $step2->document_plan['documents']);
        $this->assertFalse((bool) ($step2->vehicleSnapshot($record->id)['original_cr_for_cnc'] ?? false));

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step2), ['document' => $this->pdf('fin-return-step2.pdf')])
            ->assertSessionHasNoErrors();

        $this->assertTrue($record->fresh()->hasCompletedTransmittal($destinationSupervisor));
        $this->assertCount(2, $transfer->fresh()->resolvedReturnTransmittals());
    }

    public function test_destination_remains_responsible_and_follows_up_missing_docs_even_after_origin_accepts_and_transmits(): void
    {
        [$record, $rfp, $transfer, , $destinationStaff, $destinationSupervisor] = $this->setupTransferredRegistration(
            balance: 0,
            originArea: 'SOUTH LUZON',
            originBranch: 'HCBT',
            attachOrCr: true,
        );
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $prepare = ['record_ids' => [$record->id], 'type' => CustomerTransmittal::TYPE_TRANSFERRED];

        // Step 1: Destination transmits OR + CR Copy only (missing Physical Plate & Original CR).
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step1 = $record->fresh()->transferredTransmittal;
        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step1), ['document' => $this->pdf('post-accept-step1.pdf')])
            ->assertSessionHasNoErrors();

        // Origin accepts the partial return AND immediately transmits OR + CR Copy to Dealer!
        $this->actingAs($originSupervisor)
            ->post(route('transfers.accept-return'), ['transfer_ids' => [$transfer->id]])
            ->assertSessionHasNoErrors();
        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_CASH,
                'step_destination' => 'dealer',
                'include_original_cr' => false,
                'include_physical_plate' => false,
            ])
            ->assertSessionHasNoErrors();
        $dealerStep1 = $record->fresh()->customerTransmittal;
        $this->assertNotNull($dealerStep1);
        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.upload', $dealerStep1), ['document' => $this->pdf('origin-dealer-step1.pdf')])
            ->assertSessionHasNoErrors();

        // Destination (both Staff and Supervisor) MUST STILL see the vehicle because Plate & Original CR are missing!
        $this->actingAs($destinationSupervisor)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($destinationStaff)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($destinationSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('pendingTransitCount', 1);
        $this->actingAs($destinationSupervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->assertFalse($record->fresh()->hasCompletedTransmittal($destinationSupervisor));

        // Destination Staff confirms Physical Plate on their destination RFP.
        $item = $rfp->items()->sole();
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.physical-plate', [$rfp, $item]), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertOk();

        // Transfer show no longer exposes the return-transmittal action button.
        $this->actingAs($destinationSupervisor)
            ->followingRedirects()
            ->get(route('transfers.show', $transfer))
            ->assertOk()
            ->assertDontSee('Create Transmittal to SOUTH LUZON LTO');

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step2 = $record->fresh()->transferredTransmittal;
        $this->assertNotSame($step1->id, $step2->id);
        $this->assertSame(2, $step2->stepNumber());
        $this->assertSame(['physical_plate'], $step2->document_plan['documents']);

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step2), ['document' => $this->pdf('post-accept-step2-plate.pdf')])
            ->assertSessionHasNoErrors();

        // Original CR is still missing -> Destination STILL sees the vehicle in its records!
        $this->actingAs($destinationSupervisor)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertSee($record->cs_no);

        // Origin sees BOTH Step 1 and Step 2 on transfer show, and Transfer in count remains 0 (already accepted).
        $this->actingAs($originSupervisor)
            ->followingRedirects()
            ->get(route('transfers.show', $transfer))
            ->assertOk()
            ->assertSee($step1->reference())
            ->assertSee($step2->reference());
        $this->actingAs($originSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 0);

        // Destination Staff confirms Original CR and Destination Supervisor transmits Step 3 (Original CR).
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.original-cr', [$rfp, $item]), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.store'), $prepare)
            ->assertSessionHasNoErrors();
        $step3 = $record->fresh()->transferredTransmittal;
        $this->assertSame(3, $step3->stepNumber());
        $this->assertSame(['original_cr'], $step3->document_plan['documents']);

        $this->actingAs($destinationSupervisor)
            ->post(route('customer-transmittals.upload', $step3), ['document' => $this->pdf('post-accept-step3-orig-cr.pdf')])
            ->assertSessionHasNoErrors();

        // All 4 documents are now confirmed & transmitted by Destination -> vehicle remains visible to Destination as view-only (completed transmittal, not pending).
        $this->actingAs($destinationSupervisor)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($destinationStaff)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($destinationSupervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('registrationPendingCount', 0)
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 1);
        $this->actingAs($destinationSupervisor)
            ->get(route('lto.edit', $record))
            ->assertForbidden();
        $this->actingAs($destinationStaff)
            ->patchJson(route('rfp.registration.physical-plate', [$rfp, $item]), [
                'has_physical_plate' => false,
                'physical_plate_confirmed' => true,
            ])
            ->assertForbidden();

        // Origin sees all 3 Other LTO Dept. transmittals and can finish transmitting Plate + Original CR to Dealer.
        $this->assertCount(3, $transfer->fresh()->resolvedReturnTransmittals());
        $this->actingAs($originSupervisor)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_CASH,
            ])
            ->assertSessionHasNoErrors();
        $dealerFollowUp = $record->fresh()->physicalPlateTransmittal;
        $this->assertNotNull($dealerFollowUp);
        $this->assertSame(['original_cr', 'physical_plate'], $dealerFollowUp->documentsForRecord($record->fresh()));
    }

    private function setupTransferredRegistration(
        int $balance,
        string $originArea,
        string $originBranch,
        bool $attachOrCr,
        ?array $existingOperators = null,
    ): array {
        ModelFeeReference::firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR'],
            ['lto_fee' => 1000]
        );
        [$originStaff, $destinationStaff, $destinationSupervisor] = $existingOperators ?? [
            $this->operator($originArea),
            $this->operator('NCR'),
            $this->operator('NCR', User::ROLE_LTO_SUPERVISOR),
        ];

        $seq = LtoRecord::count() + 1;
        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => 'PARTIAL-TR-'.$seq,
            'customer' => 'PARTIAL TRANSFER CUSTOMER '.$seq,
            'region' => $originArea,
            'branch' => $originBranch,
            'engine_no' => 'ENG00'.$seq,
            'chassis_no' => 'CHS00'.$seq,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $originStaff->id,
            'outstanding_balance' => $balance,
            'transmittal_type' => $balance > 0 ? 'Financing' : 'Cash',
            'financing_company' => $balance > 0 ? 'BDO' : null,
        ]);

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'NCR',
        ])->assertSessionHas('success');

        $transfer = $record->transferRequests()->sole();
        $this->actingAs($destinationSupervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');

        $this->actingAs($destinationStaff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $rfp = PaymentRequest::query()->latest('id')->firstOrFail();

        if ($attachOrCr) {
            $this->attachRegistrationDocuments($rfp, $destinationStaff);
        }

        return [$record->fresh(), $rfp->fresh(), $transfer->fresh(), $originStaff, $destinationStaff, $destinationSupervisor];
    }

    private function attachRegistrationDocuments(PaymentRequest $rfp, User $uploader): void
    {
        $item = $rfp->items()->sole();
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            $path = "requests/{$rfp->id}/vehicles/{$item->id}/{$docType}.pdf";
            Storage::disk($disk)->put($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
            $item->registrationDocuments()->create([
                'document_type' => $docType,
                'disk' => $disk,
                'path' => $path,
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 64,
                'uploaded_by' => $uploader->id,
            ]);
        }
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
