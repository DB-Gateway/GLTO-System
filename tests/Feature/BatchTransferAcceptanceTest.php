<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BatchTransferAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $area): User
    {
        return User::factory()->create([
            'role' => $role,
            'region' => $area,
            'branch' => 'LTO '.$area.' Department',
            'status' => 'active',
        ]);
    }

    private function vehicle(User $creator, string $csNo, string $brand = 'HONDA'): LtoRecord
    {
        return LtoRecord::create([
            'brand' => $brand,
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'Customer '.$csNo,
            'region' => $creator->region,
            'branch' => $creator->region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $creator->id,
        ]);
    }

    public function test_heading_renders_individual_and_whole_batch_dropdown_for_incoming_accept_regardless_of_filters(): void
    {
        $originStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $cebuSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $cebuStaff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');

        $v1 = $this->vehicle($originStaff, 'BATCH-DD-001');
        $v2 = $this->vehicle($originStaff, 'BATCH-DD-002');

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id],
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        // Destination supervisor on Transfer In + Awaiting Approval sees the Individual / Whole Batch dropdown.
        $this->actingAs($cebuSupervisor)
            ->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertSee('id="transferAcceptScopeSelect"', false)
            ->assertSee('data-transfer-accept-scope', false)
            ->assertSee('<option value="individual">Individual</option>', false)
            ->assertSee('value="batch"', false)
            ->assertSee('Whole Batch', false)
            ->assertDontSee('value="batch" disabled', false);

        // The dropdown remains available for the Accept action even when other filters are active.
        $this->actingAs($cebuSupervisor)
            ->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'accepted']))
            ->assertOk()
            ->assertSee('id="transferAcceptScopeSelect"', false);

        $this->actingAs($cebuSupervisor)
            ->get(route('transfers.index', ['transfer_type' => 'out', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertSee('id="transferAcceptScopeSelect"', false);

        // LTO Staff (cannot accept incoming transfers) does NOT see the dropdown.
        $this->actingAs($cebuStaff)
            ->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertDontSee('id="transferAcceptScopeSelect"', false);
    }

    public function test_review_card_displays_batch_mode_in_both_show_blade_and_modal_views_and_accepts_whole_batch(): void
    {
        $originStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $cebuSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $cebuStaff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');

        $v1 = $this->vehicle($originStaff, 'BATCH-ACC-001');
        $v2 = $this->vehicle($originStaff, 'BATCH-ACC-002');
        $v3 = $this->vehicle($originStaff, 'BATCH-ACC-003');

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id, $v3->id],
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfers = AreaTransferRequest::orderBy('id')->get();
        $this->assertCount(3, $transfers);
        [$t1, $t2, $t3] = $transfers->all();

        // Assignment scope is selected from the transfers table, not the transfer review.
        $this->actingAs($cebuSupervisor)
            ->get(route('lto.show', ['record' => $v1, 'section' => 'transfer', 'transfer_id' => $t1->id]))
            ->assertOk()
            ->assertSee('id="transfer-review"', false)
            ->assertDontSee('id="transfer_review_accept_mode"', false)
            ->assertDontSee('data-transfer-batch-summary', false)
            ->assertSee('BATCH-ACC-001')
            ->assertSee('BATCH-ACC-002')
            ->assertSee('BATCH-ACC-003');

        // Modal view receives Whole Batch mode from the transfers table and does not show scope controls.
        $this->actingAs($cebuSupervisor)
            ->get(route('lto.show', [
                'record' => $v1,
                'section' => 'transfer',
                'transfer_id' => $t1->id,
                'modal' => 1,
                'accept_mode' => 'batch',
                'selected_transfer_ids' => implode(',', [$t1->id, $t2->id, $t3->id]),
            ]))
            ->assertOk()
            ->assertSee('id="transfer-review"', false)
            ->assertDontSee('id="transfer_review_accept_mode"', false)
            ->assertDontSee('data-transfer-batch-summary', false)
            ->assertSee('Accept Whole Batch (3)');

        // Submitting Whole Batch inside modal accepts all 3 transfers and assigns all 3 to one LTO staff.
        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $t1), [
            'assigned_to' => $cebuStaff->id,
            'accept_mode' => 'batch',
            'batch_transfer_ids' => [$t1->id, $t2->id, $t3->id],
            'return_to' => 'transfer',
            'modal' => '1',
        ]);

        $response->assertSessionHas('success');
        $decision = session('transfer_decision_completed');
        $this->assertSame('batch', $decision['mode'] ?? null);
        $this->assertEqualsCanonicalizing([$t1->id, $t2->id, $t3->id], $decision['transfer_ids'] ?? []);

        $redirectLocation = (string) $response->headers->get('Location');
        $this->assertStringContainsString('modal=1', $redirectLocation);
        $this->actingAs($cebuSupervisor)->get($redirectLocation)
            ->assertOk()
            ->assertSee('gls:transfer-updated');

        foreach ([$t1, $t2, $t3] as $transfer) {
            $transfer->refresh();
            $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $transfer->status);
            $this->assertSame($cebuStaff->id, $transfer->assigned_to);
            $this->assertSame($cebuSupervisor->id, $transfer->responded_by);
        }

        // Same-brand batch shares one destination series code and all vehicles moved to CEBU.
        $acceptedSeries = AreaTransferRequest::whereKey([$t1->id, $t2->id, $t3->id])->pluck('request_series_code')->unique();
        $this->assertCount(1, $acceptedSeries);

        foreach ([$v1, $v2, $v3] as $vehicle) {
            $vehicle->refresh();
            $this->assertSame('CEBU', $vehicle->region);
            $this->assertSame('Transferred', $vehicle->transfer_status);
        }
    }

    public function test_individual_mode_accepts_only_target_transfer_and_leaves_siblings_awaiting_approval(): void
    {
        $originStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $cebuSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $cebuStaff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');

        $v1 = $this->vehicle($originStaff, 'INDIV-001');
        $v2 = $this->vehicle($originStaff, 'INDIV-002');

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id],
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        [$t1, $t2] = AreaTransferRequest::orderBy('id')->get()->all();

        $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $t1), [
            'assigned_to' => $cebuStaff->id,
            'accept_mode' => 'individual',
            'batch_transfer_ids' => [$t1->id, $t2->id],
            'return_to' => 'transfer',
        ])->assertSessionHas('success');

        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $t1->fresh()->status);
        $this->assertSame($cebuStaff->id, $t1->fresh()->assigned_to);
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $t2->fresh()->status);
        $this->assertNull($t2->fresh()->assigned_to);
        $this->assertSame('NCR', $v2->fresh()->region);
    }

    public function test_batch_accept_rejects_mismatched_destination_area_transfer_ids_atomically(): void
    {
        $originStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $cebuSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $cebuStaff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');

        $vCebu = $this->vehicle($originStaff, 'AREA-CEBU-001');
        $vDavao = $this->vehicle($originStaff, 'AREA-DAVAO-001');

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$vCebu->id],
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$vDavao->id],
            'to_area' => 'DAVAO',
        ])->assertSessionHas('success');

        $tCebu = AreaTransferRequest::where('lto_record_id', $vCebu->id)->firstOrFail();
        $tDavao = AreaTransferRequest::where('lto_record_id', $vDavao->id)->firstOrFail();

        $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $tCebu), [
            'assigned_to' => $cebuStaff->id,
            'accept_mode' => 'batch',
            'batch_transfer_ids' => [$tCebu->id, $tDavao->id],
            'return_to' => 'transfer',
        ])->assertSessionHasErrors('transfer');

        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $tCebu->fresh()->status);
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $tDavao->fresh()->status);
        $this->assertSame('NCR', $vCebu->fresh()->region);
        $this->assertSame('NCR', $vDavao->fresh()->region);
    }
}
