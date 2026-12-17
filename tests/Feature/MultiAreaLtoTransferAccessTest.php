<?php

namespace Tests\Feature;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MultiAreaLtoTransferAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'local']);
        Storage::fake('local');
    }

    private function vehicle(string $region, string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'Customer '.$csNo,
            'branch' => $region,
            'region' => $region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'lto_fee' => 7000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
            'total_fee' => 7870,
        ], $attributes));
    }

    public function test_multi_area_lto_supervisor_sees_and_transfers_available_vehicles_across_all_accessible_areas(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);

        // Legacy region column stores only the first area ('NEGROS'), while accessible_areas includes 'CEBU'.
        $this->assertSame('NEGROS', $supervisor->region);
        $this->assertSame(['NEGROS', 'CEBU'], $supervisor->accessibleAreas());

        $cebuVehicle = $this->vehicle('CEBU', 'CEBU-AVAIL-001');
        $negrosVehicle = $this->vehicle('NEGROS', 'NEGROS-AVAIL-001');
        $davaoVehicle = $this->vehicle('DAVAO', 'DAVAO-AVAIL-001');

        $this->actingAs($supervisor)
            ->get(route('transfers.index', ['status' => 'available']))
            ->assertOk()
            ->assertSee('CEBU-AVAIL-001')
            ->assertSee('NEGROS-AVAIL-001')
            ->assertDontSee('DAVAO-AVAIL-001')
            ->assertViewHas('transferableVehicleIds', function (array $ids) use ($cebuVehicle, $negrosVehicle, $davaoVehicle) {
                return in_array($cebuVehicle->id, $ids, true)
                    && in_array($negrosVehicle->id, $ids, true)
                    && ! in_array($davaoVehicle->id, $ids, true);
            });

        $this->actingAs($supervisor)
            ->get(route('transfers.index'))
            ->assertOk()
            ->assertSee('CEBU-AVAIL-001')
            ->assertSee('NEGROS-AVAIL-001')
            ->assertDontSee('DAVAO-AVAIL-001');

        $this->actingAs($supervisor)
            ->post(route('transfers.store'), [
                'target_type' => 'vehicle',
                'record_ids' => [$cebuVehicle->id],
                'to_area' => 'NCR',
                'transfer_notes' => 'Transfer from CEBU to NCR',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('area_transfer_requests', [
            'lto_record_id' => $cebuVehicle->id,
            'from_area' => 'CEBU',
            'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);
    }

    public function test_multi_area_lto_supervisor_can_accept_reject_cancel_and_view_documents_for_secondary_accessible_area(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $cebuStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $ncrRequester = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'accessible_areas' => ['NCR'],
            'branch' => 'LTO NCR Department',
            'status' => 'active',
        ]);

        // 1. Incoming transfer to CEBU can be accepted + its document downloaded by NEGROS+CEBU supervisor.
        $incomingAcceptVehicle = $this->vehicle('NCR', 'INC-CEBU-ACCEPT-01');
        $incomingAccept = AreaTransferRequest::create([
            'lto_record_id' => $incomingAcceptVehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrRequester->id,
        ]);
        $incomingAcceptVehicle->update([
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'CEBU',
        ]);
        Storage::disk('local')->put('transfers/test.pdf', '%PDF-1.4 test');
        $doc = $incomingAccept->documents()->create([
            'original_name' => 'test.pdf',
            'disk' => 'local',
            'path' => 'transfers/test.pdf',
            'mime_type' => 'application/pdf',
            'size' => 13,
            'uploaded_by' => $ncrRequester->id,
        ]);

        $this->actingAs($supervisor)
            ->get(route('transfers.documents.download', [$incomingAccept, $doc]))
            ->assertOk();

        $this->actingAs($supervisor)
            ->post(route('transfers.accept', $incomingAccept), [
                'assigned_to' => $cebuStaff->id,
                'response_notes' => 'Accepted in CEBU',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $incomingAccept->fresh()->status);

        // 2. Incoming transfer to CEBU can be rejected by NEGROS+CEBU supervisor.
        $incomingRejectVehicle = $this->vehicle('NCR', 'INC-CEBU-REJECT-01');
        $incomingReject = AreaTransferRequest::create([
            'lto_record_id' => $incomingRejectVehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrRequester->id,
        ]);

        $this->actingAs($supervisor)
            ->post(route('transfers.reject', $incomingReject), [
                'response_notes' => 'Rejected in CEBU',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(AreaTransferRequest::STATUS_REJECTED, $incomingReject->fresh()->status);

        // 3. Outgoing transfer from CEBU requested by staff can be cancelled by NEGROS+CEBU supervisor.
        $outgoingCancelVehicle = $this->vehicle('CEBU', 'OUT-CEBU-CANCEL-01', ['created_by' => $cebuStaff->id]);
        $outgoingCancel = AreaTransferRequest::create([
            'lto_record_id' => $outgoingCancelVehicle->id,
            'from_area' => 'CEBU',
            'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $cebuStaff->id,
        ]);

        $this->assertTrue($outgoingCancel->canBeCancelledBy($supervisor));

        $this->actingAs($supervisor)
            ->post(route('transfers.cancel', $outgoingCancel), [
                'response_notes' => 'Cancelled by CEBU supervisor',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(AreaTransferRequest::STATUS_CANCELLED, $outgoingCancel->fresh()->status);

        // 4. Transfer to inaccessible area (DAVAO) is still blocked for NEGROS+CEBU supervisor.
        $davaoTransferVehicle = $this->vehicle('NCR', 'INC-DAVAO-BLOCK-01');
        $davaoTransfer = AreaTransferRequest::create([
            'lto_record_id' => $davaoTransferVehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'DAVAO',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrRequester->id,
        ]);

        $this->actingAs($supervisor)
            ->post(route('transfers.accept', $davaoTransfer), [
                'assigned_to' => $cebuStaff->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $davaoTransfer->fresh()->status);
    }

    public function test_multi_area_lto_staff_and_area_restricted_lto_admin_see_only_their_accessible_areas(): void
    {
        $multiAreaStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $restrictedAdmin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN,
            'accessible_areas' => ['CEBU'],
            'branch' => 'Head Office',
            'status' => 'active',
        ]);

        $cebuVehicle = $this->vehicle('CEBU', 'STAFF-CEBU-001', ['created_by' => $multiAreaStaff->id]);
        $negrosVehicle = $this->vehicle('NEGROS', 'STAFF-NEGROS-001', ['created_by' => $multiAreaStaff->id]);
        $ncrVehicle = $this->vehicle('NCR', 'OTHER-NCR-001');

        $this->actingAs($multiAreaStaff)
            ->get(route('transfers.index', ['status' => 'available']))
            ->assertOk()
            ->assertSee('STAFF-CEBU-001')
            ->assertSee('STAFF-NEGROS-001')
            ->assertDontSee('OTHER-NCR-001')
            ->assertViewHas('transferableVehicleIds', fn (array $ids) => in_array($cebuVehicle->id, $ids, true) && in_array($negrosVehicle->id, $ids, true));

        $this->actingAs($restrictedAdmin)
            ->get(route('transfers.index', ['status' => 'available']))
            ->assertOk()
            ->assertSee('STAFF-CEBU-001')
            ->assertDontSee('STAFF-NEGROS-001')
            ->assertDontSee('OTHER-NCR-001');
    }
}
