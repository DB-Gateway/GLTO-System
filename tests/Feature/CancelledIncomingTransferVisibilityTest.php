<?php

namespace Tests\Feature;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CancelledIncomingTransferVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelled_transfer_from_ncr_is_hidden_from_south_luzon_lto_users_and_excluded_from_dashboard_card(): void
    {
        Storage::fake('local');

        $ncrSupervisor = $this->makeUser(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $ncrStaff = $this->makeUser(User::ROLE_LTO_STAFF, 'NCR');
        $slSupervisor = $this->makeUser(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON');
        $slStaff = $this->makeUser(User::ROLE_LTO_STAFF, 'SOUTH LUZON');
        $itAdmin = $this->makeUser(User::ROLE_IT_ADMIN, 'NCR');

        // 1. NCR -> SOUTH LUZON cancelled transfer (and an alias 'SL' cancelled transfer)
        $cancelledVehicle = $this->makeVehicle($ncrStaff, 'NCR', 'CS-NCR-CANCEL-01');
        $cancelledTransfer = $this->makeTransfer($cancelledVehicle, $ncrStaff, 'SOUTH LUZON', AreaTransferRequest::STATUS_CANCELLED);
        Storage::disk('local')->put('transfer-documents/cancel-doc.pdf', '%PDF-1.4 test');
        $cancelledDoc = $cancelledTransfer->documents()->create([
            'disk' => 'local',
            'path' => 'transfer-documents/cancel-doc.pdf',
            'original_name' => 'cancel-doc.pdf',
            'mime_type' => 'application/pdf',
            'size' => 13,
        ]);

        $aliasCancelledVehicle = $this->makeVehicle($ncrStaff, 'NCR', 'CS-NCR-CANCEL-SL');
        $aliasCancelledTransfer = $this->makeTransfer($aliasCancelledVehicle, $ncrStaff, 'SL', AreaTransferRequest::STATUS_CANCELLED);

        // 2. NCR -> SOUTH LUZON awaiting approval transfer (should remain visible & counted)
        $incomingVehicle = $this->makeVehicle($ncrStaff, 'NCR', 'CS-NCR-PENDING-01');
        $incomingTransfer = $this->makeTransfer($incomingVehicle, $ncrStaff, 'SOUTH LUZON', AreaTransferRequest::STATUS_AWAITING_APPROVAL);

        // 3. SOUTH LUZON -> NCR cancelled outgoing transfer remains visible in origin history.
        $slOutgoingVehicle = $this->makeVehicle($slStaff, 'SOUTH LUZON', 'CS-SL-OUT-CANCEL');
        $slOutgoingCancelled = $this->makeTransfer($slOutgoingVehicle, $slStaff, 'NCR', AreaTransferRequest::STATUS_CANCELLED);

        foreach ([$slSupervisor, $slStaff] as $slUser) {
            // Transfers index: All Types, Transfer In, Status Canceled, Area NCR
            foreach ([
                [],
                ['transfer_type' => 'in'],
                ['transfer_type' => 'in', 'transfer_area' => 'NCR'],
                ['status' => 'canceled'],
            ] as $params) {
                $this->actingAs($slUser)->get(route('transfers.index', $params))
                    ->assertOk()
                    ->assertDontSee('CS-NCR-CANCEL-01')
                    ->assertDontSee('CS-NCR-CANCEL-SL');
            }

            // Searching by cancelled incoming vehicle CS No. returns no transfer or vehicle rows
            $this->actingAs($slUser)->get(route('transfers.index', ['search' => 'CS-NCR-CANCEL-01']))
                ->assertOk()
                ->assertViewHas('transferEntries', fn ($entries) => $entries->total() === 0);

            // Transfer In shows only the pending incoming transfer, not the cancelled ones
            $this->actingAs($slUser)->get(route('transfers.index', ['transfer_type' => 'in']))
                ->assertOk()
                ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$incomingTransfer->id]);

            // Status Canceled shows only South Luzon's own cancelled outgoing transfer
            $this->actingAs($slUser)->get(route('transfers.index', ['status' => 'canceled']))
                ->assertOk()
                ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$slOutgoingCancelled->id]);

            // Direct show & document endpoints deny access to cancelled incoming transfers
            $this->actingAs($slUser)->get(route('transfers.show', $cancelledTransfer))->assertNotFound();
            $this->actingAs($slUser)->get(route('transfers.show', $aliasCancelledTransfer))->assertNotFound();
            $this->actingAs($slUser)->get(route('transfers.documents.download', [$cancelledTransfer, $cancelledDoc]))->assertForbidden();
            $this->actingAs($slUser)->get(route('transfers.documents.preview', [$cancelledTransfer, $cancelledDoc]))->assertForbidden();

            // Export excludes cancelled incoming transfers
            $exportResponse = $this->actingAs($slUser)->get(route('transfers.export', ['tab' => 'history']))->assertOk();
            $exportedIds = $this->exportedTransferIds($exportResponse->streamedContent());
            $this->assertNotContains((string) $cancelledTransfer->id, $exportedIds);
            $this->assertNotContains((string) $aliasCancelledTransfer->id, $exportedIds);
            $this->assertContains((string) $slOutgoingCancelled->id, $exportedIds);

            // The dashboard counts pending requests in each direction.
            $dashboard = $this->actingAs($slUser)->get(route('dashboard'))
                ->assertOk()
                ->assertViewHas('transferInCount', 1)
                ->assertViewHas('transferOutCount', 0);

            $this->assertRegistrationTransfersCardCounts($dashboard->getContent(), expectedOut: 0, expectedIn: 1);
        }

        // Origin region (NCR) still sees its own cancelled outgoing transfers in history,
        // and does NOT see South Luzon's cancelled outgoing transfer destined for NCR.
        foreach ([$ncrSupervisor, $ncrStaff] as $ncrUser) {
            $this->actingAs($ncrUser)->get(route('transfers.index', ['transfer_type' => 'out', 'status' => 'canceled']))
                ->assertOk()
                ->assertSee('CS-NCR-CANCEL-01')
                ->assertSee('CS-NCR-CANCEL-SL')
                ->assertDontSee('CS-SL-OUT-CANCEL');

            $this->actingAs($ncrUser)->get(route('transfers.show', $cancelledTransfer))->assertOk();
            $this->actingAs($ncrUser)->get(route('transfers.show', $slOutgoingCancelled))->assertNotFound();

            $ncrDashboard = $this->actingAs($ncrUser)->get(route('dashboard'))
                ->assertOk()
                ->assertViewHas('transferOutCount', 1)
                ->assertViewHas('transferInCount', 0);

            $this->assertRegistrationTransfersCardCounts($ncrDashboard->getContent(), expectedOut: 1, expectedIn: 0);
        }

        // IT Admin still sees cancelled transfers in default/canceled view, but not under Transfer In
        $this->actingAs($itAdmin)->get(route('transfers.index', ['transfer_type' => 'in']))
            ->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$incomingTransfer->id]);
        $this->actingAs($itAdmin)->get(route('transfers.index', ['status' => 'canceled']))
            ->assertOk()
            ->assertSee('CS-NCR-CANCEL-01')
            ->assertSee('CS-SL-OUT-CANCEL');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 1)
            ->assertViewHas('transferInCount', 1);
    }

    public function test_cancelled_earlier_attempt_is_hidden_from_destination_timeline_and_undo_redirects_safely(): void
    {
        $ncrStaff = $this->makeUser(User::ROLE_LTO_STAFF, 'NCR');
        $slSupervisor = $this->makeUser(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON');
        $slStaff = $this->makeUser(User::ROLE_LTO_STAFF, 'SOUTH LUZON');

        $vehicle = $this->makeVehicle($ncrStaff, 'NCR', 'CS-RETRY-HIDE-01');

        // Attempt 1: NCR -> SOUTH LUZON, then cancelled by NCR
        $this->actingAs($ncrStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $attempt1 = AreaTransferRequest::where('lto_record_id', $vehicle->id)->firstOrFail();
        $this->actingAs($ncrStaff)->post(route('transfers.cancel', $attempt1))->assertSessionHas('success');

        // Attempt 2: NCR -> SOUTH LUZON again
        $this->actingAs($ncrStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $vehicle->id,
            'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $attempt2 = AreaTransferRequest::where('lto_record_id', $vehicle->id)->whereKeyNot($attempt1->id)->firstOrFail();

        // South Luzon viewing Attempt 2 should only see Attempt 2 in the transfer timeline, not cancelled Attempt 1
        $this->actingAs($slSupervisor)->get(route('transfers.show', $attempt2))
            ->assertOk()
            ->assertViewHas('vehicleTransfers', fn ($events) => $events->pluck('id')->all() === [$attempt2->id]);

        // South Luzon accepts Attempt 2, then undoes (cancels) it -> should redirect to transfers.index without 404
        $this->actingAs($slSupervisor)->post(route('transfers.accept', $attempt2), [
            'assigned_to' => $slStaff->id,
        ])->assertSessionHas('success');

        $this->actingAs($slSupervisor)->post(route('transfers.cancel', $attempt2), [
            'return_to' => 'transfer',
        ])->assertRedirect(route('transfers.index'))
            ->assertSessionHas('success', 'Transfer has been undone and marked as cancelled.');

        $this->actingAs($slSupervisor)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transferInCount', 0);
    }

    private function assertRegistrationTransfersCardCounts(string $html, int $expectedOut, int $expectedIn): void
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        $outCount = trim($xpath->evaluate('string(//section[contains(@class,"dashboard-status-card--transfers")]//a[.//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Transfer out"]]//span[contains(@class,"dashboard-ongoing-status-count")])'));
        $inCount = trim($xpath->evaluate('string(//section[contains(@class,"dashboard-status-card--transfers")]//a[.//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Transfer in"]]//span[contains(@class,"dashboard-ongoing-status-count")])'));

        $this->assertSame((string) $expectedOut, $outCount);
        $this->assertSame((string) $expectedIn, $inCount);
    }

    private function exportedTransferIds(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'transfer-export-');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::load($path);
            try {
                $rows = array_slice($book->getActiveSheet()->toArray(), 1);

                return array_map('strval', array_column($rows, 0));
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            @unlink($path);
        }
    }

    private function makeUser(string $role, string $region): User
    {
        return User::factory()->create([
            'role' => $role,
            'region' => $region,
            'branch' => 'LTO '.$region,
            'status' => 'active',
        ]);
    }

    private function makeVehicle(User $creator, string $region, string $csNo): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'CUSTOMER '.$csNo,
            'branch' => $region,
            'region' => $region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $creator->id,
        ]);
    }

    private function makeTransfer(LtoRecord $vehicle, User $requester, string $toArea, string $status): AreaTransferRequest
    {
        return AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id,
            'from_area' => $vehicle->region,
            'to_area' => $toArea,
            'status' => $status,
            'requested_by' => $requester->id,
        ]);
    }
}
