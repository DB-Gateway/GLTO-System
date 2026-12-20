<?php

namespace Tests\Feature;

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

class DealerAdminTransferredDashboardCardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dealer_admin_sees_transferred_branch_vehicle_only_in_lto_registration_status_until_returned_and_transmitted_by_origin(): void
    {
        ModelFeeReference::firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR'],
            ['lto_fee' => 1000]
        );

        $originStaff = $this->operator('SOUTH LUZON', User::ROLE_LTO_STAFF);
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $destinationStaff = $this->operator('NCR', User::ROLE_LTO_STAFF);
        $destinationSupervisor = $this->operator('NCR', User::ROLE_LTO_SUPERVISOR);

        $originDealer = $this->dealer('SOUTH LUZON', 'HONDA CAINTA', 'HONDA');
        $otherOriginDealer = $this->dealer('SOUTH LUZON', 'HONDA STA. ROSA', 'HONDA');
        $destinationDealer = $this->dealer('NCR', 'HONDA MAKATI', 'HONDA');

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => 'DLR-TR-001',
            'customer' => 'CAINTA TRANSFER CUSTOMER',
            'region' => 'SOUTH LUZON',
            'branch' => 'HONDA CAINTA',
            'engine_no' => 'ENGDLR01',
            'chassis_no' => 'CHSDLR01',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $originStaff->id,
            'outstanding_balance' => 0,
            'transmittal_type' => 'Cash',
        ]);

        // Transfer from SOUTH LUZON -> NCR and accept in NCR (overwrites region & branch to NCR, preserves HONDA CAINTA in undo_snapshot).
        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'NCR',
        ])->assertSessionHas('success');

        $transfer = $record->transferRequests()->sole();
        $this->actingAs($destinationSupervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');

        $record->refresh();
        $this->assertSame('NCR', $record->region);
        $this->assertSame('NCR', $record->branch);

        // Destination submits Registration RFP in NCR (processing begins).
        $this->actingAs($destinationStaff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $rfp = PaymentRequest::query()->latest('id')->firstOrFail();

        // STAGE 1: Destination area is processing RFP (OR/CR not uploaded yet).
        // Origin Dealer Admin sees it in LTO Registration Status -> Pending ONLY, and sees the registration docs card with Pending states on lto.show.
        $this->assertDealerDashboardCounts($originDealer, regPending: 1, regCompleted: 0, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('lto.index', ['status' => 'registration_pending']))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($originDealer)->get(route('lto.show', [$record, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('id="vehicle-registration-documents-section"', false)
            ->assertSee('Official receipt (OR)')
            ->assertSee('Certificate of registration (CR)')
            ->assertSee('Physical Plate Available?')
            ->assertSee('Original CR Available?')
            ->assertDontSee('id="dealer-receipt-documents"', false)
            ->assertDontSee('class="transfer-show-page"', false)
            ->assertDontSee('id="section-transfer"', false)
            ->assertDontSee('table-card rfp-section-body', false);

        // Branch isolation: other origin branch & destination branch dealers NEVER see it.
        $this->assertDealerDashboardCounts($otherOriginDealer, regPending: 0, regCompleted: 0, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->assertDealerDashboardCounts($destinationDealer, regPending: 0, regCompleted: 0, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($otherOriginDealer)->get(route('lto.show', $record))->assertNotFound();
        $this->actingAs($destinationDealer)->get(route('lto.show', $record))->assertNotFound();

        // STAGE 2: Destination uploads OR & CR Copy (partial: Plate & Original CR still unconfirmed).
        // Must STILL reflect ONLY in LTO Registration Status -> Pending, NOT in Transmittal from LTO!
        // Origin Dealer Admin CAN view/preview/download uploaded OR & CR on lto.show, while other dealers are forbidden.
        $this->attachRegistrationDocuments($rfp, $destinationStaff);
        $this->assertDealerDashboardCounts($originDealer, regPending: 1, regCompleted: 0, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('lto.show', [$record, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee('id="vehicle-registration-documents-section"', false)
            ->assertSee('official_receipt.pdf')
            ->assertSee('certificate_of_registration.pdf');
        $item = $rfp->items()->sole();
        foreach ($item->registrationDocuments()->get() as $regDoc) {
            $this->actingAs($originDealer)->get(route('rfp.registration.preview', [$rfp, $item, $regDoc]))->assertOk();
            $this->actingAs($originDealer)->get(route('rfp.registration.download', [$rfp, $item, $regDoc]))->assertOk();
            $this->actingAs($otherOriginDealer)->get(route('rfp.registration.preview', [$rfp, $item, $regDoc]))->assertForbidden();
            $this->actingAs($destinationDealer)->get(route('rfp.registration.preview', [$rfp, $item, $regDoc]))->assertForbidden();
        }
        $this->actingAs($originDealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))
            ->assertOk()
            ->assertDontSee($record->cs_no);
        $this->actingAs($originDealer)->get(route('customer-transmittals.index'))
            ->assertOk()
            ->assertDontSee($record->cs_no);

        // STAGE 3: Destination confirms Physical Plate and Original CR (all 4 docs complete, still at NCR).
        // Reflects in LTO Registration Status -> Completed = 1, still 0 in Transmittal from LTO & Customer Transmittals!
        // The current workflow requires an explicit reopen before changing either
        // completion flag after both registration documents have been uploaded.
        $this->actingAs($destinationStaff)->postJson(route('rfp.registration.reopen', [$rfp, $item]))
            ->assertOk();
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.physical-plate', [$rfp, $item]), [
            'has_physical_plate' => true,
            'physical_plate_confirmed' => true,
        ])->assertOk();
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.original-cr', [$rfp, $item]), [
            'has_original_cr' => true,
            'original_cr_confirmed' => true,
        ])->assertOk();
        // The document rows above are lightweight dashboard fixtures rather than
        // real OCR-readable files. Synchronize the already-tested completion
        // flags without rerunning the document verifier on those fixture bytes.
        $item->refresh();
        $item->fill([
            'registration_correction_requested_at' => null,
            'registration_verified_by' => $destinationStaff->id,
            'registration_verified_at' => now(),
        ]);
        $item->saveQuietly();
        $rfp->update([
            'status' => 'Registered',
            'closed_by' => $destinationStaff->id,
            'closed_at' => now(),
        ]);

        $this->assertDealerDashboardCounts($originDealer, regPending: 0, regCompleted: 1, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('lto.index', ['status' => 'registration_completed']))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($originDealer)->get(route('lto.show', [$record, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee('id="vehicle-registration-documents-section"', false)
            ->assertSee('is-confirmed-yes', false);

        // STAGE 4: Destination transmits to Other LTO Dept. (SOUTH LUZON) and uploads signed scan (origin NOT yet accepted).
        // Reflects in Dealer Admin's Transmittal from LTO -> Pending once transmitted back, while Completed and Customer Transmittals remain 0!
        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.store'), [
            'type' => CustomerTransmittal::TYPE_TRANSFERRED,
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors();
        $returnForm = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);

        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.upload', $returnForm), [
            'document' => $this->pdf('signed-other-lto.pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertDealerDashboardCounts($originDealer, regPending: 0, regCompleted: 1, ltoPending: 1, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))
            ->assertOk()
            ->assertSee($record->cs_no);
        $this->actingAs($originDealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))
            ->assertOk()
            ->assertDontSee($record->cs_no);
        $this->assertFalse($record->fresh()->hasCompletedTransmittal($originDealer));
        $this->assertSame(LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, $record->fresh()->customerTransmittalStatus($originDealer));

        // STAGE 5: Origin Area (SOUTH LUZON) accepts the returned transfer.
        // Now back in Origin Area -> reflects in Transmittal from LTO -> Pending = 1, Completed = 0.
        $this->actingAs($originSupervisor)->post(route('transfers.accept-return'), [
            'transfer_ids' => [$transfer->id],
        ])->assertSessionHasNoErrors();

        $this->assertDealerDashboardCounts($originDealer, regPending: 0, regCompleted: 1, ltoPending: 1, ltoCompleted: 0, custPending: 0, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))
            ->assertOk()
            ->assertSee($record->cs_no);

        // STAGE 6: Origin Area creates & uploads signed Dealer transmittal for all 4 documents.
        // Now reflects in Transmittal from LTO -> Completed = 1 and Customer Transmittals -> Pending = 1!
        $this->actingAs($originSupervisor)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => CustomerTransmittal::TYPE_CASH,
            'step_destination' => 'dealer',
            'include_original_cr' => true,
            'include_physical_plate' => true,
        ])->assertSessionHasNoErrors();
        $dealerForm = $record->fresh()->customerTransmittal;
        $this->assertNotNull($dealerForm);

        $this->actingAs($originSupervisor)->post(route('customer-transmittals.upload', $dealerForm), [
            'document' => $this->pdf('signed-origin-dealer.pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertDealerDashboardCounts($originDealer, regPending: 0, regCompleted: 1, ltoPending: 0, ltoCompleted: 1, custPending: 1, custCompleted: 0);
        $this->actingAs($originDealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))
            ->assertOk()
            ->assertSee($record->cs_no);
    }

    public function test_dealer_admin_branch_with_tilde_n_still_tracks_transferred_vehicle(): void
    {
        ModelFeeReference::firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'SOUTH LUZON'],
            ['lto_fee' => 1000]
        );

        $originStaff = $this->operator('NCR', User::ROLE_LTO_STAFF);
        $destinationStaff = $this->operator('SOUTH LUZON', User::ROLE_LTO_STAFF);
        $destinationSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $lasPinasDealer = $this->dealer('NCR', 'HONDA LAS PIÑAS', 'HONDA');

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => 'DLR-LP-001',
            'customer' => 'LAS PINAS CUSTOMER',
            'region' => 'NCR',
            'branch' => 'HONDA LAS PIÑAS',
            'engine_no' => 'ENGLP01',
            'chassis_no' => 'CHSLP01',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $originStaff->id,
            'outstanding_balance' => 0,
            'transmittal_type' => 'Cash',
        ]);

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');

        $transfer = $record->transferRequests()->sole();
        $this->actingAs($destinationSupervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');

        $this->actingAs($destinationStaff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'SOUTH LUZON',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('SOUTH LUZON')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDealerDashboardCounts($lasPinasDealer, regPending: 1, regCompleted: 0, ltoPending: 0, ltoCompleted: 0, custPending: 0, custCompleted: 0);
    }

    private function assertDealerDashboardCounts(
        User $dealer,
        int $regPending,
        int $regCompleted,
        int $ltoPending,
        int $ltoCompleted,
        int $custPending,
        int $custCompleted,
    ): void {
        $this->actingAs($dealer)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('registrationPendingCount', $regPending)
            ->assertViewHas('registrationCompletedCount', $regCompleted)
            ->assertViewHas('ltoTransmittalPendingCount', $ltoPending)
            ->assertViewHas('ltoTransmittalCompletedCount', $ltoCompleted)
            ->assertViewHas('pendingTransitCount', $custPending)
            ->assertViewHas('transmittedCount', $custCompleted);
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

    private function operator(string $area, string $role): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => 'active']);
    }

    private function dealer(string $area, string $branch, string $brand): User
    {
        return User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'region' => $area,
            'branch' => $branch,
            'brand' => $brand,
            'status' => 'active',
        ]);
    }
}
