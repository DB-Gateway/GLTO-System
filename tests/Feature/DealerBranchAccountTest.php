<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DealerBranchAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_dealers_see_only_their_branch_and_complete_branch_requests(): void
    {
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $own = $this->record('HONDA MAKATI', 'NCR', 'OWN');
        $other = $this->record('HYUNDAI MAKATI', 'NCR', 'OTHER');
        $wrongArea = $this->record('HONDA MAKATI', 'CEBU', 'WRONG');
        $ownRequest = $this->payment([$own]);
        $otherRequest = $this->payment([$other]);
        $mixed = $this->payment([$own, $other]);
        $unlinked = $this->payment([]);
        $partial = $this->payment([$own]);
        $partial->items()->create(['item_description' => 'Unknown unit', 'amount' => 1]);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing([$own->id], $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ownRequest->id], $workflow->visibleRequests($dealer)->pluck('id')->all());
        $this->actingAs($dealer)->get(route('lto.show', $own))->assertOk();
        $this->get(route('lto.show', $other))->assertNotFound();
        $this->get(route('lto.show', $wrongArea))->assertNotFound();
        foreach ([$otherRequest, $mixed, $unlinked, $partial] as $rfp) {
            $this->get(route('rfp.show', $rfp))->assertForbidden();
        }

        $dealer->update(['branch' => null]);
        $this->assertSame(0, $workflow->visibleRecords($dealer->fresh())->count());
        $this->assertSame(0, $workflow->visibleRequests($dealer->fresh())->count());
    }

    public function test_admin_can_assign_multiple_dealers_to_branches_in_one_area_and_cannot_assign_the_wrong_area(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']));
        $base = ['name' => 'Branch Dealer', 'role' => User::ROLE_DEALERS, 'region' => 'NCR', 'password' => 'temporary-password'];
        $this->post(route('users.store'), $base + ['email' => 'honda@example.test', 'branch' => 'HONDA MAKATI'])->assertSessionHasNoErrors();
        $this->post(route('users.store'), $base + ['email' => 'hyundai@example.test', 'branch' => 'HYUNDAI MAKATI'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'honda@example.test', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'brand' => 'HONDA']);
        $this->post(route('users.store'), $base + ['email' => 'wrong@example.test', 'branch' => 'SUZUKI PALAWAN'])->assertSessionHasErrors('region');
        $this->post(route('users.store'), $base + ['email' => 'missing@example.test'])->assertSessionHasErrors('branch');
    }

    public function test_dealer_cannot_lookup_or_list_another_branchs_fee_override(): void
    {
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        ScopedFeeRate::create(['area' => 'NCR', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'pnp_fee' => 11, 'misc_fee' => 12]);
        ScopedFeeRate::create(['area' => 'NCR', 'brand' => 'HYUNDAI', 'branch' => 'HYUNDAI MAKATI', 'pnp_fee' => 21, 'misc_fee' => 22]);
        $this->actingAs($dealer)->get(route('fees.index', ['rate_branch' => 'HYUNDAI MAKATI']))->assertForbidden();
        $this->getJson(route('fees.lookup', ['branch' => 'HYUNDAI MAKATI']))->assertForbidden();
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA']))->assertOk()->assertJson(['pnp_fee' => 11, 'misc_fee' => 12]);
    }

    public function test_supervisor_sees_assigned_area_and_incoming_transfers_but_not_unrelated_or_unassigned_records(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => ' sl ', 'branch' => 'HONDA MAKATI']);
        $own = $this->record('SUZUKI SAN PABLO', 'SOUTH LUZON', 'SUP-OWN');
        $alias = $this->record('SUZUKI SAN PABLO', ' sl ', 'SUP-ALIAS');
        $foreign = $this->record('HONDA MAKATI', 'NCR', 'SUP-FOREIGN');
        $blank = $this->record('HONDA MAKATI', '', 'SUP-BLANK');
        $incoming = $this->record('HONDA MAKATI', 'NCR', 'SUP-INCOMING');
        $incoming->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_to_area' => 'SOUTH LUZON']);
        $ownRequest = $this->payment([$own]);
        $ownRequest->update(['from_region' => ' sl ']);
        $foreignRequest = $this->payment([$foreign]);
        $incomingRequest = $this->payment([$incoming]);
        $incomingRequest->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_to_area' => 'SOUTH LUZON']);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing([$own->id, $alias->id, $incoming->id], $workflow->visibleRecords($supervisor)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ownRequest->id, $incomingRequest->id], $workflow->visibleRequests($supervisor)->pluck('id')->all());
        foreach ([null, '', 'UNKNOWN'] as $invalid) {
            $supervisor->update(['region' => $invalid]);
            $this->assertSame(0, $workflow->visibleRecords($supervisor->fresh())->count());
            $this->assertSame(0, $workflow->visibleRequests($supervisor->fresh())->count());
        }
    }

    private function record(string $branch, string $region, string $cs): LtoRecord
    {
        return LtoRecord::create(['brand' => 'HONDA', 'branch' => $branch, 'region' => $region,
            'model' => 'CITY', 'customer' => 'TEST CUSTOMER', 'cs_no' => $cs, 'status' => 'Encoded', 'yana_status' => 'For Request']);
    }

    private function payment(array $records): PaymentRequest
    {
        $rfp = PaymentRequest::create(['rfp_number' => uniqid('RFP-'), 'request_series_code' => uniqid('SERIES-'),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing', 'total_amount' => 1]);
        foreach ($records as $record) {
            $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1]);
        }

        return $rfp;
    }
}
