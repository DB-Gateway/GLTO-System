<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReturnedTransferShortPaymentAndViewOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('customer_transmittals');
        Storage::fake('registration_documents');
        Storage::fake('dealer_receipt_documents');
    }

    private function pdf(string $name = 'signed.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    /**
     * @return array{
     *     originSup: User,
     *     destSup: User,
     *     destStaff: User,
     *     originDealer: User,
     *     originCnc: User
     * }
     */
    private function makeActors(): array
    {
        return [
            'originSup' => User::factory()->create([
                'role' => User::ROLE_LTO_SUPERVISOR,
                'status' => 'active',
                'region' => 'NCR',
            ]),
            'destSup' => User::factory()->create([
                'role' => User::ROLE_LTO_SUPERVISOR,
                'status' => 'active',
                'region' => 'CEBU',
            ]),
            'destStaff' => User::factory()->create([
                'role' => User::ROLE_LTO_STAFF,
                'status' => 'active',
                'region' => 'CEBU',
            ]),
            'originDealer' => User::factory()->create([
                'role' => User::ROLE_DEALERS,
                'status' => 'active',
                'region' => 'NCR',
                'branch' => 'HONDA MAKATI',
            ]),
            'originCnc' => User::factory()->create([
                'role' => User::ROLE_CNC,
                'status' => 'active',
                'region' => 'NCR',
            ]),
        ];
    }

    private int $seriesSeq = 1;

    /**
     * Create an accepted NCR -> CEBU transfer where CEBU completed RFP Registration + OR/CR + Plate + Original CR.
     *
     * @return array{record: LtoRecord, transfer: AreaTransferRequest, regRfp: PaymentRequest, regItem: PaymentRequestItem}
     */
    private function setupRegisteredTransfer(
        User $originSup,
        User $destSup,
        User $destStaff,
        string $csNo,
        float $outstandingBalance = 0.0
    ): array {
        $seriesCode = sprintf('HND CEB 12 %03d 26', $this->seriesSeq++);

        $record = LtoRecord::create([
            'cs_no' => $csNo,
            'brand' => 'HONDA',
            'model' => 'CITY 1.5 S CVT',
            'branch' => 'CEBU',
            'region' => 'CEBU',
            'customer' => 'JUAN DELA CRUZ',
            'engine_no' => 'ENG-'.$csNo,
            'chassis_no' => 'CHS-'.$csNo,
            'mv_file_no' => 'MV-'.$csNo,
            'plate_assignment' => 'ABC 1234',
            'outstanding_balance' => $outstandingBalance,
            'financing_company' => $outstandingBalance > 0 ? 'BDO' : null,
            'transmittal_type' => $outstandingBalance > 0 ? 'financing' : 'cash',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $destStaff->id,
            'request_series_code' => $seriesCode,
            'transfer_status' => 'Transferred',
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'CEBU',
            'transferred_at' => now()->subDay(),
            'created_by' => $originSup->id,
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'request_series_code' => $seriesCode,
            'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $originSup->id,
            'responded_by' => $destSup->id,
            'responded_at' => now()->subDay(),
            'assigned_to' => $destStaff->id,
            'assigned_by' => $destSup->id,
            'assigned_at' => now()->subDay(),
            'undo_snapshot' => [
                'before' => [
                    'region' => 'NCR',
                    'branch' => 'HONDA MAKATI',
                ],
            ],
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-'.$csNo,
            'request_series_code' => $seriesCode,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'CEBU',
            'status' => 'Registered',
            'total_amount' => 10000,
            'requested_by' => $destStaff->id,
            'closed_by' => $destSup->id,
            'closed_at' => now()->subHours(2),
            'finished_by' => $destSup->id,
            'finished_at' => now()->subHours(2),
        ]);

        $regItem = PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id,
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: '.$csNo,
            'amount' => 10000,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'registration_verified_by' => $destSup->id,
            'registration_verified_at' => now()->subHours(2),
        ]);

        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            $path = "reg/{$csNo}-{$docType}.pdf";
            Storage::disk('registration_documents')->put($path, '%PDF-1.4 '.$docType);
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $regItem->id,
                'document_type' => $docType,
                'disk' => 'registration_documents',
                'path' => $path,
                'original_name' => "{$csNo}-{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 128,
                'uploaded_by' => $destStaff->id,
            ]);
        }

        return compact('record', 'transfer', 'regRfp', 'regItem');
    }

    private function createDestinationShortPayment(User $destStaff, LtoRecord $record, PaymentRequest $regRfp): PaymentRequest
    {
        $spRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-SP-'.$record->cs_no,
            'request_series_code' => sprintf('HND CEB 12 %03d 26', $this->seriesSeq++),
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id,
            'brand' => 'HONDA',
            'from_region' => 'CEBU',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'total_amount' => 1000,
            'requested_by' => $destStaff->id,
        ]);

        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id,
            'lto_record_id' => $record->id,
            'item_description' => 'Short Payment: '.$record->cs_no,
            'amount' => 1000,
        ]);

        $record->update([
            'status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT,
            'short_payment_amount' => 1000,
            'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL,
        ]);

        return $spRfp;
    }

    public function test_returned_transfer_with_destination_short_payment_after_return_form_flows_normally_to_origin_dealer_and_cnc(): void
    {
        ['originSup' => $originSup, 'destSup' => $destSup, 'destStaff' => $destStaff, 'originDealer' => $originDealer, 'originCnc' => $originCnc] = $this->makeActors();

        $cash = $this->setupRegisteredTransfer($originSup, $destSup, $destStaff, 'RTSP-CASH-1', 0.0);
        $fin = $this->setupRegisteredTransfer($originSup, $destSup, $destStaff, 'RTSP-FIN-1', 500000.0);

        // Destination prepares & uploads Other LTO Dept. return transmittal for both vehicles.
        $this->actingAs($destSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$cash['record']->id, $fin['record']->id],
                'type' => CustomerTransmittal::TYPE_TRANSFERRED,
                'received_by' => 'NCR LTO',
            ])
            ->assertSessionHasNoErrors();
        $returnForm = $cash['record']->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);

        $this->actingAs($destSup)
            ->post(route('customer-transmittals.upload', $returnForm), ['document' => $this->pdf('return-signed.pdf')])
            ->assertSessionHasNoErrors();

        // Destination ALSO performs an RFP Short Payment for both vehicles before Origin clicks Transmit.
        $this->createDestinationShortPayment($destStaff, $cash['record']->fresh(), $cash['regRfp']);
        $this->createDestinationShortPayment($destStaff, $fin['record']->fresh(), $fin['regRfp']);

        // Origin sees both in Transfer In and clicks Transmit (acceptReturn).
        $this->actingAs($originSup)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 2);

        $this->actingAs($originSup)
            ->post(route('transfers.accept-return'), [
                'transfer_ids' => [$cash['transfer']->id, $fin['transfer']->id],
                'destination' => 'dealer',
            ])
            ->assertRedirect();

        // Origin Dashboard must show both in Pending Transmittal and 0 in For Short Payment.
        $this->actingAs($originSup)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('pendingTransitCount', 2)
            ->assertViewHas('forShortPaymentCount', 0)
            ->assertViewHas('transferInCount', 0);

        // Origin customer-transmittals shows both vehicles ready to transmit to Dealer & CNC.
        $this->actingAs($originSup)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => CustomerTransmittal::TYPE_CASH]))
            ->assertOk()
            ->assertSee('RTSP-CASH-1')
            ->assertSee('RTSP-FIN-1');

        $this->actingAs($originSup)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => CustomerTransmittal::TYPE_FINANCING]))
            ->assertOk()
            ->assertSee('RTSP-FIN-1');

        // Origin Dealer sees both vehicles in Transmittal from LTO Pending.
        $this->actingAs($originDealer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 2);

        // Origin CNC sees the financing vehicle in Transmittal from LTO Pending.
        $this->actingAs($originCnc)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1);

        // Origin transmits Dealer transmittal and uploads signed scan -> Dealer receipt becomes eligible!
        $this->actingAs($originSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$cash['record']->id, $fin['record']->id],
                'type' => CustomerTransmittal::TYPE_CASH,
                'received_by' => 'Makati Dealer Rep',
            ])
            ->assertSessionHasNoErrors();
        $dealerForm = $cash['record']->fresh()->customerTransmittal;
        $this->assertNotNull($dealerForm);

        $this->actingAs($originSup)
            ->post(route('customer-transmittals.upload', $dealerForm), ['document' => $this->pdf('dealer-signed.pdf')])
            ->assertSessionHasNoErrors();

        $this->actingAs($originDealer);
        $this->assertTrue(app(VehicleReceipt::class)->eligible($cash['record']->fresh()));
        $this->assertTrue(app(VehicleReceipt::class)->eligible($fin['record']->fresh()));

        // Origin transmits CNC Original CR for financing vehicle and uploads signed scan -> CNC can confirm Bank Transmittal!
        $this->actingAs($originSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$fin['record']->id],
                'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
                'received_by' => 'NCR CNC Officer',
            ])
            ->assertSessionHasNoErrors();
        $cncForm = $fin['record']->fresh()->originalCrTransmittal;
        $this->assertNotNull($cncForm);

        $this->actingAs($originSup)
            ->post(route('customer-transmittals.upload', $cncForm), ['document' => $this->pdf('cnc-signed.pdf')])
            ->assertSessionHasNoErrors();

        $this->actingAs($originCnc)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('ltoTransmittalCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 1);
    }

    public function test_destination_can_transmit_back_to_origin_even_when_short_payment_was_created_before_other_lto_dept_transmittal(): void
    {
        ['originSup' => $originSup, 'destSup' => $destSup, 'destStaff' => $destStaff] = $this->makeActors();

        $cash = $this->setupRegisteredTransfer($originSup, $destSup, $destStaff, 'RTSP-BEFORE-1', 0.0);

        // Destination creates Short Payment BEFORE preparing Other LTO Dept. transmittal.
        $this->createDestinationShortPayment($destStaff, $cash['record']->fresh(), $cash['regRfp']);

        // Destination Supervisor must still be able to prepare & upload Other LTO Dept. transmittal back to Origin.
        $this->actingAs($destSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$cash['record']->id],
                'type' => CustomerTransmittal::TYPE_TRANSFERRED,
                'received_by' => 'NCR LTO',
            ])
            ->assertSessionHasNoErrors();

        $returnForm = $cash['record']->fresh()->transferredTransmittal;
        $this->assertNotNull($returnForm);

        $this->actingAs($destSup)
            ->post(route('customer-transmittals.upload', $returnForm), ['document' => $this->pdf('return-before.pdf')])
            ->assertSessionHasNoErrors();

        // Origin accepts the return -> vehicle status is restored and appears on Origin dashboard & transmittals.
        $this->actingAs($originSup)
            ->post(route('transfers.accept-return'), [
                'transfer_id' => $cash['transfer']->id,
                'destination' => 'dealer',
            ])
            ->assertRedirect();

        $this->assertSame('Registered', $cash['record']->fresh()->status);

        $this->actingAs($originSup)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('forShortPaymentCount', 0);

        $this->actingAs($originSup)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee('RTSP-BEFORE-1');
    }

    public function test_destination_users_retain_strict_view_only_access_after_transfer_is_returned_to_origin(): void
    {
        ['originSup' => $originSup, 'destSup' => $destSup, 'destStaff' => $destStaff] = $this->makeActors();

        $fin = $this->setupRegisteredTransfer($originSup, $destSup, $destStaff, 'RTSP-VIEWONLY-1', 450000.0);
        $record = $fin['record'];
        $regRfp = $fin['regRfp'];
        $regItem = $fin['regItem'];
        $spRfp = $this->createDestinationShortPayment($destStaff, $record->fresh(), $regRfp);

        // Destination transmits all 4 docs back to Origin, and Origin accepts return + creates Dealer & CNC forms.
        $this->actingAs($destSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_TRANSFERRED,
                'received_by' => 'NCR LTO',
            ])
            ->assertSessionHasNoErrors();
        $returnForm = $record->fresh()->transferredTransmittal;
        $this->actingAs($destSup)
            ->post(route('customer-transmittals.upload', $returnForm), ['document' => $this->pdf('ro-return.pdf')])
            ->assertSessionHasNoErrors();

        $this->actingAs($originSup)
            ->post(route('transfers.accept-return'), [
                'transfer_id' => $fin['transfer']->id,
                'destination' => 'dealer',
            ])
            ->assertRedirect();

        // Origin creates Dealer and CNC forms — Destination must NEVER see them!
        $this->actingAs($originSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_CASH,
                'received_by' => 'Makati Dealer',
            ])
            ->assertSessionHasNoErrors();
        $dealerForm = $record->fresh()->customerTransmittal;
        $this->actingAs($originSup)
            ->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
                'received_by' => 'NCR CNC',
            ])
            ->assertSessionHasNoErrors();
        $cncForm = $record->fresh()->originalCrTransmittal;

        $orDoc = $regItem->registrationDocuments()->where('document_type', VehicleRegistrationDocument::OFFICIAL_RECEIPT)->firstOrFail();

        foreach ([$destSup, $destStaff] as $destUser) {
            // View access works across dashboard, vehicle list, vehicle show, RFP show, OR document preview, and transmittals.
            $this->actingAs($destUser)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertViewHas('pendingTransitCount', 0)
                ->assertViewHas('transmittedCount', 1)
                ->assertViewHas('forShortPaymentCount', 0)
                ->assertViewHas('registrationPendingCount', 0);

            $this->actingAs($destUser)
                ->get(route('lto.index'))
                ->assertOk()
                ->assertSee('RTSP-VIEWONLY-1');

            $this->actingAs($destUser)
                ->get(route('lto.show', $record))
                ->assertOk()
                ->assertSee('RTSP-VIEWONLY-1')
                ->assertDontSee('Edit Vehicle')
                ->assertDontSee('Create RFP Short Payment')
                ->assertDontSee('Save Request');

            $this->actingAs($destUser)
                ->followingRedirects()
                ->get(route('rfp.show', $regRfp))
                ->assertOk()
                ->assertSee($regRfp->request_series_code);

            $this->actingAs($destUser)
                ->followingRedirects()
                ->get(route('rfp.show', $spRfp))
                ->assertOk()
                ->assertSee($spRfp->request_series_code);

            $this->actingAs($destUser)
                ->get(route('rfp.registration.preview', [$regRfp, $regItem, $orDoc]))
                ->assertOk();

            $this->actingAs($destUser)
                ->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
                ->assertOk()
                ->assertSee('RTSP-VIEWONLY-1')
                ->assertSee('Returned to NCR LTO');

            // Origin's Dealer and CNC transmittals are NOT exposed to Destination!
            $this->actingAs($destUser)
                ->get(route('customer-transmittals.index', ['type' => CustomerTransmittal::TYPE_CASH]))
                ->assertOk()
                ->assertDontSee('RTSP-VIEWONLY-1');
            $this->actingAs($destUser)
                ->get(route('customer-transmittals.index', ['type' => CustomerTransmittal::TYPE_FINANCING]))
                ->assertOk()
                ->assertDontSee('RTSP-VIEWONLY-1');
            $this->actingAs($destUser)
                ->get(route('customer-transmittals.show', $dealerForm))
                ->assertNotFound();
            $this->actingAs($destUser)
                ->get(route('customer-transmittals.show', $cncForm))
                ->assertNotFound();

            // Strict view-only: ALL mutations are forbidden (403) and record is ineligible for new RFPs.
            $this->actingAs($destUser)
                ->get(route('lto.edit', $record))
                ->assertForbidden();
            $this->actingAs($destUser)
                ->patchJson(route('lto.physical-plate.update', $record), [
                    'has_physical_plate' => false,
                    'physical_plate_confirmed' => true,
                ])
                ->assertForbidden();
            $this->actingAs($destUser)
                ->patchJson(route('lto.original-cr.update', $record), [
                    'has_original_cr' => false,
                    'original_cr_confirmed' => true,
                ])
                ->assertForbidden();
            $this->actingAs($destUser)
                ->patchJson(route('rfp.registration.physical-plate', [$regRfp, $regItem]), [
                    'has_physical_plate' => false,
                    'physical_plate_confirmed' => true,
                ])
                ->assertForbidden();
            $this->actingAs($destUser)
                ->patchJson(route('rfp.registration.original-cr', [$regRfp, $regItem]), [
                    'has_original_cr' => false,
                    'original_cr_confirmed' => true,
                ])
                ->assertForbidden();
            $this->actingAs($destUser)
                ->postJson(route('rfp.registration.reopen', [$regRfp, $regItem]))
                ->assertForbidden();
            $this->actingAs($destUser)
                ->post(route('rfp.approve', $spRfp))
                ->assertForbidden();

            $workflow = app(LtoRequestWorkflow::class);
            $this->assertFalse($workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $destUser)->whereKey($record->id)->exists());
            $this->assertFalse($workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $destUser)->whereKey($record->id)->exists());
        }

        // Origin LTO Supervisor also has view-only access to the View RFP Registration & View RFP Short Payment buttons and PDFs on lto.show.
        $this->actingAs($originSup)
            ->get(route('lto.show', $record))
            ->assertOk()
            ->assertSee('View RFP Registration')
            ->assertSee('View RFP Short Payment')
            ->assertSee('rfp-document-modal-'.$regRfp->id)
            ->assertSee('rfp-document-modal-'.$spRfp->id);

        $this->actingAs($originSup)
            ->get(route('rfp.print', $regRfp))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($originSup)
            ->get(route('rfp.print', $spRfp))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($originSup)
            ->get(route('rfp.export', $spRfp))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Origin LTO Supervisor still cannot mutate destination's RFPs.
        $this->actingAs($originSup)
            ->post(route('rfp.approve', $spRfp))
            ->assertForbidden();
    }
}
