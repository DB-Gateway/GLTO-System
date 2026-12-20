<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AreaTransferEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private function vehicle(array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'ELIGIBILITY-'.uniqid(),
            'customer' => 'Transfer Customer', 'branch' => 'NCR', 'region' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => auth()->id(),
        ], $attributes));
    }

    public static function processedStates(): array
    {
        return [
            'ongoing registration' => [['status' => 'On Going Registration']],
            'under registration' => [['status' => 'Under Registration']],
            'processing' => [['status' => 'Processing']],
            'short payment' => [['status' => 'For Short Payment']],
            'short payment requested' => [['status' => 'Short Payment Requested']],
            'funds requested' => [['status' => 'Funds Requested']],
            'closed' => [['status' => 'Closed']],
            'finished' => [['status' => 'Finished']],
            'processed' => [['status' => 'LTO Processed']],
            'uploaded closed status' => [['yana_status' => 'Registered']],
            'short payment tracker' => [['short_payment_status' => 'For Approval']],
            'paid short payment' => [['short_payment_status' => 'Paid']],
            'imported registration' => [['imported_closed_at' => '2026-10-28 08:00:00']],
            'normalized closed' => [['status' => ' closed ']],
            'normalized uploaded registered' => [['yana_status' => ' registered ']],
            'unknown status' => [['status' => 'Unknown']],
        ];
    }

    public static function unprocessedStates(): array
    {
        return [
            'encoded' => [['status' => 'Encoded']],
            'for request' => [['status' => 'For Request']],
            'released without registration' => [['status' => 'Released', 'yana_status' => null]],
            'normalized values' => [['status' => ' encoded ', 'yana_status' => ' for request ', 'short_payment_status' => ' none ']],
        ];
    }

    #[DataProvider('unprocessedStates')]
    public function test_unprocessed_vehicles_remain_available_and_can_be_transferred(array $attributes): void
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $this->actingAs($user);
        $record = $this->vehicle($attributes);

        $this->get(route('transfers.index'))->assertOk()
            ->assertViewHas('transferableVehicleIds', fn ($ids) => in_array($record->id, $ids, true))
            ->assertSee('id="vehicleTransferPrepareBtn"', false)
            ->assertDontSee('data-transfer-unit', false)
            ->assertDontSee('Transfer Vehicle to Another Area');
        $this->get(route('lto.show', $record))->assertOk()
            ->assertDontSee('id="transferModal_vehicle_'.$record->id.'"', false);
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('Awaiting Approval', $record->fresh()->transfer_status);
        $this->get(route('transfers.index'))->assertOk()
            ->assertViewHas('transferableVehicleIds', fn ($ids) => ! in_array($record->id, $ids, true));
    }

    #[DataProvider('processedStates')]
    public function test_processed_vehicles_are_unavailable_in_picker_details_and_direct_submissions(array $attributes): void
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $this->actingAs($user);
        $eligible = $this->vehicle();
        $processed = $this->vehicle($attributes);

        $this->get(route('transfers.index'))->assertOk()
            ->assertViewHas('transferableVehicleIds', fn ($ids) => in_array($eligible->id, $ids, true)
                && ! in_array($processed->id, $ids, true));
        $this->get(route('lto.show', $processed))->assertOk()
            ->assertDontSee('id="transferModal_vehicle_'.$processed->id.'"', false);
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $processed->id, 'to_area' => 'CEBU',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertNull($processed->fresh()->transfer_status);
        $this->assertSame('NCR', $processed->fresh()->region);
    }

    public static function requestStates(): array
    {
        return [
            'awaiting approval' => ['For Approval', 'LTO Registration Fees'],
            'approved' => ['Approved', 'LTO Registration Fees'],
            'processing' => ['Processing', 'LTO Registration Fees'],
            'paid' => ['Paid', 'LTO Registration Fees'],
            'verification' => ['To be verified', 'LTO Registration Fees'],
            'closed' => ['Closed', 'LTO Registration Fees'],
            'finished' => ['Finished', 'LTO Registration Fees'],
            'short payment' => ['For Approval', 'LTO Fees - Short Payment'],
        ];
    }

    #[DataProvider('requestStates')]
    public function test_linked_requests_block_transfers_even_when_unit_status_is_still_encoded(string $status, string $type): void
    {
        foreach ([User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_STAFF, User::ROLE_IT_ADMIN] as $role) {
            $user = User::factory()->create(['role' => $role, 'region' => 'NCR', 'status' => 'active']);
            $this->actingAs($user);
            $record = $this->vehicle();
            $rfp = PaymentRequest::create([
                'rfp_number' => 'RFP-'.uniqid(), 'request_type' => $type, 'status' => $status,
                'brand' => 'HONDA', 'from_region' => 'NCR', 'payment_mode' => 'Check',
                'total_amount' => 100, 'requested_by' => $user->id,
            ]);
            $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Fees', 'amount' => 100]);

            $this->get(route('transfers.index'))->assertOk()
                ->assertViewHas('transferableVehicleIds', fn ($ids) => ! in_array($record->id, $ids, true));
            $this->get(route('lto.show', $record))->assertOk()
                ->assertDontSee('id="transferModal_vehicle_'.$record->id.'"', false);
            foreach (['vehicle' => $record->id, 'payment_request' => $rfp->id] as $target => $id) {
                $response = $this->post(route('transfers.store'), [
                    'target_type' => $target, 'target_id' => $id, 'to_area' => 'CEBU',
                ]);
                if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
                    $response->assertRedirect()->assertSessionHas('error');
                } else {
                    $response->assertForbidden();
                }
            }

            $this->assertNull($record->fresh()->transfer_status);
            $this->assertNull($rfp->fresh()->transfer_status);
        }
        $this->assertDatabaseEmpty('area_transfer_requests');
    }
}
