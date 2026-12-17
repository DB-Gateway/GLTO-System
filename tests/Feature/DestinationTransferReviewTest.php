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
            ->assertSee('For Registration Transfer');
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

    public function test_destination_supervisor_can_select_awaiting_approval_checkbox_and_review_transfer_section_in_modal(): void
    {
        $originStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $destinationSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON');
        $destinationStaff = $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON');
        $record = $this->vehicle($originStaff);

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $transfer = AreaTransferRequest::sole();

        // Destination supervisor sees an enabled incoming-accept checkbox wired to section=transfer&modal=1.
        $indexHtml = $this->actingAs($destinationSupervisor)
            ->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->assertSee('id="transfer-incoming-accept-modal"', false)
            ->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$indexHtml);
        $xpath = new \DOMXPath($dom);
        $checkbox = $xpath->query('//input[@data-incoming-accept-box and @value="'.$transfer->id.'" and not(@disabled)]')->item(0);
        $this->assertNotNull($checkbox, 'Destination supervisor should have a clickable checkbox for awaiting approval transfers.');
        $modalUrl = $checkbox->getAttribute('data-modal-url');
        $this->assertStringContainsString('section=transfer', $modalUrl);
        $this->assertStringContainsString('transfer_id='.$transfer->id, $modalUrl);
        $this->assertStringContainsString('modal=1', $modalUrl);

        // Destination LTO staff (not supervisor) cannot decide, so does not get a clickable incoming-accept checkbox.
        $staffHtml = $this->actingAs($destinationStaff)
            ->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'awaiting-approval']))
            ->assertOk()
            ->getContent();
        $staffDom = new \DOMDocument;
        @$staffDom->loadHTML('<?xml encoding="UTF-8">'.$staffHtml);
        $staffXpath = new \DOMXPath($staffDom);
        $this->assertSame(0, $staffXpath->query('//input[@data-incoming-accept-box]')->length);

        // Loading the modal URL as destination supervisor renders ONLY #section-transfer with Accept/Reject controls.
        $this->actingAs($destinationSupervisor)->get($modalUrl)
            ->assertOk()
            ->assertSee('id="section-transfer"', false)
            ->assertDontSee('id="section-vehicle"', false)
            ->assertSee('id="transfer-review"', false)
            ->assertSee('action="'.route('transfers.accept', $transfer).'"', false)
            ->assertSee('action="'.route('transfers.reject', $transfer).'"', false)
            ->assertSee('<input type="hidden" name="modal" value="1">', false);

        // Accepting inside the modal stays in modal=1 and posts gls:transfer-updated to window.parent.
        $acceptResponse = $this->actingAs($destinationSupervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $destinationStaff->id,
            'return_to' => 'transfer',
            'modal' => '1',
        ]);
        $acceptResponse->assertSessionHas('success');
        $redirectLocation = (string) $acceptResponse->headers->get('Location');
        $this->assertStringContainsString('section=transfer', $redirectLocation);
        $this->assertStringContainsString('modal=1', $redirectLocation);

        $this->actingAs($destinationSupervisor)->get($redirectLocation)
            ->assertOk()
            ->assertSee('id="section-transfer"', false)
            ->assertDontSee('id="section-vehicle"', false)
            ->assertSee('gls:transfer-updated');

        // Once accepted, the vehicle must NOT show as Available for Transfer and is locked from being transferred back to origin or another region.
        $this->assertFalse($record->fresh()->isUnprocessedForTransfer());
        foreach ([$destinationSupervisor, $destinationStaff] as $destUser) {
            $availableHtml = $this->actingAs($destUser)
                ->get(route('transfers.index', ['status' => 'available']))
                ->assertOk()
                ->getContent();
            $availableDom = new \DOMDocument;
            @$availableDom->loadHTML('<?xml encoding="UTF-8">'.$availableHtml);
            $availableXpath = new \DOMXPath($availableDom);
            $this->assertSame(0, $availableXpath->query('//tbody[@id="historyTableBody"]//tr[@data-record-id="'.$record->id.'"]')->length);

            $allHtml = $this->actingAs($destUser)
                ->get(route('transfers.index'))
                ->assertOk()
                ->getContent();
            $allDom = new \DOMDocument;
            @$allDom->loadHTML('<?xml encoding="UTF-8">'.$allHtml);
            $allXpath = new \DOMXPath($allDom);
            $this->assertSame(0, $allXpath->query('//input[@data-unit-select and @value="'.$record->id.'" and @data-transfer-selectable="true"]')->length);

            foreach (['NCR', 'CEBU'] as $targetArea) {
                $this->actingAs($destUser)->post(route('transfers.store'), [
                    'target_type' => 'vehicle',
                    'target_id' => $record->id,
                    'to_area' => $targetArea,
                ])->assertSessionHas('error');
            }
        }
        $this->assertSame(1, AreaTransferRequest::count());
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
