<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardTransferCardTest extends TestCase
{
    use RefreshDatabase;

    public static function transferViewers(): array
    {
        return [
            'supervisor' => [User::ROLE_LTO_SUPERVISOR, 2],
            'staff' => [User::ROLE_LTO_STAFF, 1],
            'IT admin' => [User::ROLE_IT_ADMIN, 4],
        ];
    }

    #[DataProvider('transferViewers')]
    public function test_registration_transfer_card_counts_only_visible_outgoing_vehicles(string $role, int $count): void
    {
        $user = $this->user($role, 'NCR');
        $requester = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $colleague = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $outgoing = $this->vehicle($user, 'NCR');
        $this->transfer($outgoing, $user, 'CEBU');
        $otherOutgoing = $this->vehicle($colleague, 'NCR');
        $otherOutgoing->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_to_area' => 'DAVAO']);
        $incoming = $this->vehicle($requester, 'CEBU');
        $this->transfer($incoming, $requester, 'NCR', syncVehicle: false);
        $unrelated = $this->vehicle($requester, 'CEBU');
        $this->transfer($unrelated, $requester, 'DAVAO');
        foreach ([AreaTransferRequest::STATUS_ACCEPTED, AreaTransferRequest::STATUS_REJECTED] as $status) {
            $this->transfer($this->vehicle($user, 'NCR'), $user, 'CEBU', $status);
        }
        $this->vehicle($user, 'NCR');

        $expectedIds = match ($role) {
            User::ROLE_LTO_STAFF => [$outgoing->id],
            User::ROLE_IT_ADMIN => [$outgoing->id, $otherOutgoing->id, $incoming->id, $unrelated->id],
            default => [$outgoing->id, $otherOutgoing->id],
        };
        $this->actingAs($user);
        $this->assertCardAndFilter($count, $expectedIds);
        if ($role !== User::ROLE_IT_ADMIN) {
            $this->assertIncomingCard(1, [$incoming->activeTransferRequest->id]);
        }

        if ($role === User::ROLE_LTO_STAFF) {
            $transfer = $incoming->activeTransferRequest;
            $this->post(route('transfers.accept', $transfer))->assertForbidden();
            $this->post(route('transfers.reject', $transfer))->assertForbidden();
        }
    }

    public function test_destination_supervisor_counts_incoming_area_aliases_without_vehicle_transfer_flags(): void
    {
        $source = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $destination = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $record = $this->vehicle($source, 'NCR');
        $transfer = $this->transfer($record, $source, 'CEB', syncVehicle: false);

        $this->actingAs($destination);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(1, [$transfer->id]);
        $transfer->update(['status' => AreaTransferRequest::STATUS_REJECTED]);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(0, []);
    }

    public static function transferResolutions(): array
    {
        return ['accepted' => ['accept'], 'rejected' => ['reject']];
    }

    public function test_lto_incoming_and_rejected_transfer_filters_use_transfer_and_vehicle_visibility(): void
    {
        $source = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $destination = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $incoming = $this->vehicle($source, 'NCR');
        $this->transfer($incoming, $source, 'CEB', syncVehicle: false);
        $this->transfer($this->vehicle($source, 'NCR'), $source, 'DAVAO');

        $rejected = $this->vehicle($destination, 'CEBU');
        $this->transfer($rejected, $destination, 'NCR', AreaTransferRequest::STATUS_REJECTED);
        $this->transfer($this->vehicle($source, 'NCR'), $source, 'DAVAO', AreaTransferRequest::STATUS_REJECTED);

        $this->actingAs($destination);
        foreach (['incoming_transfer' => $incoming, 'rejected_transfer' => $rejected] as $filter => $record) {
            $this->get(route('lto.index', ['unit_status' => $filter]))->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$record->id]);
            $this->getJson(route('lto.search', ['unit_status' => $filter, 'search' => 'TRANSFER-CARD']))
                ->assertOk()->assertJsonCount(1, 'vehicles')->assertJsonPath('vehicles.0.title', $record->cs_no);
        }
        $this->get(route('lto.index'))->assertOk()->assertSee('value="incoming_transfer"', false)->assertSee('value="rejected_transfer"', false);

        $this->actingAs($this->user(User::ROLE_LTO_STAFF, 'CEBU'))->get(route('lto.index', ['unit_status' => 'incoming_transfer']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->actingAs($this->user(User::ROLE_DEALERS, 'CEBU'))->get(route('lto.index'))->assertOk()
            ->assertDontSee('value="incoming_transfer"', false)->assertDontSee('value="rejected_transfer"', false);
    }

    public function test_legacy_rfp_transfers_count_the_same_vehicles_as_the_registration_transfer_filter(): void
    {
        $source = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $records = [$this->vehicle($source, 'NCR'), $this->vehicle($source, 'NCR')];
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LEGACY-DASHBOARD-TRANSFER', 'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing', 'requested_by' => $source->id,
        ]);
        foreach ($records as $record) {
            $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 800]);
        }
        $transfer = $rfp->transferRequests()->create([
            'requested_by' => $source->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);

        $this->actingAs($source);
        $this->assertCardAndFilter(2, array_map(fn ($record) => $record->id, $records));
        $transfer->update(['status' => AreaTransferRequest::STATUS_ACCEPTED]);
        $this->assertCardAndFilter(0, []);
    }

    #[DataProvider('transferResolutions')]
    public function test_transfer_count_updates_when_a_transfer_is_requested_and_resolved(string $resolution): void
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $destination = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $record = $this->vehicle($source, 'NCR');
        $this->actingAs($source);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(0, []);
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
        ])->assertSessionHas('success');
        $this->assertCardAndFilter(1, [$record->id]);
        $this->assertIncomingCard(0, []);
        $this->actingAs($destination);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(1, [AreaTransferRequest::sole()->id]);
        $this->post(route('transfers.'.$resolution, AreaTransferRequest::sole()), $resolution === 'accept' ? ['assigned_to' => $destination->id] : [])->assertSessionHas('success');
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(0, []);
        $this->actingAs($source);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(0, []);
    }

    public static function regionalTransferViewers(): array
    {
        return ['staff' => [User::ROLE_LTO_STAFF], 'supervisor' => [User::ROLE_LTO_SUPERVISOR]];
    }

    #[DataProvider('regionalTransferViewers')]
    public function test_incoming_card_counts_all_pending_requests_to_the_region_and_excludes_outgoing_and_resolved_transfers(string $role): void
    {
        $viewer = $this->user($role, 'SOUTH LUZON');
        $ncrStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $cebuStaff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $regionalStaff = $role === User::ROLE_LTO_STAFF ? $viewer : $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON');
        $first = $this->transfer($this->vehicle($ncrStaff, 'NCR'), $ncrStaff, 'SOUTH LUZON');
        $second = $this->transfer($this->vehicle($cebuStaff, 'CEBU'), $cebuStaff, 'SL', syncVehicle: false);
        $outgoing = $this->vehicle($regionalStaff, 'SOUTH LUZON');
        $this->transfer($outgoing, $regionalStaff, 'NCR');
        $this->transfer($this->vehicle($ncrStaff, 'NCR'), $ncrStaff, 'NORTH LUZON');
        foreach ([AreaTransferRequest::STATUS_ACCEPTED, AreaTransferRequest::STATUS_REJECTED, AreaTransferRequest::STATUS_CANCELLED] as $status) {
            $this->transfer($this->vehicle($ncrStaff, 'NCR'), $ncrStaff, 'SOUTH LUZON', $status);
        }

        $this->actingAs($viewer);
        $this->assertCardAndFilter(1, [$outgoing->id]);
        $this->assertIncomingCard(2, [$first->id, $second->id]);
    }

    public function test_incoming_card_is_hidden_for_other_roles_and_unassigned_staff_do_not_count_every_region(): void
    {
        foreach ([User::ROLE_IT_ADMIN, User::ROLE_LTO_ADMIN, User::ROLE_DEALERS, User::ROLE_GM] as $role) {
            $this->actingAs($this->user($role, 'NCR'))->get(route('dashboard'))->assertOk()->assertDontSee('Transfer Incoming');
        }
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $this->transfer($this->vehicle($source, 'NCR'), $source, 'SOUTH LUZON');
        $unassigned = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $unassigned->update(['region' => null]);
        $this->actingAs($unassigned);
        $this->assertCardAndFilter(0, []);
        $this->assertIncomingCard(0, []);
    }

    private function assertCardAndFilter(int $count, array $ids): void
    {
        $response = $this->get(route('dashboard'))->assertOk()->assertViewHas('forUnitTransferCount', $count);
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $cards = $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//a[contains(@class,"tone-rose")]');
        $this->assertCount(1, $cards);
        $this->assertSame('Transfer Outgoing', trim($xpath->evaluate('string(.//div[contains(@class,"stat-label")])', $cards->item(0))));
        $this->assertSame((string) $count, trim($xpath->evaluate('string(.//div[contains(@class,"stat-value")])', $cards->item(0))));
        $this->assertSame(route('lto.index', ['scope' => 'units', 'unit_status' => 'registration_transfer']), $cards->item(0)->getAttribute('href'));
        $page = $this->get($cards->item(0)->getAttribute('href'))->assertOk()
            ->assertViewHas('unitStatus', 'registration_transfer')->assertViewHas('forUnitTransferCount', $count)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === $count);
        $this->assertEqualsCanonicalizing($ids, $page->viewData('rows')->getCollection()->map(fn ($entry) => $entry['record']->id)->all());
        if (auth()->user()->isITAdmin()) {
            $this->assertCount(0, $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//a[.//div[contains(@class,"stat-label") and normalize-space(.)="Transfer Incoming"]]'));
        }
    }

    private function assertIncomingCard(int $count, array $ids): void
    {
        $response = $this->get(route('dashboard'))->assertOk()->assertViewHas('incomingTransferCount', $count);
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $cards = $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//a[.//div[contains(@class,"stat-label") and normalize-space(.)="Transfer Incoming"]]');
        $this->assertCount(1, $cards);
        $this->assertSame((string) $count, trim($xpath->evaluate('string(.//div[contains(@class,"stat-value")])', $cards->item(0))));
        $this->assertSame(route('transfers.index', ['tab' => 'incoming']), $cards->item(0)->getAttribute('href'));
        $page = $this->get($cards->item(0)->getAttribute('href'))->assertOk()
            ->assertViewHas('incomingTransfers', fn ($transfers) => $transfers->count() === $count);
        $this->assertEqualsCanonicalizing($ids, $page->viewData('incomingTransfers')->modelKeys());
        if (auth()->user()->isLTOStaff()) {
            $page->assertDontSee('class="transfers-accept-btn"', false)->assertDontSee('class="transfers-reject-btn"', false);
        }
    }

    private function user(string $role, string $region): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }

    private function vehicle(User $creator, string $area): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => $area, 'branch' => 'Gateway '.$area,
            'customer' => 'TRANSFER CUSTOMER', 'cs_no' => 'TRANSFER-CARD-'.(LtoRecord::count() + 1),
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $creator->id,
        ]);
    }

    private function transfer(LtoRecord $record, User $requester, string $to, string $status = AreaTransferRequest::STATUS_AWAITING_APPROVAL, bool $syncVehicle = true): AreaTransferRequest
    {
        $transfer = $record->transferRequests()->create([
            'requested_by' => $requester->id, 'from_area' => $record->region, 'to_area' => $to, 'status' => $status,
        ]);
        if ($syncVehicle) {
            $record->update([
                'transfer_status' => $status === AreaTransferRequest::STATUS_ACCEPTED ? 'Transferred' : $status,
                'transfer_from_area' => $record->region, 'transfer_to_area' => $to,
            ]);
        }

        return $transfer;
    }
}
