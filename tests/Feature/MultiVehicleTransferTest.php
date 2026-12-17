<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\EmergencyUploadBackup;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MultiVehicleTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'local']);
        Storage::fake('local');
    }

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

    private function vehicle(string $region, string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'Customer '.$csNo,
            'branch' => 'HONDA MAKATI',
            'region' => $region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'lto_fee' => 7000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
            'total_fee' => 7870,
        ], $attributes));
    }

    public function test_transfers_toolbar_prepares_selected_vehicles_and_filter_keeps_their_page(): void
    {
        $staff = $this->staff('NCR');
        $vehicle = $this->vehicle('NCR', 'TRANSFER-ROW-001', ['created_by' => $staff->id]);

        foreach (range(2, 13) as $index) {
            $this->vehicle('NCR', sprintf('TRANSFER-ROW-%03d', $index), ['created_by' => $staff->id]);
        }

        $filters = ['search' => 'TRANSFER-ROW', 'per_page' => 12, 'sort_by' => 'id', 'sort_order' => 'desc'];
        $this->actingAs($staff)->get(route('transfers.index', [...$filters, 'page' => 2]))->assertOk()
            ->assertSee('id="vehicleTransferPrepareBtn"', false)
            ->assertSee('data-transfer-selected-count', false)
            ->assertSee('data-transfer-selectable="true"', false)
            ->assertViewHas('autoFilterTransferVehicleIds', [$vehicle->id])
            ->assertDontSee('data-transfer-unit', false)
            ->assertSee('id="ltoTransferModal"', false)
            ->assertSee('id="ltoTransferForm"', false);

        $this->get(route('transfers.index', [
            ...$filters,
            'status' => 'available',
            'transfer_selected_record' => $vehicle->id,
        ]))->assertOk()
            ->assertViewHas('transferEntries', fn ($entries) => $entries->currentPage() === 2
                && $entries->getCollection()->pluck('vehicle.id')->all() === [$vehicle->id])
            ->assertViewHas('autoFilterTransferVehicleIds', [])
            ->assertSee('data-current-page="2"', false)
            ->assertDontSee('name="transfer_selected_record"', false)
            ->assertDontSee('transfer_selected_record=', false);
    }

    public function test_multi_vehicle_transfer_submission_assigns_shared_series_code_and_creates_linked_requests(): void
    {
        $supervisor = $this->supervisor('NCR');
        $v1 = $this->vehicle('NCR', 'BATCH-TR-001', ['created_by' => $supervisor->id]);
        $v2 = $this->vehicle('NCR', 'BATCH-TR-002', ['created_by' => $supervisor->id]);
        $v3 = $this->vehicle('NCR', 'BATCH-TR-003', ['created_by' => $supervisor->id]);

        $file = UploadedFile::fake()->create('endorsement.pdf', 500, 'application/pdf');

        $response = $this->actingAs($supervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id, $v3->id],
            'to_area' => 'CEBU',
            'transfer_notes' => 'Bulk inter-regional transfer of 3 Honda units to Cebu.',
            'documents' => [$file],
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        // Verify all 3 vehicles are now awaiting transfer to CEBU
        $v1->refresh();
        $v2->refresh();
        $v3->refresh();

        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $v1->transfer_status);
        $this->assertSame('CEBU', $v1->transfer_to_area);
        $this->assertSame('NCR', $v1->transfer_from_area);

        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $v2->transfer_status);
        $this->assertSame('CEBU', $v2->transfer_to_area);

        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $v3->transfer_status);
        $this->assertSame('CEBU', $v3->transfer_to_area);

        // Verify 3 transfer requests were created
        $transfers = AreaTransferRequest::whereIn('lto_record_id', [$v1->id, $v2->id, $v3->id])->get();
        $this->assertCount(3, $transfers);

        // All 3 transfers must share the exact same destination request_series_code
        $seriesCodes = $transfers->pluck('request_series_code')->unique();
        $this->assertCount(1, $seriesCodes, 'All vehicles in the batch must share the exact same series code.');
        $sharedSeries = $seriesCodes->first();
        $this->assertNotEmpty($sharedSeries);

        // Verify attached documents are present for each transfer in the batch
        foreach ($transfers as $t) {
            $this->assertSame('NCR', $t->from_area);
            $this->assertSame('CEBU', $t->to_area);
            $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $t->status);
            $this->assertSame('Bulk inter-regional transfer of 3 Honda units to Cebu.', $t->transfer_notes);
            $this->assertGreaterThan(0, $t->documents()->count());
        }

        $copies = iterator_to_array(app(EmergencyUploadBackup::class)->pending(Storage::disk('recovery_backups')), false);
        $this->assertEqualsCanonicalizing(
            $transfers->flatMap(fn (AreaTransferRequest $transfer) => $transfer->documents()->pluck('path'))->all(),
            array_column($copies, 'path')
        );
    }

    public function test_transfers_index_renders_grouping_toggle_and_series_code_attributes(): void
    {
        $supervisor = $this->supervisor('NCR');
        $v1 = $this->vehicle('NCR', 'GROUP-001', ['created_by' => $supervisor->id]);
        $v2 = $this->vehicle('NCR', 'GROUP-002', ['created_by' => $supervisor->id]);

        $this->actingAs($supervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id],
            'to_area' => 'CEBU',
            'transfer_notes' => 'Grouped transfer test.',
        ]);

        $transfer = AreaTransferRequest::where('lto_record_id', $v1->id)->firstOrFail();
        $sharedSeries = $transfer->request_series_code;

        // Destination supervisor views incoming transfers
        $cebuSupervisor = $this->supervisor('CEBU');
        $response = $this->actingAs($cebuSupervisor)->get(route('transfers.index', ['tab' => 'incoming']));
        $response->assertOk();

        // Check for grouping toggle button
        $response->assertSee('data-toggle-transfer-grouping', false);

        // Check for series data attributes and inline series code badge
        $response->assertSee('data-series-code="'.$sharedSeries.'"', false);
        $response->assertSee('data-group-badge-cell', false);
        $response->assertSee('data-group-slot', false);
        $response->assertSee('transfer-series-code-line', false);
    }

    public function test_transfers_show_displays_batch_counterparts(): void
    {
        $supervisor = $this->supervisor('NCR');
        $v1 = $this->vehicle('NCR', 'BATCH-SHOW-001', ['created_by' => $supervisor->id]);
        $v2 = $this->vehicle('NCR', 'BATCH-SHOW-002', ['created_by' => $supervisor->id]);

        $this->actingAs($supervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id],
            'to_area' => 'CEBU',
            'transfer_notes' => 'Batch show test.',
        ]);

        $t1 = AreaTransferRequest::where('lto_record_id', $v1->id)->firstOrFail();
        $t2 = AreaTransferRequest::where('lto_record_id', $v2->id)->firstOrFail();

        $response = $this->actingAs($supervisor)->get(route('transfers.show', $t1));
        $response->assertOk();

        // Should display the batch counterpart indicator
        $response->assertSee('Also transferred:');
        $response->assertSee('BATCH-SHOW-002');
        $response->assertSee(route('transfers.show', $t2));
    }

    public function test_destination_supervisor_accepts_transfers_and_units_transition_to_destination_region(): void
    {
        $supervisor = $this->supervisor('NCR');
        $v1 = $this->vehicle('NCR', 'ACCEPT-001', ['created_by' => $supervisor->id]);
        $v2 = $this->vehicle('NCR', 'ACCEPT-002', ['created_by' => $supervisor->id]);

        $this->actingAs($supervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'record_ids' => [$v1->id, $v2->id],
            'to_area' => 'CEBU',
            'transfer_notes' => 'Bulk acceptance test.',
        ]);

        $cebuSupervisor = $this->supervisor('CEBU');
        $cebuStaff = $this->staff('CEBU');

        $t1 = AreaTransferRequest::where('lto_record_id', $v1->id)->firstOrFail();
        $t2 = AreaTransferRequest::where('lto_record_id', $v2->id)->firstOrFail();

        // Accept first transfer
        $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $t1), [
            'assigned_to' => $cebuStaff->id,
            'response_notes' => 'Accepted unit 1',
        ])->assertRedirect()->assertSessionHas('success');

        // Accept second transfer
        $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $t2), [
            'assigned_to' => $cebuStaff->id,
            'response_notes' => 'Accepted unit 2',
        ])->assertRedirect()->assertSessionHas('success');

        $v1->refresh();
        $v2->refresh();

        $this->assertSame('CEBU', $v1->region);
        $this->assertSame('Transferred', $v1->transfer_status);
        $this->assertSame('CEBU', $v2->region);
        $this->assertSame('Transferred', $v2->transfer_status);

        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $t1->fresh()->status);
        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $t2->fresh()->status);
        $this->assertSame($cebuStaff->id, $t1->fresh()->assigned_to);
        $this->assertSame($cebuStaff->id, $t2->fresh()->assigned_to);
    }
}
