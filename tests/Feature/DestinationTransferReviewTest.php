<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DestinationTransferReviewTest extends TestCase
{
    use RefreshDatabase;

    public static function resolutions(): array
    {
        return ['accept' => ['accept', 'SOUTH LUZON'], 'decline' => ['reject', 'SOUTH LUZON'], 'area alias' => ['accept', 'SL']];
    }

    #[DataProvider('resolutions')]
    public function test_staff_request_reaches_the_south_luzon_supervisor_and_can_be_reviewed_with_the_region_filter(string $decision, string $supervisorArea): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = $this->vehicle($staff);
        $other = $this->vehicle($this->user(User::ROLE_LTO_STAFF, 'NCR'));
        $this->actingAs($staff)->get(route('transfers.index'))->assertOk()
            ->assertViewHas('transferableVehicles', fn ($vehicles) => $vehicles->contains('id', $record->id) && ! $vehicles->contains('id', $other->id));
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $transfer = AreaTransferRequest::sole();

        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, $supervisorArea);
        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('forUnitTransferCount', 0)->assertViewHas('incomingTransferCount', 1)->assertSee('For Transfer');
        $this->get(route('lto.index', [
            'scope' => 'units', 'area' => 'SOUTH LUZON',
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $record->id)
            ->assertSee('Review Transfer')->assertSee('For Registration Transfer');
        $this->get(route('lto.index', ['unit_status' => 'registration_transfer', 'area' => 'SOUTH LUZON']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->get(route('transfers.index', ['tab' => 'incoming', 'selected_incoming' => $transfer->id]))->assertOk()
            ->assertViewHas('incomingTransfers', fn ($transfers) => $transfers->contains('id', $transfer->id))
            ->assertSee('action="'.route('transfers.accept', $transfer).'"', false)
            ->assertSee('action="'.route('transfers.reject', $transfer).'"', false)
            ->assertDontSee('id="transferTabModal"', false);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('href="'.route('transfers.show', $transfer).'#transfer-review"', false)
            ->assertSee('Review and Assign Staff')
            ->assertDontSee('action="'.route('transfers.accept', $transfer).'"', false)
            ->assertSee('action="'.route('transfers.reject', $transfer).'"', false);
        $this->getJson(route('transfers.suggest-series', ['brand' => 'HONDA', 'to_area' => 'SOUTH LUZON', 'transfer_id' => $transfer->id]))
            ->assertOk()->assertJsonStructure(['series_code']);
        $this->postJson(route('transfers.check-series'), ['code' => 'Hon SL 10 999 26', 'to_area' => 'SOUTH LUZON', 'transfer_id' => $transfer->id])
            ->assertOk()->assertJsonStructure(['is_duplicate']);

        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $transfer->fresh()->status);
        $this->post(route('transfers.'.$decision, $transfer), $decision === 'accept' ? ['assigned_to' => $supervisor->id] : [])->assertSessionHas('success');
        $this->assertSame($decision === 'accept' ? 'SOUTH LUZON' : 'NCR', $record->fresh()->region);
        $this->assertSame($decision === 'accept' ? AreaTransferRequest::STATUS_ACCEPTED : AreaTransferRequest::STATUS_REJECTED, $transfer->fresh()->status);
    }

    public static function nonReviewers(): array
    {
        return [
            'staff' => [User::ROLE_LTO_STAFF, 'SOUTH LUZON', 'active', 403],
            'IT admin' => [User::ROLE_IT_ADMIN, 'SOUTH LUZON', 'active', 403],
            'LTO admin' => [User::ROLE_LTO_ADMIN, 'SOUTH LUZON', 'active', 403],
            'dealer' => [User::ROLE_DEALERS, 'SOUTH LUZON', 'active', 403],
            'GM' => [User::ROLE_GM, 'SOUTH LUZON', 'active', 403],
            'other supervisor' => [User::ROLE_LTO_SUPERVISOR, 'DAVAO', 'active', 302],
            'inactive supervisor' => [User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON', 'inactive', 403],
        ];
    }

    #[DataProvider('nonReviewers')]
    public function test_only_the_active_destination_supervisor_can_accept_or_decline(string $role, string $area, string $status, int $responseStatus): void
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = $this->vehicle($source);
        $transfer = $record->transferRequests()->create([
            'from_area' => 'NCR', 'to_area' => 'SOUTH LUZON', 'requested_by' => $source->id,
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);
        $viewer = $this->user($role, $area);
        $viewer->update(['status' => $status]);
        $this->actingAs($viewer);
        $this->assertFalse($transfer->canBeDecidedBy($viewer));
        foreach (['accept', 'reject'] as $decision) {
            $this->post(route('transfers.'.$decision, $transfer))->assertStatus($responseStatus);
        }
        if ($viewer->can('view-area-transfers')) {
            $this->get(route('transfers.index'))->assertOk()
                ->assertDontSee('action="'.route('transfers.accept', $transfer).'"', false)
                ->assertDontSee('action="'.route('transfers.reject', $transfer).'"', false);
        }
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $transfer->fresh()->status);
        $this->assertSame('NCR', $record->fresh()->region);
    }

    public function test_supervisors_and_admins_cannot_initiate_transfers(): void
    {
        foreach ([User::ROLE_LTO_SUPERVISOR, User::ROLE_IT_ADMIN] as $role) {
            $user = $this->user($role, 'NCR');
            $record = $this->vehicle($user);
            $this->actingAs($user)->get(route('lto.show', $record))->assertOk()
                ->assertDontSee('id="transferModal_vehicle_'.$record->id.'"', false);
            $this->get(route('transfers.index'))->assertOk()->assertDontSee('id="transferTabModal"', false);
            $this->post(route('transfers.store'), [
                'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'SOUTH LUZON',
            ])->assertForbidden();
        }
        $this->assertDatabaseEmpty('area_transfer_requests');
    }

    private function user(string $role, string $area): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => 'active']);
    }

    private function vehicle(User $creator): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'DESTINATION-'.(LtoRecord::count() + 1),
            'customer' => 'TRANSFER CUSTOMER', 'region' => $creator->region, 'branch' => $creator->region,
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $creator->id,
        ]);
    }
}
