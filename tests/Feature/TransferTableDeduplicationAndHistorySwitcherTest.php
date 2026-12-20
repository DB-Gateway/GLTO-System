<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTableDeduplicationAndHistorySwitcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfers_table_does_not_duplicate_rejected_and_cancelled_rows_and_show_switcher_displays_timestamps(): void
    {
        $originSupervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'status' => 'active',
        ]);
        $destSupervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'CEBU',
            'status' => 'active',
        ]);

        $vehicle = LtoRecord::create([
            'cs_no' => 'DEDUP-TR-001',
            'customer' => 'Test Customer',
            'brand' => 'HONDA',
            'model' => 'CIVIC',
            'region' => 'NCR',
            'branch' => 'HONDA MANILA',
            'transfer_status' => 'Awaiting Approval',
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'DAVAO',
            'created_by' => $originSupervisor->id,
        ]);

        $rejectedAt = now()->setDate(2026, 12, 18)->setTime(6, 15, 0); // 2:15 PM Asia/Manila
        $cancelledAt = now()->setDate(2026, 12, 18)->setTime(7, 30, 0); // 3:30 PM Asia/Manila

        $rejected = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_REJECTED,
            'requested_by' => $originSupervisor->id,
            'responded_by' => $destSupervisor->id,
            'responded_at' => $rejectedAt,
            'response_notes' => 'Missing endorsement.',
        ]);

        $cancelled = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'ILOILO',
            'status' => AreaTransferRequest::STATUS_CANCELLED,
            'requested_by' => $originSupervisor->id,
            'responded_by' => $originSupervisor->id,
            'responded_at' => $cancelledAt,
            'response_notes' => 'Changed destination.',
        ]);

        $active = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'DAVAO',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $originSupervisor->id,
        ]);

        // Index table shows only the single latest transfer row for the vehicle (no duplicate rejected/cancelled rows).
        $indexResponse = $this->actingAs($originSupervisor)
            ->get(route('transfers.index'))
            ->assertOk()
            ->assertViewHas('transferEntries', fn ($entries) => $entries->total() === 1)
            ->assertSee('transfer-history-row-'.$active->id, false)
            ->assertDontSee('transfer-history-row-'.$rejected->id, false)
            ->assertDontSee('transfer-history-row-'.$cancelled->id, false);

        // Filtering by rejected or canceled does not resurface superseded history rows.
        $this->actingAs($originSupervisor)
            ->get(route('transfers.index', ['status' => 'rejected']))
            ->assertOk()
            ->assertDontSee('transfer-history-row-'.$rejected->id, false);

        $this->actingAs($originSupervisor)
            ->get(route('transfers.index', ['status' => 'canceled']))
            ->assertOk()
            ->assertDontSee('transfer-history-row-'.$cancelled->id, false);

        // Unified show page keeps all transfer history in unified-show-section-switcher with rejected/cancelled date & time.
        $showUrl = route('lto.show', [
            'record' => $vehicle,
            'section' => 'vehicle',
            'transfer_id' => $active->id,
            'from' => 'transfers',
        ]);

        $this->actingAs($originSupervisor)
            ->get($showUrl)
            ->assertOk()
            ->assertSee('unified-show-section-switcher no-print', false)
            ->assertSee('NCR &rarr; DAVAO (Awaiting Approval)', false)
            ->assertSee('NCR &rarr; ILOILO (Cancelled &middot; Dec 18, 2026 · 3:30 PM)', false)
            ->assertSee('NCR &rarr; CEBU (Rejected &middot; Dec 18, 2026 · 2:15 PM)', false);

        // Selecting a rejected or cancelled attempt also shows Rejected on / Cancelled on in Transfer details.
        $this->actingAs($originSupervisor)
            ->get(route('lto.show', ['record' => $vehicle, 'section' => 'transfer', 'transfer_id' => $rejected->id, 'from' => 'transfers']))
            ->assertOk()
            ->assertSee('Rejected on')
            ->assertSee('Dec 18, 2026 · 2:15 PM');

        $this->actingAs($originSupervisor)
            ->get(route('lto.show', ['record' => $vehicle, 'section' => 'transfer', 'transfer_id' => $cancelled->id, 'from' => 'transfers']))
            ->assertOk()
            ->assertSee('Cancelled on')
            ->assertSee('Dec 18, 2026 · 3:30 PM');
    }
}
