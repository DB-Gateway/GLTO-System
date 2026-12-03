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

class PendingTransferRfpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']));
    }

    public static function transferEntryPoints(): array
    {
        return ['transfers page' => ['transfers.index'], 'vehicle details' => ['lto.show']];
    }

    #[DataProvider('transferEntryPoints')]
    public function test_registration_action_stays_hidden_after_rejection_until_the_transfer_is_cancelled(string $entryPoint): void
    {
        $source = auth()->user();
        $record = $this->vehicle();
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Submit Registration RFP');

        $this->from(route($entryPoint, $entryPoint === 'lto.show' ? $record : []))->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
        ])->assertSessionHas('success');
        $this->get(route('lto.show', $record))->assertOk()->assertDontSee('Submit Registration RFP');
        $this->get(route('lto.index'))->assertOk()->assertDontSee('unified-row-dropdown', false);
        $this->get(route('rfp.create', ['record_ids' => [$record->id]]))->assertOk()
            ->assertViewHas('selectedRecordIds', []);
        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasErrors('record_ids');
        $this->assertDatabaseEmpty('payment_requests');

        $this->actingAs($this->supervisor('CEBU'))->post(route('transfers.reject', AreaTransferRequest::sole()))
            ->assertSessionHas('success');
        $this->actingAs($source)->get(route('lto.show', $record))->assertOk()->assertDontSee('Submit Registration RFP');
        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasErrors('record_ids');
        $this->post(route('transfers.cancel', AreaTransferRequest::sole()), ['return_to' => 'transfer'])->assertSessionHas('success');
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Submit Registration RFP');
    }

    public function test_registration_is_available_in_the_destination_after_acceptance(): void
    {
        $record = $this->vehicle();
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
        ])->assertSessionHas('success');
        $destination = $this->supervisor('CEBU');
        $this->actingAs($destination)->post(route('transfers.accept', AreaTransferRequest::sole()), ['assigned_to' => $destination->id])
            ->assertSessionHas('success');

        $this->get(route('lto.show', $record))->assertOk()->assertSee('Submit Registration RFP');
        $this->post(route('rfp.store'), $this->payload($record->fresh()))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_requests', 1);
    }

    public static function pendingSignals(): array
    {
        return ['status only' => [true, false], 'request only' => [false, true], 'both' => [true, true]];
    }

    #[DataProvider('pendingSignals')]
    public function test_pending_vehicle_transfers_hide_short_payment_actions_and_cannot_use_the_linked_rfp_bypass(bool $status, bool $request): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Create Short RFP');
        $this->markPending($record, $status, $request);

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('Create Short RFP')->assertDontSee('Create Another Short RFP');
        $this->get(route('lto.index'))->assertOk()->assertDontSee('unified-row-dropdown', false);
        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$record->id], 'source_rfp' => $rfp->id,
        ]))->assertOk()->assertViewHas('selectedRecordIds', [])
            ->assertViewHas('availableRecords', fn ($records) => $records->firstWhere('id', $record->id)?->rfp_selectable === false);
        foreach ([[], ['source_rfp_id' => $rfp->id]] as $source) {
            $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT) + $source)
                ->assertSessionHasErrors('record_ids');
        }
        $this->assertDatabaseCount('payment_requests', 1);
    }

    #[DataProvider('pendingSignals')]
    public function test_pending_rfp_transfers_hide_short_payment_actions_and_block_direct_submissions(bool $status, bool $request): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $this->markPending($rfp, $status, $request);

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('Create Short RFP')->assertDontSee('Create Another Short RFP');
        $this->assertFalse($rfp->fresh()->canCreateShortPayment());
        $this->assertFalse(app(LtoRequestWorkflow::class)->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, auth()->user())
            ->whereKey($record->id)->exists());
        $this->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'source_rfp' => $rfp->id]))
            ->assertRedirect(route('rfp.show', $rfp));
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])
            ->assertSessionHasErrors('source_rfp_id');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    public function test_short_payment_link_only_selects_units_without_a_pending_transfer(): void
    {
        $pending = $this->vehicle();
        $available = $this->vehicle();
        $rfp = $this->registration($pending);
        $this->attachRegistration($rfp, $available);
        $this->markPending($pending, true, true);

        $response = $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Create Short RFP');
        $response->assertSee('href="'.e(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'brand' => 'HONDA', 'region' => 'NCR',
            'record_ids' => [$available->id], 'source_rfp' => $rfp->id,
        ])).'"', false);
        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$pending->id, $available->id], 'source_rfp' => $rfp->id,
        ]))->assertOk()->assertViewHas('selectedRecordIds', [(string) $available->id]);
    }

    public function test_short_payment_stays_blocked_after_rejection_until_the_transfer_is_cancelled(): void
    {
        $source = auth()->user();
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $this->markPending($record, true, true);
        $this->actingAs($this->supervisor('CEBU'))->post(route('transfers.reject', AreaTransferRequest::sole()))
            ->assertSessionHas('success');

        $this->actingAs($source)->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('Create Short RFP');
        $this->post(route('rfp.store'), $this->payload($record->fresh(), LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])
            ->assertSessionHasErrors('source_rfp_id');
        $this->post(route('transfers.cancel', AreaTransferRequest::sole()), ['return_to' => 'transfer'])->assertSessionHas('success');
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Create Short RFP');
        $this->post(route('rfp.store'), $this->payload($record->fresh(), LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_requests', 2);
    }

    private function supervisor(string $region): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => $region, 'status' => 'active']);
    }

    private function vehicle(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'TRANSFER CUSTOMER',
            'cs_no' => 'PENDING-'.(LtoRecord::count() + 1), 'branch' => 'NCR', 'region' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => auth()->id(),
        ]);
    }

    private function registration(LtoRecord $record): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-PENDING-TRANSFER-'.(PaymentRequest::count() + 1),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'from_region' => 'NCR', 'brand' => 'HONDA',
            'status' => 'Processing', 'requested_by' => auth()->id(), 'total_amount' => 800,
        ]);
        $this->attachRegistration($rfp, $record);

        return $rfp;
    }

    private function attachRegistration(PaymentRequest $rfp, LtoRecord $record): void
    {
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 800,
            'registration_verified_at' => now(), 'registration_verified_by' => auth()->id(),
        ]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => auth()->id(),
            ]);
        }
    }

    private function markPending(LtoRecord|PaymentRequest $target, bool $status, bool $request): void
    {
        if ($status) {
            $target->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU']);
        }
        if ($request) {
            $target->transferRequests()->create([
                'from_area' => 'NCR', 'to_area' => 'CEBU', 'requested_by' => auth()->id(),
                'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            ]);
        }
    }

    private function payload(LtoRecord $record, string $type = LtoRequestWorkflow::REGISTRATION): array
    {
        $payload = [
            'request_type' => $type, 'brand' => $record->brand, 'from_region' => $record->region,
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea($record->region)['payee'], 'record_ids' => [$record->id],
        ];
        if ($type === LtoRequestWorkflow::SHORT_PAYMENT) {
            $payload['short_payments'] = [[
                'item_name' => 'Fees & Penalties', 'item_description' => 'Additional fees', 'amount' => 500,
                'lto_record_id' => $record->id,
            ]];
        }

        return $payload;
    }
}
