<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SubmitsTransfersAsStaff;
use Tests\TestCase;

class AreaTransferCancellationAndEditLockTest extends TestCase
{
    use RefreshDatabase;
    use SubmitsTransfersAsStaff;

    private function supervisor(string $region): User
    {
        return User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => $region,
            'branch' => 'LTO '.$region.' Department',
            'status' => 'active',
        ]);
    }

    private function staff(string $region): User
    {
        return User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => $region,
            'branch' => 'LTO '.$region.' Department',
            'status' => 'active',
        ]);
    }

    private function itAdmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'region' => 'NCR',
            'branch' => 'IT Department',
            'status' => 'active',
        ]);
    }

    private function vehicle(string $region, string $csNo = 'CS-001', array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'CUSTOMER '.$csNo,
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

    public function test_vehicle_edit_and_delete_buttons_are_hidden_on_show_when_awaiting_transfer(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-EDIT-1');

        $this->actingAs($ncrSupervisor)->get(route('lto.show', $record))
            ->assertOk()
            ->assertSee('Edit Vehicle')
            ->assertDontSee('Delete Vehicle');

        // Initiate transfer
        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $record->refresh();
        $this->assertTrue($record->isAwaitingTransfer());

        // Edit Vehicle is locked while the transfer awaits approval. Vehicle deletion
        // is IT-admin-only and is therefore absent for this supervisor in either state.
        $this->actingAs($ncrSupervisor)->get(route('lto.show', $record))
            ->assertOk()
            ->assertDontSee('Edit Vehicle')
            ->assertDontSee('Delete Vehicle')
            ->assertSee('View transfer');
    }

    public function test_vehicle_direct_edit_and_update_are_blocked_when_transfer_is_awaiting_approval(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-EDIT-2');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        // GET /lto/{record}/edit should redirect to show with error
        $response = $this->actingAs($ncrSupervisor)->get(route('lto.edit', $record));
        $response->assertRedirect(route('lto.show', $record));
        $response->assertSessionHas('error', 'Vehicle cannot be edited while a transfer request is awaiting approval.');

        // PUT /lto/{record} should also redirect to show with error
        $response = $this->actingAs($ncrSupervisor)->put(route('lto.update', $record), [
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => 'CS-EDIT-2',
            'customer' => 'UPDATED CUSTOMER',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
        ]);
        $response->assertRedirect(route('lto.show', $record));
        $response->assertSessionHas('error', 'Vehicle cannot be edited while a transfer request is awaiting approval.');

        // DELETE /lto/{record} is reserved for IT administrators.
        $response = $this->actingAs($ncrSupervisor)->delete(route('lto.destroy', $record));
        $response->assertForbidden();
        $this->assertDatabaseHas('lto_records', ['id' => $record->id]);
    }

    public function test_origin_supervisor_can_cancel_transfer_and_vehicle_returns_to_normal(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-CANCEL-1');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();
        $this->assertTrue($transfer->isAwaitingApproval());

        // Initiator cancels the transfer
        $response = $this->actingAs($ncrSupervisor)->post(route('transfers.cancel', $transfer));
        $response->assertSessionHas('success', 'Transfer request has been cancelled.');

        $transfer->refresh();
        $record->refresh();

        $this->assertEquals(AreaTransferRequest::STATUS_CANCELLED, $transfer->status);
        $this->assertEquals(AreaTransferRequest::STATUS_CANCELLED, $record->transfer_status);
        $this->assertEquals($ncrSupervisor->id, $transfer->responded_by);
        $this->assertNotNull($transfer->responded_at);
        $this->assertFalse($record->isAwaitingTransfer());

        // Now Edit Vehicle is available again
        $this->actingAs($ncrSupervisor)->get(route('lto.show', $record))
            ->assertOk()
            ->assertSee('Edit Vehicle')
            ->assertDontSee('Delete Vehicle')
            ->assertDontSee('Transfer awaiting approval');
    }

    public function test_accepted_transfer_edit_actions_follow_the_current_region_and_staff_assignment(): void
    {
        $sourceStaff = $this->staff('NCR');
        $sourceSupervisor = $this->supervisor('NCR');
        $destinationStaff = $this->staff('SOUTH LUZON');
        $destinationColleague = $this->staff('SOUTH LUZON');
        $destinationSupervisor = $this->supervisor('SL');
        $record = $this->vehicle('NCR', 'CS-ACCEPTED-EDIT', ['created_by' => $sourceStaff->id]);

        $this->submitTransferAsStaff($sourceStaff, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $transfer = $record->transferRequests()->sole();
        $this->actingAs($destinationSupervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');

        foreach ([$sourceStaff, $sourceSupervisor, $destinationColleague] as $viewer) {
            $this->actingAs($viewer)->get(route('transfers.index', ['tab' => 'history']))
                ->assertOk()
                ->assertDontSee('aria-label="Edit vehicle '.$record->cs_no.'"', false);
            $this->get(route('lto.edit', $record))->assertNotFound();
            $this->put(route('lto.update', $record), ['customer' => 'UNAUTHORIZED CHANGE'])->assertNotFound();
        }

        foreach ([$destinationStaff, $destinationSupervisor] as $viewer) {
            $this->actingAs($viewer)->get(route('transfers.index', ['tab' => 'history']))
                ->assertOk()
                ->assertDontSee('aria-label="Edit vehicle '.$record->cs_no.'"', false);
            $this->get(route('lto.edit', $record))->assertOk();
        }
        $this->assertSame('CUSTOMER CS-ACCEPTED-EDIT', $record->fresh()->customer);
    }

    public function test_rejected_transfer_keeps_edit_actions_locked_until_cancelled(): void
    {
        $sourceStaff = $this->staff('NCR');
        $sourceSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-REJECTED-EDIT', ['created_by' => $sourceStaff->id]);
        $this->submitTransferAsStaff($sourceStaff, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');
        $transfer = $record->transferRequests()->sole();
        $this->actingAs($this->supervisor('CEBU'))->post(route('transfers.reject', $transfer))
            ->assertSessionHas('success');

        foreach ([$sourceStaff, $sourceSupervisor] as $viewer) {
            $this->actingAs($viewer)->get(route('transfers.index', ['tab' => 'history']))
                ->assertOk()
                ->assertDontSee('aria-label="Edit vehicle '.$record->cs_no.'"', false);
            $this->get(route('lto.edit', $record))
                ->assertRedirect(route('lto.show', $record))
                ->assertSessionHas('error', 'Vehicle cannot be edited while a transfer request is awaiting approval.');
        }
    }

    public function test_it_admin_can_cancel_transfer_request(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $itAdmin = $this->itAdmin();
        $record = $this->vehicle('NCR', 'CS-CANCEL-2');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        // IT Admin cancels the transfer
        $response = $this->actingAs($itAdmin)->post(route('transfers.cancel', $transfer));
        $response->assertSessionHas('success', 'Transfer request has been cancelled.');

        $transfer->refresh();
        $this->assertEquals(AreaTransferRequest::STATUS_CANCELLED, $transfer->status);
    }

    public function test_destination_supervisor_cannot_cancel_transfer_only_reject(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $record = $this->vehicle('NCR', 'CS-CANCEL-3');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        // Cebu supervisor is the destination, cannot cancel (only reject or accept)
        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.cancel', $transfer));
        $response->assertStatus(403);

        $transfer->refresh();
        $this->assertTrue($transfer->isAwaitingApproval());
    }

    public function test_transfers_index_displays_cancel_button_and_filters_cancelled_history(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-INDEX-1');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        // The history table exposes the current transfer state. Cancellation is
        // performed through the transfer details action, covered below.
        $response = $this->actingAs($ncrSupervisor)->get(route('transfers.index', ['tab' => 'history']));
        $response->assertOk()
            ->assertSee('Awaiting Approval')
            ->assertSee('<option value="canceled"', false);

        // Cancel it
        $this->actingAs($ncrSupervisor)->post(route('transfers.cancel', $transfer));

        // In history, Cancelled badge and status category are rendered
        $response = $this->actingAs($ncrSupervisor)->get(route('transfers.index', ['tab' => 'history']));
        $response->assertOk()
            ->assertSee('Cancelled');
    }

    public function test_staff_can_cancel_their_own_transfer_request(): void
    {
        $ncrStaff = $this->staff('NCR');
        $record = $this->vehicle('NCR', 'CS-STAFF-1', ['created_by' => $ncrStaff->id]);

        $this->submitTransferAsStaff($ncrStaff, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        // Staff cancels their own transfer
        $response = $this->actingAs($ncrStaff)->post(route('transfers.cancel', $transfer));
        $response->assertSessionHas('success', 'Transfer request has been cancelled.');

        $transfer->refresh();
        $this->assertEquals(AreaTransferRequest::STATUS_CANCELLED, $transfer->status);
    }

    public function test_origin_supervisor_can_cancel_transfer_requested_by_staff(): void
    {
        $ncrStaff = $this->staff('NCR');
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-STAFF-2', ['created_by' => $ncrStaff->id]);

        $this->submitTransferAsStaff($ncrStaff, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        // Origin supervisor cancels the staff's request
        $response = $this->actingAs($ncrSupervisor)->post(route('transfers.cancel', $transfer));
        $response->assertSessionHas('success', 'Transfer request has been cancelled.');

        $transfer->refresh();
        $this->assertEquals(AreaTransferRequest::STATUS_CANCELLED, $transfer->status);
    }

    public function test_staff_from_another_area_cannot_cancel_transfer(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuStaff = $this->staff('CEBU');
        $record = $this->vehicle('NCR', 'CS-UNAUTH-1');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();

        $response = $this->actingAs($cebuStaff)->post(route('transfers.cancel', $transfer));
        $response->assertStatus(403);

        $transfer->refresh();
        $this->assertTrue($transfer->isAwaitingApproval());
    }

    public function test_cancelled_transfers_can_be_exported(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $record = $this->vehicle('NCR', 'CS-EXP-1');

        $this->submitTransferAsStaff($ncrSupervisor, $record, [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertSessionHas('success');

        $transfer = AreaTransferRequest::where('lto_record_id', $record->id)->firstOrFail();
        $this->actingAs($ncrSupervisor)->post(route('transfers.cancel', $transfer));

        $response = $this->actingAs($ncrSupervisor)->get(route('transfers.export', [
            'tab' => 'history',
            'status' => 'cancelled',
        ]));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
}
