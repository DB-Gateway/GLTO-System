<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RejectedTransferRfpLockTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active',
        ]);
        $this->actingAs($this->source);
    }

    public static function rejectedSignals(): array
    {
        return ['status only' => [true, false], 'request only' => [false, true], 'both' => [true, true]];
    }

    #[DataProvider('rejectedSignals')]
    public function test_rejected_vehicle_transfers_block_direct_registration_drafts_and_composer_links(bool $status, bool $request): void
    {
        $record = $this->vehicle();
        $this->markRejected($record, $status, $request);

        $this->assertTrue($record->fresh()->isAwaitingTransfer());
        $this->assertFalse(app(LtoRequestWorkflow::class)->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $this->source)->whereKey($record->id)->exists());
        $this->get(route('lto.show', $record))->assertOk()->assertDontSee('Submit Registration RFP');
        $this->get(route('rfp.create', ['record_ids' => [$record->id]]))->assertOk()->assertViewHas('selectedRecordIds', []);
        $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']))->assertSessionHasErrors('record_ids');
        foreach (['rfp.store', 'rfp.draft.preview'] as $route) {
            $this->post(route($route), $this->payload($record))->assertSessionHasErrors('record_ids');
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    #[DataProvider('rejectedSignals')]
    public function test_rejected_vehicle_transfer_cannot_bypass_the_short_payment_lock_with_a_source_rfp(bool $status, bool $request): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $this->markRejected($record, $status, $request);

        $this->assertFalse($rfp->fresh()->canCreateShortPayment());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('Create Short RFP')->assertDontSee('Create Another Short RFP');
        $this->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'source_rfp' => $rfp->id]))->assertRedirect(route('rfp.show', $rfp));
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT))->assertSessionHasErrors('record_ids');
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])->assertSessionHasErrors('source_rfp_id');
        $this->post(route('rfp.draft.preview'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT))->assertSessionHasErrors('record_ids');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    #[DataProvider('rejectedSignals')]
    public function test_legacy_rejected_rfp_transfers_lock_all_linked_units_and_short_payment_routes(bool $status, bool $request): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $this->markRejected($rfp, $status, $request);

        $this->assertTrue($record->fresh()->isAwaitingTransfer());
        $this->assertTrue($rfp->fresh()->isAwaitingTransfer());
        $this->assertFalse($rfp->fresh()->canCreateShortPayment());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('Create Short RFP');
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT))->assertSessionHasErrors('record_ids');
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])->assertSessionHasErrors('source_rfp_id');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    public function test_a_rejected_unit_blocks_the_whole_selected_batch(): void
    {
        $rejected = $this->vehicle();
        $available = $this->vehicle();
        $this->markRejected($rejected);
        $payload = [...$this->payload($available), 'record_ids' => [$rejected->id, $available->id]];

        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors('record_ids');
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasErrors('record_ids');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertTrue(app(LtoRequestWorkflow::class)->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $this->source)->whereKey($available->id)->exists());
    }

    public function test_cancelling_a_rejected_transfer_unlocks_registration_without_discarding_the_rejection_reason(): void
    {
        $record = $this->vehicle();
        $transfer = $this->markRejected($record);
        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasErrors('record_ids');

        $this->post(route('transfers.cancel', $transfer), ['return_to' => 'transfer'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Please supply a signed endorsement.', $transfer->fresh()->response_notes);
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Submit Registration RFP')->assertDontSee('data-transfer-ongoing-notice', false);
        $this->post(route('rfp.store'), $this->payload($record->fresh()))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_requests', 1);
    }

    public function test_legacy_rejected_rfp_can_be_cancelled_to_restore_short_payment_submission(): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $transfer = $this->markRejected($rfp);

        $this->post(route('transfers.cancel', $transfer), ['return_to' => 'transfer'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse($rfp->fresh()->isAwaitingTransfer());
        $this->assertFalse($record->fresh()->isAwaitingTransfer());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Create Short RFP');
        $this->post(route('rfp.store'), $this->payload($record, LtoRequestWorkflow::SHORT_PAYMENT) + ['source_rfp_id' => $rfp->id])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_requests', 2);
    }

    public function test_lto_and_rfp_details_use_an_ongoing_notice_link_instead_of_a_top_right_rejection_badge(): void
    {
        $record = $this->vehicle();
        $rfp = $this->registration($record);
        $transfer = $this->markRejected($record);
        $url = route('transfers.show', $transfer).'#transfer-reason';

        foreach ([route('lto.show', $record), route('rfp.show', $rfp)] as $page) {
            $response = $this->get($page)->assertOk()->assertSee('This is an ongoing transfer.');
            $xpath = $this->xpath($response->getContent());
            $this->assertCount(1, $xpath->query('//*[@data-transfer-ongoing-notice]'));
            $this->assertCount(1, $xpath->query('//*[@data-transfer-ongoing-notice]//a[@href="'.$url.'"]'));
            $this->assertCount(0, $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," rfp-actions ")]//*[contains(@class,"badge") and normalize-space(.)="Transfer Rejected"]'));
        }
    }

    private function vehicle(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'TRANSFER CUSTOMER',
            'cs_no' => 'REJECTED-LOCK-'.(LtoRecord::count() + 1), 'branch' => 'NCR', 'region' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $this->source->id,
        ]);
    }

    private function registration(LtoRecord $record): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REJECTED-LOCK-'.(PaymentRequest::count() + 1),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'from_region' => 'NCR', 'brand' => 'HONDA',
            'status' => 'Processing', 'requested_by' => $this->source->id, 'total_amount' => 800,
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 800,
            'registration_verified_at' => now(), 'registration_verified_by' => $this->source->id,
        ]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $this->source->id,
            ]);
        }

        return $rfp;
    }

    private function markRejected(LtoRecord|PaymentRequest $target, bool $status = true, bool $request = true): ?AreaTransferRequest
    {
        if ($status) {
            $target->update(['transfer_status' => AreaTransferRequest::STATUS_REJECTED, 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU']);
        }

        return $request ? $target->transferRequests()->create([
            'from_area' => 'NCR', 'to_area' => 'CEBU', 'requested_by' => $this->source->id,
            'status' => AreaTransferRequest::STATUS_REJECTED, 'responded_at' => now(),
            'response_notes' => 'Please supply a signed endorsement.',
        ]) : null;
    }

    private function payload(LtoRecord $record, string $type = LtoRequestWorkflow::REGISTRATION): array
    {
        $payload = [
            'request_type' => $type, 'brand' => $record->brand, 'from_region' => $record->region,
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea($record->region)['payee'], 'record_ids' => [$record->id],
            'requested_date' => now('Asia/Manila')->toDateString(), 'request_series_code' => 'Hon NCR 11 099 26',
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
        ];
        if ($type === LtoRequestWorkflow::SHORT_PAYMENT) {
            $payload['short_payments'] = [[
                'item_name' => 'Fees & Penalties', 'item_description' => 'Additional fees', 'amount' => 500, 'lto_record_id' => $record->id,
            ]];
        }

        return $payload;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
