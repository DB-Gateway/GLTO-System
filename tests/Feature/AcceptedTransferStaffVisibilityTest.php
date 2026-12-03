<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcceptedTransferStaffVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public static function destinations(): array
    {
        $areas = [...User::REGIONS, 'SL', ' cam sur '];

        return array_combine($areas, array_map(fn ($area) => [$area], $areas));
    }

    #[DataProvider('destinations')]
    public function test_accepted_units_are_visible_only_to_assigned_destination_staff_without_changing_the_creator(string $area): void
    {
        $destination = RfpRates::canonicalArea($area);
        $source = $this->user($destination === 'NCR' ? 'CEBU' : 'NCR');
        $record = $this->vehicle($source);
        $staff = $this->user($area);
        $colleague = $this->user($destination);
        $supervisor = $this->user($destination, User::ROLE_LTO_SUPERVISOR);
        $transfer = $this->submit($source, $record, $destination);
        $workflow = app(LtoRequestWorkflow::class);

        foreach ([$staff, $colleague] as $viewer) {
            $this->assertFalse($workflow->visibleRecords($viewer)->whereKey($record->id)->exists());
        }

        $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])->assertSessionHas('success');

        $this->assertSame('For Request', $record->fresh()->status);
        $this->assertDatabaseEmpty('payment_requests');
        foreach ([$staff] as $viewer) {
            $this->assertTrue($workflow->visibleRecords($viewer)->whereKey($record->id)->exists());
            $this->assertTrue($workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $viewer)->whereKey($record->id)->exists());
        }
        $this->assertFalse($workflow->visibleRecords($colleague)->whereKey($record->id)->exists());
        $this->assertSame($source->id, $record->fresh()->created_by);
        $this->assertFalse($workflow->visibleRecords($source)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->visibleRecords($this->user($destination === 'PALAWAN' ? 'DAVAO' : 'PALAWAN'))
            ->whereKey($record->id)->exists());
        $staff->update(['region' => null]);
        $this->assertFalse($workflow->visibleRecords($staff)->whereKey($record->id)->exists());
    }

    public function test_destination_staff_can_find_accepted_units_and_create_a_registration_request(): void
    {
        $source = $this->user('NCR');
        $record = $this->vehicle($source);
        $transfer = $this->submit($source, $record, 'SOUTH LUZON');
        $supervisor = $this->user('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $staff = $this->user('SOUTH LUZON');
        $this->actingAs($supervisor)
            ->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])->assertSessionHas('success');
        $colleague = $this->user('SOUTH LUZON');
        $privateRecord = $this->vehicle($colleague);

        $this->assertDatabaseEmpty('payment_requests');
        foreach ([$staff, $supervisor] as $viewer) {
            $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertViewHas('fundsRequestedCount', 0)
                ->assertViewHas('recentRecords', fn ($records) => $records->firstWhere('id', $record->id)?->rfp_status === 'FOR REQUEST');
            $this->get(route('lto.index', ['unit_status' => 'for_request']))->assertOk()
                ->assertViewHas('records', fn ($records) => $records->contains(fn ($unit) => $unit->id === $record->id
                    && $unit->rfp_status === 'FOR REQUEST' && $unit->rfp_selectable));
            $this->get(route('lto.index', ['unit_status' => 'requested']))->assertOk()
                ->assertViewHas('totalFilteredUnits', 0);
        }
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalUnits', 1)->assertViewHas('forRequestCount', 1)
            ->assertViewHas('recentRecords', fn ($records) => $records->modelKeys() === [$record->id]);
        $this->get(route('lto.index', ['area' => 'SOUTH LUZON']))->assertOk()
            ->assertViewHas('totalUnits', 1)->assertViewHas('forRequestCount', 1)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $record->id)
            ->assertSee($record->cs_no)->assertDontSee($privateRecord->cs_no);
        $this->getJson(route('lto.search', ['search' => $record->cs_no]))->assertOk()->assertSee($record->cs_no);
        $this->get(route('lto.show', $record))->assertOk()->assertViewHas('canSubmitRegistrationRfp', true);
        $this->get(route('lto.edit', $record))->assertOk();
        $this->get(route('lto.index', ['compose_record' => $record->id]))->assertOk()
            ->assertViewHas('requestComposer', fn ($composer) => $composer['record']->id === $record->id);
        $this->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'SOUTH LUZON',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('SOUTH LUZON')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $rfp = PaymentRequest::sole();
        $this->assertSame($staff->id, $rfp->requested_by);
        $this->assertSame('SOUTH LUZON', $rfp->from_region);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->get(route('rfp.show', $rfp))->assertOk();
        foreach ([$staff, $supervisor] as $viewer) {
            $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertViewHas('fundsRequestedCount', 1)
                ->assertViewHas('recentRecords', fn ($records) => $records->firstWhere('id', $record->id)?->rfp_status === 'Funds Requested');
            $this->get(route('lto.index', ['unit_status' => 'requested']))->assertOk()
                ->assertViewHas('records', fn ($records) => $records->count() === 1
                    && $records->first()->id === $record->id && ! $records->first()->rfp_selectable);
        }
        $this->actingAs($colleague)->get(route('lto.index'))->assertOk()->assertDontSee($record->cs_no);
        $this->get(route('lto.show', $record))->assertNotFound();
        $this->get(route('rfp.show', $rfp))->assertForbidden();
        $this->assertSame($source->id, $record->fresh()->created_by);
    }

    public static function laterDecisions(): array
    {
        return ['accept' => ['accept'], 'reject' => ['reject'], 'cancel' => ['cancel']];
    }

    #[DataProvider('laterDecisions')]
    public function test_shared_access_follows_the_current_region_when_another_transfer_is_requested(string $decision): void
    {
        $source = $this->user('NCR');
        $record = $this->vehicle($source);
        $first = $this->submit($source, $record, 'SOUTH LUZON');
        $staff = $this->user('SOUTH LUZON');
        $this->actingAs($this->user('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR))
            ->post(route('transfers.accept', $first), ['assigned_to' => $staff->id])->assertSessionHas('success');
        $colleague = $this->user('SOUTH LUZON');
        $nextStaff = $this->user('DAVAO');
        $next = $this->submit($staff, $record, 'DAVAO');
        $workflow = app(LtoRequestWorkflow::class);

        foreach ([$staff] as $viewer) {
            $this->assertTrue($workflow->visibleRecords($viewer)->whereKey($record->id)->exists());
        }
        $this->assertFalse($workflow->visibleRecords($colleague)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->visibleRecords($nextStaff)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $staff)->whereKey($record->id)->exists());

        $reviewer = $decision === 'cancel' ? $staff : $this->user('DAVAO', User::ROLE_LTO_SUPERVISOR);
        $this->actingAs($reviewer)->post(route('transfers.'.$decision, $next), ['assigned_to' => $nextStaff->id])->assertSessionHas('success');

        foreach ([$staff] as $viewer) {
            $this->assertSame($decision !== 'accept', $workflow->visibleRecords($viewer)->whereKey($record->id)->exists());
        }
        $this->assertSame($decision === 'accept', $workflow->visibleRecords($nextStaff)->whereKey($record->id)->exists());
    }

    private function user(string $area, string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => 'active']);
    }

    private function vehicle(User $creator): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'ACCEPTED-'.(LtoRecord::count() + 1),
            'customer' => 'TRANSFER CUSTOMER', 'region' => $creator->region, 'branch' => $creator->region,
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $creator->id,
        ]);
    }

    private function submit(User $staff, LtoRecord $record, string $destination): AreaTransferRequest
    {
        $this->actingAs($staff)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => $destination,
        ])->assertSessionHas('success');

        return $record->transferRequests()->latest('id')->firstOrFail();
    }
}
