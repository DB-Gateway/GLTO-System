<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DealerHondaBranchVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_honda_dealer_sees_only_its_branch_across_case_and_cars_variants(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'Honda Cars Makati',
        ]);
        $own = [
            $this->record('HONDA MAKATI', 'OWN-1'),
            $this->record('Honda Makati', 'OWN-2'),
            $this->record('honda cars makati', 'OWN-3'),
            $this->record('  Honda Cars Makati  ', 'OWN-4'),
        ];
        $other = [
            $this->record('HONDA ALABANG', 'OTHER-1'),
            $this->record('Honda Cars Alabang', 'OTHER-2'),
            $this->record('HYUNDAI MAKATI', 'OTHER-3'),
            $this->record('HONDA MAKATI EXTENSION', 'OTHER-4'),
        ];
        $ownRequests = array_map(fn ($record) => $this->payment([$record]), $own);
        $otherRequests = array_map(fn ($record) => $this->payment([$record]), $other);
        $mixed = $this->payment([$own[0], $other[0]]);
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertEqualsCanonicalizing(array_column($own, 'id'), $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->assertEqualsCanonicalizing(array_column($ownRequests, 'id'), $workflow->visibleRequests($dealer)->pluck('id')->all());

        $this->actingAs($dealer);
        foreach ($own as $record) {
            $this->get(route('lto.show', $record))->assertOk();
        }
        foreach ($other as $record) {
            $this->get(route('lto.show', $record))->assertNotFound();
        }
        foreach ($ownRequests as $request) {
            $this->followingRedirects()->get(route('rfp.show', $request))->assertOk();
        }
        foreach ([...$otherRequests, $mixed] as $request) {
            $this->get(route('rfp.show', $request))->assertForbidden();
        }
        $this->followingRedirects()->get(route('rfp.index', ['scope' => 'requests']))->assertOk()
            ->assertViewHas('rfps', fn ($rows) => $rows->pluck('id')->sort()->values()->all() === collect($ownRequests)->pluck('id')->sort()->values()->all());
    }

    public function test_branch_account_alias_is_case_insensitive_without_granting_other_branches(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'honda makati',
        ]);
        $own = $this->record('Honda Cars Makati', 'OTHER-ACCOUNT');
        $foreign = $this->record('Honda Cars Alabang', 'OTHER-ACCOUNT-FOREIGN');
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame([$own->id], $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->actingAs($dealer)->get(route('lto.show', $own))->assertOk();
        $this->get(route('lto.show', $foreign))->assertNotFound();
    }

    public function test_las_pinas_case_variants_and_requests_remain_branch_scoped(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'Honda Cars Las Piñas',
        ]);
        $own = $this->record('honda cars las piñas', 'PINAS-1');
        $uppercase = $this->record('HONDA LAS PIÑAS', 'PINAS-UPPER');
        $foreign = $this->record('Honda Cars Makati', 'PINAS-2');
        $ownRequest = $this->payment([$own]);
        $uppercaseRequest = $this->payment([$uppercase]);
        $otherRequest = $this->payment([$foreign]);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing([$own->id, $uppercase->id], $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ownRequest->id, $uppercaseRequest->id], $workflow->visibleRequests($dealer)->pluck('id')->all());
        $this->actingAs($dealer)->followingRedirects()->get(route('rfp.show', $ownRequest))->assertOk();
        $this->get(route('rfp.show', $otherRequest))->assertForbidden();
    }

    private function record(string $branch, string $cs): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => $branch, 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => $cs, 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
    }

    private function payment(array $records): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => uniqid('RFP-'), 'request_series_code' => uniqid('SERIES-'),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Processing', 'total_amount' => 1,
        ]);
        foreach ($records as $record) {
            $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1]);
        }

        return $request;
    }
}
