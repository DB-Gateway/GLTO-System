<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\SubmitsTransfersAsStaff;
use Tests\TestCase;

class AreaTransferWorkflowTest extends TestCase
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

    private function vehicle(string $region, string $csNo = 'CS-001', array $attributes = []): LtoRecord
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

    private function paymentRequest(string $region, LtoRecord $record): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.strtoupper(uniqid()),
            'request_series_code' => 'Hon '.$region.' 10 001 26',
            'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA',
            'from_region' => $region,
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea($region)['payee'],
            'requested_date' => '2026-10-16',
            'total_amount' => 7870,
            'amount_in_words' => 'SEVEN THOUSAND EIGHT HUNDRED SEVENTY PESOS ONLY',
            'status' => 'For Approval',
        ]);

        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration fees for '.$record->cs_no,
            'amount' => 7870,
        ]);

        return $rfp;
    }

    public function test_regional_supervisors_and_staff_only_see_their_own_area_records_and_requests(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');

        $ncrVehicle = $this->vehicle('NCR', 'NCR-001');
        $cebuVehicle = $this->vehicle('CEBU', 'CEB-001');

        $ncrRfp = $this->paymentRequest('NCR', $ncrVehicle);
        $cebuRfp = $this->paymentRequest('CEBU', $cebuVehicle);

        // NCR Supervisor sees only NCR records and requests
        $response = $this->actingAs($ncrSupervisor)->get(route('lto.index', ['scope' => 'all']));
        $response->assertOk()->assertSee('NCR-001')->assertDontSee('CEB-001');

        $response = $this->actingAs($ncrSupervisor)->followingRedirects()->get(route('rfp.queue'));
        $response->assertOk()->assertSee($ncrRfp->request_series_code)->assertDontSee($cebuRfp->request_series_code);

        // NCR Supervisor cannot view Cebu vehicle or RFP directly
        $this->actingAs($ncrSupervisor)->get(route('lto.show', $cebuVehicle))->assertNotFound();
        $this->actingAs($ncrSupervisor)->get(route('rfp.show', $cebuRfp))->assertForbidden();

        // Cebu Supervisor sees only Cebu records and requests
        $response = $this->actingAs($cebuSupervisor)->get(route('lto.index', ['scope' => 'all']));
        $response->assertOk()->assertSee('CEB-001')->assertDontSee('NCR-001');

        $response = $this->actingAs($cebuSupervisor)->followingRedirects()->get(route('rfp.queue'));
        $response->assertOk()->assertSee($cebuRfp->request_series_code)->assertDontSee($ncrRfp->request_series_code);
    }

    public function test_staff_can_request_transfer_to_another_area_without_payment_request(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'TRANSFER-001');

        $response = $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
            'transfer_notes' => 'Transferring vehicle for Cebu field office processing.',
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $vehicle->refresh();
        $this->assertSame('Awaiting Approval', $vehicle->transfer_status);
        $this->assertSame('NCR', $vehicle->transfer_from_area);
        $this->assertSame('CEBU', $vehicle->transfer_to_area);

        $transfer = AreaTransferRequest::sole();
        $this->assertSame($vehicle->id, $transfer->lto_record_id);
        $this->assertNull($transfer->payment_request_id);
        $this->assertSame('NCR', $transfer->from_area);
        $this->assertSame('CEBU', $transfer->to_area);
        $this->assertSame('Awaiting Approval', $transfer->status);
        $this->assertSame(User::ROLE_LTO_STAFF, $transfer->requestedBy->role);
    }

    public function test_supervisor_can_open_vehicle_transfer_modal_and_submit_an_unprocessed_unit_in_their_area(): void
    {
        $supervisor = $this->supervisor('NCR');
        $staff = $this->staff('NCR');
        $vehicle = $this->vehicle('NCR', 'SUPERVISOR-TRANSFER', ['created_by' => $staff->id]);

        $this->actingAs($supervisor)->get(route('lto.show', $vehicle))->assertOk()
            ->assertSee('id="transferModal_vehicle_'.$vehicle->id.'"', false)
            ->assertSee('Transfer processing to another regional LTO department');
        $this->from(route('lto.show', $vehicle))->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
        ])->assertRedirect(route('lto.show', $vehicle))->assertSessionHas('success');

        $transfer = AreaTransferRequest::sole();
        $this->assertSame($supervisor->id, $transfer->requested_by);
        $this->assertSame('NCR', $transfer->from_area);
        $this->assertSame('CEBU', $transfer->to_area);
        $this->assertSame('Awaiting Approval', $vehicle->fresh()->transfer_status);
        $this->get(route('lto.show', $vehicle))->assertOk()
            ->assertDontSee('id="transferModal_vehicle_'.$vehicle->id.'"', false);

        $this->post(route('transfers.accept', $transfer))->assertSessionHas('error');
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
        $destination = $this->supervisor('CEBU');
        $this->actingAs($destination)->post(route('transfers.accept', $transfer), ['assigned_to' => $destination->id])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('CEBU', $vehicle->fresh()->region);
    }

    public function test_supervisor_cannot_submit_vehicle_transfers_from_another_area(): void
    {
        $supervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('DAVAO', 'SUPERVISOR-OUTSIDE-AREA');

        $this->actingAs($supervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
        ])->assertNotFound();

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertNull($vehicle->fresh()->transfer_status);
    }

    public function test_inactive_supervisor_cannot_open_or_submit_a_vehicle_transfer(): void
    {
        $supervisor = $this->supervisor('NCR');
        $supervisor->update(['status' => 'inactive']);
        $vehicle = $this->vehicle('NCR', 'INACTIVE-SUPERVISOR-TRANSFER');

        $this->actingAs($supervisor)->get(route('lto.show', $vehicle))->assertOk()
            ->assertDontSee('id="transferModal_vehicle_'.$vehicle->id.'"', false);
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
        ])->assertForbidden();

        $this->assertDatabaseEmpty('area_transfer_requests');
    }

    public function test_supervisor_cannot_transfer_vehicles_through_a_payment_request(): void
    {
        $supervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'RFP-TRANSFER-001');
        $rfp = $this->paymentRequest('NCR', $vehicle);

        $this->actingAs($supervisor)->get(route('rfp.show', $rfp))->assertOk()
            ->assertDontSee('id="transferModal_payment_request_'.$rfp->id.'"', false);
        $this->post(route('transfers.store'), [
            'target_type' => 'payment_request', 'target_id' => $rfp->id, 'to_area' => 'DAVAO',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertNull($rfp->fresh()->transfer_status);
        $this->assertNull($vehicle->fresh()->transfer_status);
    }

    public function test_staff_can_open_vehicle_transfer_modal_and_submit_their_own_unprocessed_unit(): void
    {
        $staff = $this->staff('NCR');
        $vehicle = $this->vehicle('NCR', 'STAFF-TRANSFER', ['created_by' => $staff->id]);
        $this->actingAs($staff);

        $this->get(route('lto.show', $vehicle))->assertOk()
            ->assertSee('id="transferModal_vehicle_'.$vehicle->id.'"', false);
        $this->getJson(route('transfers.suggest-series', ['brand' => 'HONDA', 'to_area' => 'CEBU']))
            ->assertOk()->assertJsonStructure(['series_code', 'is_duplicate', 'suggested_code']);
        $this->postJson(route('transfers.check-series'), ['code' => 'Hon CEB 10 099 26', 'to_area' => 'CEBU'])
            ->assertOk()->assertJsonStructure(['is_duplicate']);
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
        ])->assertRedirect()->assertSessionHas('success');

        $transfer = AreaTransferRequest::sole();
        $this->assertSame($staff->id, $transfer->requested_by);
        $this->assertNull($transfer->payment_request_id);
        $this->assertSame('CEBU', $transfer->to_area);
        $this->assertSame('Awaiting Approval', $vehicle->fresh()->transfer_status);
        $this->post(route('transfers.accept', $transfer))->assertForbidden();
        $this->post(route('transfers.reject', $transfer))->assertForbidden();
    }

    public function test_staff_cannot_submit_transfers_for_another_staffs_records_or_another_area(): void
    {
        $staff = $this->staff('NCR');
        $otherStaff = $this->staff('NCR');
        $this->actingAs($staff);
        foreach ([['NCR', $otherStaff->id], ['DAVAO', $staff->id]] as $index => [$area, $ownerId]) {
            $vehicle = $this->vehicle($area, 'STAFF-TRANSFER-SCOPE-'.$index, ['created_by' => $ownerId]);
            $rfp = $this->paymentRequest($area, $vehicle);
            $rfp->update(['requested_by' => $ownerId]);
            foreach (['vehicle' => $vehicle->id, 'payment_request' => $rfp->id] as $type => $id) {
                $this->post(route('transfers.store'), [
                    'target_type' => $type, 'target_id' => $id, 'to_area' => 'CEBU',
                ])->assertNotFound();
            }
        }
        $this->assertDatabaseEmpty('area_transfer_requests');
    }

    public function test_staff_cannot_transfer_to_their_own_current_area(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'SAME-AREA-001');

        $response = $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'NCR',
        ]);

        $response->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseEmpty('area_transfer_requests');
    }

    public function test_origin_supervisor_cannot_accept_or_reject_an_outgoing_transfer_request(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'SELF-APPROVE-001');

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
        ]);

        $transfer = AreaTransferRequest::sole();

        // The origin supervisor cannot review an incoming transfer for another area.
        $response = $this->actingAs($ncrSupervisor)->post(route('transfers.accept', $transfer));
        $response->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);

        // Rejection is also limited to the destination supervisor.
        $response = $this->actingAs($ncrSupervisor)->post(route('transfers.reject', $transfer));
        $response->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
    }

    public function test_supervisor_from_unrelated_area_cannot_accept_or_reject_transfer(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $davaoSupervisor = $this->supervisor('DAVAO');
        $vehicle = $this->vehicle('NCR', 'THIRD-PARTY-001');

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
        ]);

        $transfer = AreaTransferRequest::sole();

        // Davao supervisor attempts to accept a transfer targeting Cebu
        $response = $this->actingAs($davaoSupervisor)->post(route('transfers.accept', $transfer));
        $response->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
    }

    public function test_destination_area_supervisor_accepts_transfer_and_updates_area_rates(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'ACCEPT-001');

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
            'transfer_notes' => 'Please process in Cebu office.',
        ]);

        $transfer = AreaTransferRequest::sole();

        // Cebu supervisor can view the pending vehicle
        $response = $this->actingAs($cebuSupervisor)->get(route('lto.show', $vehicle));
        $response->assertOk()->assertSee('Transfer awaiting approval: NCR &rarr; CEBU', false);

        // Cebu supervisor accepts the transfer
        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $transfer), [
            'response_notes' => 'Transfer accepted by Cebu LTO.',
            'assigned_to' => $cebuSupervisor->id,
        ]);
        $response->assertRedirect()->assertSessionHas('success');

        $transfer->refresh();
        $vehicle->refresh();

        $this->assertSame('Accepted', $transfer->status);
        $this->assertSame($cebuSupervisor->id, $transfer->responded_by);
        $this->assertNotNull($transfer->responded_at);

        $cebuRates = RfpRates::forArea('CEBU');
        $this->assertSame('CEBU', $vehicle->region);
        $this->assertSame('Transferred', $vehicle->transfer_status);
        $this->assertSame('NCR', $vehicle->transfer_from_area);
        $this->assertSame('CEBU', $vehicle->transfer_to_area);
        $this->assertEquals((float) $cebuRates['lto_fee'], (float) $vehicle->lto_fee);
        $this->assertEquals((float) $cebuRates['pnp_fee'], (float) $vehicle->pnp_fee);
        $this->assertEquals((float) $cebuRates['misc_fee'], (float) $vehicle->misc_fee);

        // Now Cebu supervisor owns the record, NCR supervisor no longer sees it in their regular table
        $this->actingAs($cebuSupervisor)->get(route('lto.index'))->assertSee('ACCEPT-001');
        $this->actingAs($ncrSupervisor)->get(route('lto.index'))->assertDontSee('ACCEPT-001');
    }

    public function test_destination_area_supervisor_can_reject_transfer(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'REJECT-001');

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
        ]);

        $transfer = AreaTransferRequest::sole();

        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.reject', $transfer), [
            'response_notes' => 'Rejected due to incomplete release paperwork.',
        ]);
        $response->assertRedirect()->assertSessionHas('success');

        $transfer->refresh();
        $vehicle->refresh();

        $this->assertSame('Rejected', $transfer->status);
        $this->assertSame($cebuSupervisor->id, $transfer->responded_by);
        $this->assertSame('NCR', $vehicle->region);
        $this->assertSame('Rejected', $vehicle->transfer_status);

        // Record remains in NCR
        $this->actingAs($ncrSupervisor)->get(route('lto.index'))->assertSee('REJECT-001');
    }

    public function test_creating_vehicle_with_existing_cs_no_prompts_user_with_exact_area(): void
    {
        $staff = $this->staff('NCR');
        $this->vehicle('CEBU', 'EXISTING-CS-123');

        $response = $this->actingAs($staff)->post(route('lto.store'), [
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'color' => 'White',
            'customer' => 'Duplicate Customer',
            'cs_no' => 'EXISTING-CS-123',
            'yana_status' => 'For Request',
        ]);

        $response->assertSessionHasErrors('cs_no');
        $error = session('errors')->first('cs_no');
        $this->assertStringContainsString('Vehicle with CS No. EXISTING-CS-123 already exists in CEBU area', $error);
    }

    public function test_importing_vehicle_with_existing_cs_no_in_another_area_prompts_user_with_area(): void
    {
        $staff = $this->staff('NCR');
        $this->vehicle('DAVAO', 'DVO-999');

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Proposed template');
        $sheet->fromArray([
            ['No.', 'AREA BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASED DATE', 'CS NO', 'ENGINE NO.', 'CHASSIS NO.', 'CUSTOMER NAME', 'STATUS'],
            [1, 'HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-01', 'DVO-999', 'ENG-1', 'VIN-1', 'Juan', 'For Request'],
            [2, 'HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-01', 'DVO-998', 'ENG-2', 'VIN-2', 'Maria', 'For Request'],
            [3, 'HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-01', 'DVO-997', 'ENG-3', 'VIN-3', 'Pedro', 'For Request'],
            [4, 'HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-01', 'DVO-996', 'ENG-4', 'VIN-4', 'Ana', 'For Request'],
            [5, 'HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-01', 'DVO-995', 'ENG-5', 'VIN-5', 'Jose', 'For Request'],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'import-dup-');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        $file = new UploadedFile($path, 'test-import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        // Because it detects a duplicate existing in DAVAO, preview triggers review
        $response = $this->actingAs($staff)->post(route('lto.import'), ['file' => $file]);
        $response->assertOk()->assertViewIs('lto.import-review');
        $response->assertSeeText('Vehicle with CS No. DVO-999 already exists in DAVAO area');

        unlink($path);
    }

    public function test_transfers_index_renders_top_switch_and_two_column_grid(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'GRID-TEST-001', [
            'engine_no' => 'ENG-GRID-001',
            'chassis_no' => 'VIN-GRID-001',
        ]);

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
            'transfer_notes' => 'Urgent transfer for Cebu customer delivery.',
        ]);

        $response = $this->actingAs($cebuSupervisor)->get(route('transfers.index'));
        $response->assertOk();

        // Unified LTO Filter Toolbar & Vehicle Table Card
        $response->assertSee('unified-toolbar--lto', false);
        $response->assertSee('unified-table-card--vehicles', false);
        $response->assertSee('Incoming Requests');
        $response->assertDontSee('transfers-filter-pills', false);

        // Row & Inline Drawer Content
        $response->assertSee('GRID-TEST-001');
        $response->assertSee('NCR');
        $response->assertSee('CEBU');
        $response->assertSee('Urgent transfer for Cebu customer delivery.');
        $response->assertSee('ENG-GRID-001');
        $response->assertSee('VIN-GRID-001');

        // Accept and Reject buttons inside the inline review drawer
        $response->assertSee('Accept Transfer into CEBU');
        $response->assertSee('Reject Request');
    }

    public function test_transfer_drawers_start_minimized_even_when_a_row_is_selected(): void
    {
        $source = $this->supervisor('NCR');
        $destination = $this->supervisor('CEBU');
        $assignedStaff = $this->staff('CEBU');
        $pendingVehicle = $this->vehicle('NCR', 'COLLAPSED-PENDING');
        $acceptedVehicle = $this->vehicle('NCR', 'COLLAPSED-ACCEPTED');

        foreach ([$pendingVehicle, $acceptedVehicle] as $vehicle) {
            $this->submitTransferAsStaff($source, $vehicle, [
                'target_type' => 'vehicle',
                'target_id' => $vehicle->id,
                'to_area' => 'CEBU',
            ])->assertSessionHas('success');
        }
        $pendingTransfer = $pendingVehicle->transferRequests()->sole();
        $acceptedTransfer = $acceptedVehicle->transferRequests()->sole();
        $this->actingAs($destination)->post(route('transfers.accept', $acceptedTransfer), [
            'assigned_to' => $assignedStaff->id,
        ])->assertSessionHas('success');

        foreach ([[], ['selected_history' => $acceptedTransfer->id], ['selected_incoming' => $pendingTransfer->id]] as $query) {
            $response = $this->actingAs($destination)->get(route('transfers.index', $query))->assertOk();
            $document = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            try {
                $document->loadHTML($response->getContent());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $xpath = new \DOMXPath($document);
            $drawers = $xpath->query('//tr[@data-transfer-review-row or @data-transfer-assign-row or @data-transfer-timeline-row]');
            $this->assertSame(4, $drawers->length);
            foreach ($drawers as $drawer) {
                $this->assertTrue($drawer->hasAttribute('hidden'), $drawer->getAttribute('id').' should start minimized.');
            }
            $toggles = $xpath->query('//button[@data-transfer-review-toggle or @data-transfer-assign-toggle or @data-transfer-timeline-toggle]');
            $this->assertSame(4, $toggles->length);
            foreach ($toggles as $toggle) {
                $this->assertSame('false', $toggle->getAttribute('aria-expanded'));
            }
            $this->assertSame(0, $xpath->query('//tr[contains(concat(" ", normalize-space(@class), " "), " is-expanded ")]')->length);
        }
    }

    public function test_transfers_history_displays_step_by_step_timeline_and_vehicle_information(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $davaoSupervisor = $this->supervisor('DAVAO');

        $vehicle = $this->vehicle('NCR', 'MULTI-TRANSFER-001', [
            'engine_no' => 'ENG-HIST-999',
            'chassis_no' => 'VIN-HIST-999',
        ]);

        $cebuStaff = $this->staff('CEBU');

        // Transfer 1: NCR -> CEBU (Accepted and assigned)
        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
            'transfer_notes' => 'First transfer from NCR to Cebu.',
        ]);
        $t1 = AreaTransferRequest::latest('id')->first();
        $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $t1), [
            'response_notes' => 'Accepted by Cebu supervisor.',
            'assigned_to' => $cebuStaff->id,
        ]);

        // Transfer 2: CEBU -> DAVAO (Accepted)
        $this->submitTransferAsStaff($cebuStaff, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'DAVAO',
            'transfer_notes' => 'Second transfer from Cebu to Davao.',
        ]);
        $t2 = AreaTransferRequest::latest('id')->first();
        $this->actingAs($davaoSupervisor)->post(route('transfers.accept', $t2), [
            'response_notes' => 'Accepted by Davao supervisor.',
            'assigned_to' => $davaoSupervisor->id,
        ]);

        // Davao supervisor views history
        $response = $this->actingAs($davaoSupervisor)->get(route('transfers.index', ['tab' => 'history']));
        $response->assertOk();

        // Unified table card is present
        $response->assertSee('unified-table-card--vehicles', false);

        // Vehicle specifications in history row and timeline drawer
        $response->assertSee('MULTI-TRANSFER-001');
        $response->assertSee('ENG-HIST-999');
        $response->assertSee('VIN-HIST-999');

        // Multi-transfer step-by-step timeline
        $response->assertSee('Transfer timeline');
        $response->assertSee('Transfer #1');
        $response->assertSee('Transfer #2');
        $response->assertSee('Initiated');
        $response->assertSee('Area review');
        $response->assertSee('Accepted');
        $response->assertSee('First transfer from NCR to Cebu.');
        $response->assertSee('Second transfer from Cebu to Davao.');
    }

    public function test_suggest_series_returns_destination_area_preset_series_code(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'SUGGEST-001');

        $response = $this->actingAs($ncrSupervisor)->getJson(route('transfers.suggest-series', [
            'brand' => 'HONDA',
            'to_area' => 'CEBU',
            'vehicle_id' => $vehicle->id,
        ]));

        $response->assertOk()
            ->assertJsonStructure(['series_code', 'is_duplicate', 'suggested_code', 'canonical_area']);
        $code = $response->json('series_code');
        $this->assertStringContainsString('Hon CEB', $code);
    }

    public function test_check_series_detects_existing_code_and_suggests_next_available(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $existingVehicle = $this->vehicle('CEBU', 'EXISTING-001', [
            'request_series_code' => 'Hon CEB 10 001 26',
        ]);
        $transferVehicle = $this->vehicle('NCR', 'TRANSFER-SERIES-001');

        $response = $this->actingAs($ncrSupervisor)->postJson(route('transfers.check-series'), [
            'code' => 'Hon CEB 10 001 26',
            'brand' => 'HONDA',
            'to_area' => 'CEBU',
            'vehicle_id' => $transferVehicle->id,
        ]);

        $response->assertOk();
        $this->assertTrue($response->json('is_duplicate'));
        $this->assertStringContainsString('EXISTING-001', $response->json('duplicate_info.description'));
        $this->assertNotSame('Hon CEB 10 001 26', $response->json('suggested_code'));
        $this->assertStringContainsString('Hon CEB', $response->json('suggested_code'));
    }

    public function test_transfer_with_manually_edited_series_code(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $vehicle = $this->vehicle('NCR', 'CUSTOM-CODE-001');

        $response = $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'DAVAO',
            'request_series_code' => 'Hon DVO 10 088 26',
            'transfer_notes' => 'Custom series assigned.',
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $transfer = AreaTransferRequest::sole();
        $this->assertSame('Hon DVO 10 088 26', $transfer->request_series_code);
    }

    public function test_transfer_duplicate_series_can_be_auto_assigned_new_code(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $this->vehicle('DAVAO', 'EXISTING-DVO-001', [
            'request_series_code' => 'Hon DVO 10 001 26',
        ]);
        $vehicle = $this->vehicle('NCR', 'COLLIDE-001');

        // Submitting with duplicate without confirmation returns error
        $response = $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'DAVAO',
            'request_series_code' => 'Hon DVO 10 001 26',
        ]);
        $response->assertSessionHas('duplicate_series_error');

        // Submitting with auto_assign_duplicate = true assigns next available series code
        $response = $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'DAVAO',
            'request_series_code' => 'Hon DVO 10 001 26',
            'auto_assign_duplicate' => 1,
        ]);
        $response->assertRedirect()->assertSessionHas('success');

        $transfer = AreaTransferRequest::sole();
        $this->assertNotSame('Hon DVO 10 001 26', $transfer->request_series_code);
        $this->assertStringContainsString('Hon DVO', $transfer->request_series_code);
    }

    public function test_pending_transfer_cannot_be_accepted_after_vehicle_enters_processing(): void
    {
        $source = $this->supervisor('NCR');
        $destination = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'SERIES-ACCEPT-001');

        $this->submitTransferAsStaff($source, $vehicle, [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
        ])->assertSessionHas('success');
        $transfer = AreaTransferRequest::sole();
        $rfp = $this->paymentRequest('NCR', $vehicle);

        $this->actingAs($destination)->get(route('transfers.index'))->assertOk()
            ->assertDontSee('id="incoming_accept_form_'.$transfer->id.'"', false)
            ->assertSee('This unit has already entered processing and cannot be transferred.');
        $this->get(route('lto.show', $vehicle))->assertOk()
            ->assertDontSee('action="'.route('transfers.accept', $transfer).'"', false);
        $this->post(route('transfers.accept', $transfer))
            ->assertRedirect()->assertSessionHas('error');

        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
        $this->assertSame('NCR', $vehicle->fresh()->region);
        $this->assertSame('NCR', $rfp->fresh()->from_region);
        $this->post(route('transfers.reject', $transfer))->assertSessionHas('success');
    }

    public function test_transfers_index_displays_destination_series_code_and_supervisor_review_controls(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'UI-TEST-001', [
            'engine_no' => 'ENG-UI-001',
            'chassis_no' => 'VIN-UI-001',
        ]);

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
            'request_series_code' => 'Hon CEB 10 009 26',
        ]);

        $transfer = AreaTransferRequest::sole();
        $response = $this->actingAs($cebuSupervisor)->get(route('transfers.index'));
        $response->assertOk();

        // Supervisors can initiate transfers and review incoming requests.
        $response->assertSee('Transfer Vehicle to Another Area');
        $response->assertSee('id="transferTabModal"', false);

        // Acceptance allocates the destination series automatically without an editable preset.
        $response->assertDontSee('CONFIRM DESTINATION REQUEST SERIES CODE');
        $response->assertDontSee('id="request_series_code_incoming_'.$transfer->id.'"', false);
        $response->assertDontSee('id="incoming_dup_modal"', false);
    }

    public function test_destination_supervisor_accepts_with_an_automatic_series_and_ignores_a_manual_override(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');
        $vehicle = $this->vehicle('NCR', 'EDIT-PRESET-001', [
            'request_series_code' => 'Hon NCR 10 001 26',
        ]);

        // NCR supervisor requests transfer into Cebu (background series generation)
        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
        ]);

        $transfer = AreaTransferRequest::sole();
        $this->assertSame('Awaiting Approval', $transfer->status);

        // Legacy clients cannot override the automatically allocated destination series.
        $customCode = 'Hon CEB 10 099 26';
        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $transfer), [
            'request_series_code' => $customCode,
            'response_notes' => 'Customized series code approved by Cebu.',
            'assigned_to' => $cebuSupervisor->id,
        ]);

        $response->assertRedirect()->assertSessionHas('success');
        $this->assertNotSame($customCode, $transfer->fresh()->request_series_code);
        $this->assertStringStartsWith('Hon CEB ', $transfer->fresh()->request_series_code);
        $this->assertSame($transfer->fresh()->request_series_code, $vehicle->fresh()->request_series_code);
        $this->assertSame('CEBU', $vehicle->fresh()->region);
    }

    public function test_check_series_detects_duplicate_and_suggests_next_available(): void
    {
        $cebuSupervisor = $this->supervisor('CEBU');

        // Existing vehicle in Cebu with code
        $this->vehicle('CEBU', 'EXISTING-001', [
            'request_series_code' => 'Hon CEB 10 001 26',
        ]);

        $response = $this->actingAs($cebuSupervisor)->postJson(route('transfers.check-series'), [
            'code' => 'Hon CEB 10 001 26',
            'brand' => 'HONDA',
            'to_area' => 'CEBU',
        ]);

        $response->assertOk();
        $data = $response->json();
        $this->assertTrue($data['is_duplicate']);
        $this->assertNotEmpty($data['suggested_code']);
        $this->assertNotSame('Hon CEB 10 001 26', $data['suggested_code']);
    }

    public function test_destination_supervisor_duplicate_code_with_auto_assign_resolves_conflict(): void
    {
        $ncrSupervisor = $this->supervisor('NCR');
        $cebuSupervisor = $this->supervisor('CEBU');

        // Existing vehicle in Cebu with sequence 001
        $this->vehicle('CEBU', 'TAKEN-001', [
            'request_series_code' => 'Hon CEB 10 001 26',
        ]);

        $vehicle = $this->vehicle('NCR', 'TRANSFER-DUP-001');

        $this->submitTransferAsStaff($ncrSupervisor, $vehicle, [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'CEBU',
        ]);

        $transfer = AreaTransferRequest::sole();

        // Cebu supervisor accepts, but specifies the conflicting code with auto_assign_duplicate enabled
        $response = $this->actingAs($cebuSupervisor)->post(route('transfers.accept', $transfer), [
            'request_series_code' => 'Hon CEB 10 001 26',
            'auto_assign_duplicate' => 1,
            'assigned_to' => $cebuSupervisor->id,
        ]);

        $response->assertRedirect()->assertSessionHas('success');
        $freshCode = $vehicle->fresh()->request_series_code;
        $this->assertNotSame('Hon CEB 10 001 26', $freshCode);
        $this->assertSame('CEBU', $vehicle->fresh()->region);
    }
}
