<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransferAcceptanceRequirementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Manila')->setDate(2026, 11, 4)->setTime(10, 0));
    }

    public function test_acceptance_requires_an_explicit_staff_selection_without_changing_transfer_or_sequence(): void
    {
        [$transfer, $supervisor] = $this->pending();
        $originalVehicle = $transfer->vehicle->fresh()->getAttributes();
        $originalTransfer = $transfer->fresh()->getAttributes();
        foreach ([[], ['assigned_to' => ''], ['assigned_to' => null]] as $input) {
            $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), $input)
                ->assertSessionHasErrors('assigned_to');
            $this->assertSame($originalTransfer, $transfer->fresh()->getAttributes());
            $this->assertSame($originalVehicle, $transfer->vehicle->fresh()->getAttributes());
            $this->assertDatabaseEmpty('payment_request_sequences');
        }
    }

    public function test_invalid_or_unavailable_assignees_do_not_change_the_transfer_or_reserve_a_batch(): void
    {
        [$transfer, $supervisor] = $this->pending();
        $invalidIds = [
            $this->user(User::ROLE_LTO_STAFF, 'NCR')->id,
            $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON', 'inactive')->id,
            $this->user(User::ROLE_DEALERS, 'SOUTH LUZON')->id,
            $this->user(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON')->id,
            999999,
        ];
        foreach ($invalidIds as $id) {
            $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $id])
                ->assertSessionHasErrors('assigned_to');
            $this->assertTrue($transfer->fresh()->isAwaitingApproval());
            $this->assertNull($transfer->fresh()->assigned_to);
            $this->assertSame('NCR', $transfer->vehicle->fresh()->region);
            $this->assertDatabaseEmpty('payment_request_sequences');
        }
    }

    public function test_acceptance_uses_the_last_stored_destination_batch_and_ignores_manual_series_overrides(): void
    {
        [$transfer, $supervisor, $staff] = $this->pending();
        PaymentRequest::create(['rfp_number' => 'LATEST-'.Str::uuid(), 'request_series_code' => " rSc-hOn  sL\t11 039 26 "]);
        LtoRecord::create(['brand' => 'HONDA', 'region' => 'SOUTH LUZON', 'branch' => 'SOUTH LUZON',
            'model' => 'CITY', 'customer' => 'Existing Customer',
            'cs_no' => 'LATEST-'.Str::uuid(), 'request_series_code' => 'Hon SL 11 041 26']);
        AreaTransferRequest::create(['from_area' => 'NCR', 'to_area' => 'SOUTH LUZON',
            'requested_by' => $transfer->requested_by, 'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'request_series_code' => 'Hon SL 11 045 26']);

        $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $staff->id, 'request_series_code' => 'INVALID MANUAL CODE', 'auto_assign_duplicate' => false,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('Hon SL 11 046 26', $transfer->fresh()->request_series_code);
        $this->assertSame('Hon SL 11 046 26', $transfer->vehicle->fresh()->request_series_code);
        $this->assertSame($staff->id, $transfer->fresh()->assigned_to);
        $this->assertSame($supervisor->id, $transfer->fresh()->assigned_by);
        $this->assertSame(1, $transfer->fresh()->assignment_version);
        $this->assertSame('SOUTH LUZON', $transfer->vehicle->fresh()->region);
        $this->assertEquals((float) RfpRates::forArea('SOUTH LUZON')['pnp_fee'], (float) $transfer->vehicle->fresh()->pnp_fee);
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:SL:2026-11', 'value' => 46]);
    }

    public function test_acceptance_continues_after_the_reserved_sequence_and_is_unique_across_acceptances(): void
    {
        [$first, $supervisor, $staff] = $this->pending();
        [$second] = $this->pending();
        DB::table('payment_request_sequences')->insert(['scope' => 'series:HON:SL:2026-11', 'value' => 90]);
        foreach ([$first, $second] as $transfer) {
            $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])
                ->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame('Hon SL 11 091 26', $first->fresh()->request_series_code);
        $this->assertSame('Hon SL 11 092 26', $second->fresh()->request_series_code);
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:SL:2026-11', 'value' => 92]);
    }

    public function test_acceptance_uses_the_current_manila_month_instead_of_the_old_pending_series(): void
    {
        [$transfer, $supervisor, $staff] = $this->pending();
        $transfer->update(['request_series_code' => 'Hon SL 11 999 26']);
        DB::table('payment_request_sequences')->insert(['scope' => 'series:HON:SL:2026-11', 'value' => 999]);
        $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 1)->startOfDay());
        $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Hon SL 12 001 26', $transfer->fresh()->request_series_code);
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:SL:2026-12', 'value' => 1]);
    }

    public function test_a_later_acceptance_failure_rolls_back_the_reserved_batch_and_assignment(): void
    {
        [$transfer, $supervisor, $staff] = $this->pending();
        DB::unprepared("CREATE TRIGGER reject_transfer_acceptance BEFORE UPDATE ON lto_records WHEN NEW.region = 'SOUTH LUZON' BEGIN SELECT RAISE(ABORT, 'Simulated transfer acceptance failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id]);
            $this->fail('Acceptance must roll back when the vehicle update fails.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Simulated transfer acceptance failure', $exception->getMessage());
        }
        $this->assertTrue($transfer->fresh()->isAwaitingApproval());
        $this->assertNull($transfer->fresh()->assigned_to);
        $this->assertSame('NCR', $transfer->vehicle->fresh()->region);
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_only_destination_supervisors_may_accept_and_can_select_themselves_explicitly(): void
    {
        [$transfer, $supervisor, $staff] = $this->pending();
        foreach ([$staff, $this->user(User::ROLE_DEALERS, 'SOUTH LUZON')] as $viewer) {
            $this->actingAs($viewer)->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])->assertForbidden();
        }
        $this->assertTrue($transfer->fresh()->isAwaitingApproval());
        $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.assignees', fn ($users) => $users->contains('id', $staff->id) && $users->contains('id', $supervisor->id));
        $this->post(route('transfers.accept', $transfer), ['assigned_to' => $supervisor->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame($supervisor->id, $transfer->fresh()->assigned_to);
    }

    public function test_review_pages_show_horizontal_fee_columns_and_require_staff_without_a_series_field(): void
    {
        [$transfer, $supervisor] = $this->pending();
        $this->actingAs($supervisor);
        foreach ([route('transfers.index', ['tab' => 'incoming']), route('transfers.show', $transfer)] as $url) {
            $response = $this->get($url)->assertOk();
            $document = new DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML($response->getContent());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $xpath = new DOMXPath($document);
            $tables = $xpath->query('//table[contains(concat(" ", normalize-space(@class), " "), " transfer-acceptance-fees-table ")]');
            $this->assertSame(1, $tables->length);
            $table = $tables->item(0);
            $this->assertSame('Automatic Fee Recalculation upon Acceptance (SOUTH LUZON Area Schedule)', trim($xpath->evaluate('string(./caption)', $table)));
            $this->assertSame(1, $xpath->query('./thead/tr', $table)->length);
            $this->assertSame(4, $xpath->query('./thead/tr/th[@scope="col"]', $table)->length);
            $this->assertSame(1, $xpath->query('./tbody/tr', $table)->length);
            $this->assertSame(4, $xpath->query('./tbody/tr/td', $table)->length);
            $rates = RfpRates::forArea('SOUTH LUZON');
            $total = (float) $rates['lto_fee'] + (float) $rates['pnp_fee'] + (float) $rates['misc_fee'];
            foreach (['lto_fee' => 'LTO Fee', 'pnp_fee' => 'PNP Fee', 'misc_fee' => 'Misc Fee', 'total' => 'Total Fee'] as $field => $label) {
                $this->assertSame(1, $xpath->query('./thead/tr/th[@scope="col" and normalize-space(.)="'.$label.'"]', $table)->length);
                $amount = $field === 'total' ? $total : (float) $rates[$field];
                $this->assertSame(html_entity_decode('&#8369;').number_format($amount, 2), trim($xpath->evaluate('string(./tbody/tr/td[@data-fee-field="'.$field.'"])', $table)));
            }
            $this->assertSame(1, $xpath->query('//select[@name="assigned_to" and @required]')->length);
            $this->assertSame(0, $xpath->query('//input[@name="request_series_code"]')->length);
            $response->assertDontSee('CONFIRM DESTINATION REQUEST SERIES CODE');
        }
        $detail = $this->get(route('transfers.show', $transfer))->assertOk();
        $this->assertStringContainsString('formnovalidate', $detail->getContent());
        $this->get(route('lto.show', $transfer->lto_record_id))->assertOk()
            ->assertSee('href="'.route('transfers.show', $transfer).'#transfer-review"', false)
            ->assertDontSee('action="'.route('transfers.accept', $transfer).'"', false);
    }

    private function pending(): array
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON');
        $staff = $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON');
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'ACCEPT-'.Str::uuid(), 'customer' => 'Transfer Customer', 'created_by' => $source->id,
            'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'SOUTH LUZON',
        ]);
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $source->id,
            'request_series_code' => 'Hon SL 11 001 26',
        ]);

        return [$transfer, $supervisor, $staff];
    }

    private function user(string $role, string $area, string $status = 'active'): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => $status]);
    }
}
