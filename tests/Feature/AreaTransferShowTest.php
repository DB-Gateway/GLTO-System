<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Support\UnifiedShowUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AreaTransferShowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RfpRates::ensureModelFeeReferences();
    }

    public function test_both_regions_can_view_pending_transfer_details_but_unrelated_users_cannot(): void
    {
        [$transfer, $source, $destination] = $this->pending();
        foreach ([$source, $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR'), $destination, $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON')] as $viewer) {
            $this->actingAs($viewer)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
                ->assertViewIs('lto.show')
                ->assertViewHas('record', fn ($record) => $record->id === $transfer->lto_record_id)
                ->assertViewHas('transferSection.canAssign', false)
                ->assertViewHas('transferSection.canEditVehicle', false)
                ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
                ->assertDontSee('Edit Vehicle')
                ->assertDontSee('Submit RFP')
                ->assertSee($transfer->vehicle->cs_no);
        }
        $this->actingAs($this->user(User::ROLE_LTO_SUPERVISOR, 'DAVAO'))
            ->get(route('transfers.show', $transfer))->assertNotFound();
        $this->actingAs($this->user(User::ROLE_DEALERS, 'NCR'))
            ->get(route('transfers.show', $transfer))->assertForbidden();
    }

    public function test_accepted_transfer_remains_readable_at_origin_and_offers_destination_actions(): void
    {
        [$transfer, $source, $destination] = $this->accepted();
        foreach ([$source, $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR')] as $viewer) {
            $this->actingAs($viewer)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
                ->assertViewHas('transferSection.canAssign', false)
                ->assertViewHas('transferSection.canEditVehicle', false)
                ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
                ->assertDontSee('Edit Vehicle')
                ->assertDontSee('Submit RFP')
                ->assertDontSee('action="'.route('transfers.assign', $transfer).'"', false);
            $this->get(route('transfers.index'))->assertOk()
                ->assertSee('data-row-href="'.e(UnifiedShowUrl::forTransfer($transfer, $transfer->vehicle, $viewer, ['from' => 'transfers'])).'"', false)
                ->assertSee('aria-label="View transfer for '.$transfer->vehicle->cs_no.'"', false);
        }
        $this->actingAs($destination)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canAssign', true)
            ->assertViewHas('transferSection.canEditVehicle', true)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
            ->assertSee('action="'.route('transfers.assign', $transfer).'"', false)
            ->assertSee('>Assign</summary>', false)
            ->assertSee('Edit Vehicle')
            ->assertDontSee('Submit RFP');
        $this->actingAs($this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON'))
            ->get(route('transfers.show', $transfer))->assertNotFound();
    }

    public function test_only_the_current_assignee_can_submit_an_eligible_registration_rfp(): void
    {
        [$transfer, $source, $destination] = $this->accepted();
        $assignee = $this->user(User::ROLE_LTO_STAFF, ' sl ');
        $this->assign($destination, $transfer, $assignee);
        $this->actingAs($assignee)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canAssign', false)
            ->assertViewHas('transferSection.canEditVehicle', true)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', true)
            ->assertSee('Edit Vehicle');
        $this->get(route('lto.index', ['compose_record' => $transfer->lto_record_id, 'compose_type' => 'registration']))
            ->assertOk()->assertSee($transfer->vehicle->cs_no);
        $this->actingAs($destination)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canAssign', true)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
            ->assertSee('>Reassign</summary>', false)
            ->assertDontSee('Submit RFP');

        $this->assign($destination, $transfer, $destination);
        $this->actingAs($assignee)->get(route('transfers.show', $transfer))->assertNotFound();
        $this->actingAs($destination)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canAssign', true)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', true);
        $this->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'SOUTH LUZON',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('SOUTH LUZON')['payee'],
            'record_ids' => [$transfer->lto_record_id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
            ->assertDontSee('Submit RFP');
        $this->assertSame($source->id, $transfer->vehicle->fresh()->created_by);
    }

    public function test_assignment_and_undo_return_to_the_transfer_detail_page(): void
    {
        [$transfer, $source, $destination] = $this->accepted();
        $this->assign($destination, $transfer, $destination);
        $this->actingAs($destination)->post(route('transfers.assignment.undo', $transfer), [
            'assignment_version' => $transfer->fresh()->assignment_version,
            'return_to' => 'transfer',
        ])->assertSessionHasNoErrors()->assertRedirect(UnifiedShowUrl::forTransfer($transfer, $transfer->vehicle, $destination, ['from' => 'transfers']));
        $this->assertNull($transfer->fresh()->assigned_to);
        $this->post(route('transfers.assign', $transfer), [
            'assigned_to' => $destination->id,
            'assignment_version' => $transfer->fresh()->assignment_version,
            'return_to' => 'https://example.com',
        ])->assertSessionHasErrors('return_to');
        $this->assertNull($transfer->fresh()->assigned_to);
    }

    public function test_old_transfer_cannot_submit_after_the_vehicle_is_transferred_again(): void
    {
        [$transfer, $source, $destination] = $this->accepted();
        $this->assign($destination, $transfer, $destination);
        $record = $transfer->vehicle;
        AreaTransferRequest::create([
            'lto_record_id' => $record->id, 'from_area' => 'SOUTH LUZON', 'to_area' => 'DAVAO',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $destination->id,
            'assigned_to' => $destination->id, 'responded_at' => now(),
        ]);
        $record->update(['region' => 'DAVAO', 'branch' => 'DAVAO']);
        $this->actingAs($destination)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.canAssign', false)
            ->assertViewHas('transferSection.canEditVehicle', false)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
            ->assertViewHas('transferSection.vehicleTransfers', fn ($events) => $events->count() === 2);
    }

    public function test_historical_transfer_without_a_remaining_vehicle_is_readable(): void
    {
        $source = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $transfer = AreaTransferRequest::create([
            'from_area' => 'NCR', 'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_REJECTED, 'requested_by' => $source->id,
        ]);
        $this->actingAs($source)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('record', null)
            ->assertViewHas('transferSection.canEditVehicle', false)
            ->assertViewHas('transferSection.canSubmitRegistrationRfp', false)
            ->assertViewHas('transferSection.vehicleTransfers', fn ($events) => $events->count() === 1);
    }

    private function assign(User $supervisor, AreaTransferRequest $transfer, User $assignee): void
    {
        $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
            'assigned_to' => $assignee->id,
            'assignment_version' => $transfer->fresh()->assignment_version,
            'return_to' => 'transfer',
        ])->assertSessionHasNoErrors()->assertRedirect(UnifiedShowUrl::forTransfer($transfer, $transfer->vehicle, $supervisor, ['from' => 'transfers']));
    }

    private function accepted(): array
    {
        $data = $this->pending();
        $this->actingAs($data[2])->post(route('transfers.accept', $data[0]), ['assigned_to' => $data[2]->id])->assertSessionHas('success');
        // Keep the assignment UI scenarios representative of older unassigned accepted transfers.
        $data[0]->refresh()->update([
            'assigned_to' => null, 'assigned_by' => null, 'assigned_at' => null,
            'assignment_version' => 0, 'assignment_history' => [],
        ]);

        return $data;
    }

    private function pending(): array
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'TRANSFER-SHOW-'.(LtoRecord::count() + 1),
            'customer' => 'TRANSFER CUSTOMER', 'region' => 'NCR', 'branch' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $source->id,
        ]);
        $this->actingAs($source)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');

        return [AreaTransferRequest::sole(), $source, $this->user(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON')];
    }

    private function user(string $role, string $region): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }
}
