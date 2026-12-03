<?php

namespace Tests\Feature;

use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoRequestDraftTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_lto_toolbar_opens_request_columns_with_a_manually_entered_date(): void
    {
        $record = $this->record();

        $this->get(route('lto.index'))->assertOk()
            ->assertDontSee('+ Short payment RFP')->assertDontSee('+ New RFP')
            ->assertSee('data-vehicle-rfp-proceed', false)->assertDontSee('data-compose-request', false)
            ->assertSee('RFP Registration')->assertDontSee('Proceed to RFP');
        $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']))
            ->assertOk()->assertSee('data-request-composer', false)
            ->assertSee('value="HONDA MAKATI" readonly', false)
            ->assertSee('value="NCR" readonly', false)
            ->assertSee('id="composerRequestedDate" class="form-control" value=""', false)
            ->assertSee('name="request_series_code"', false)
            ->assertSee('name="to_department"', false)
            ->assertSee('name="from_department"', false)
            ->assertSee('name="check_pay_to"', false);

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_registration_rfp_form_starts_with_a_blank_payee(): void
    {
        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'region' => 'NCR',
        ]))->assertOk()
            ->assertSee('<option value="" selected>Choose payee</option>', false)
            ->assertDontSee('<option value="Others"', false)
            ->assertSee('name="from_department" id="fromDepartment"', false)
            ->assertSee('value="LTO NCR Department" readonly required', false);
    }

    public function test_table_details_are_previewed_without_reserving_numbers_and_can_be_edited_before_submission(): void
    {
        $record = $this->record();
        $payload = $this->payload($record, ['branch' => 'FORGED BRANCH']);
        $token = $this->stage($payload);

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['branch'] === 'HONDA MAKATI'
                && $draft['requested_date'] === '2026-10-21'
                && $draft['request_series_code'] === 'Hon NCR 10 099 26'
                && $draft['to_department'] === 'Accounts Payable')
            ->assertViewHas('selectedRecordIds', [(string) $record->id])
            ->assertSee('data-rfp-mode="preview"', false)->assertSee('Edit details')
            ->assertSee('HONDA MAKATI')->assertSee('Accounts Payable')->assertSee('HON NCR 10 099 26');
        $this->assertDatabaseEmpty('payment_request_sequences');

        $this->post(route('rfp.store'), [...$payload,
            'draft_token' => $token, 'request_series_code' => 'hon ncr 10 105 26', 'to_department' => 'Treasury Department',
        ])->assertSessionHasNoErrors()->assertSessionMissing('lto_request_drafts.'.$token)
            ->assertRedirect(route('rfp.show', PaymentRequest::sole()));

        $rfp = PaymentRequest::sole();
        $this->assertSame('Hon NCR 10 105 26', $rfp->request_series_code);
        $this->assertSame('2026-10-21', $rfp->requested_date->format('Y-m-d'));
        $this->assertSame('HONDA MAKATI', $rfp->rate_snapshot['branch']);
        $this->assertSame('Treasury Department', $rfp->rate_snapshot['to_department']);
        $this->assertSame('LTO NCR Department', $rfp->rate_snapshot['from_department']);
        $this->assertSame($this->staff->id, $rfp->requested_by);
        $this->assertSame([$record->id], $rfp->items->pluck('lto_record_id')->all());
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:NCR:2026-10', 'value' => 105]);

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])->assertSessionHasErrors('draft_token');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    #[DataProvider('invalidDetails')]
    public function test_invalid_table_details_are_rejected_without_staging_or_reserving_numbers(array $overrides, string $field): void
    {
        $this->post(route('rfp.draft.preview'), $this->payload($this->record(), $overrides))
            ->assertSessionHasErrors($field)->assertSessionMissing('lto_request_drafts');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function invalidDetails(): array
    {
        return [
            'manual date required' => [['requested_date' => ''], 'requested_date'],
            'invalid date' => [['requested_date' => '2026-02-30'], 'requested_date'],
            'date changes series scope' => [['requested_date' => '2026-11-01'], 'request_series_code'],
            'malformed series' => [['request_series_code' => 'MANUAL SERIES'], 'request_series_code'],
            'zero series' => [['request_series_code' => 'Hon NCR 10 000 26'], 'request_series_code'],
            'destination required' => [['to_department' => ''], 'to_department'],
            'from dropdown enforced' => [['from_department' => 'Unknown Department'], 'from_department'],
            'from department matches account' => [['from_department' => 'LTO SOUTH LUZON Department'], 'from_department'],
            'payee dropdown enforced' => [['check_pay_to' => 'Unknown Payee'], 'check_pay_to'],
            'other payee requires name' => [['check_pay_to' => 'Others', 'liaison_officer_other' => ''], 'liaison_officer_other'],
        ];
    }

    public function test_selected_unit_area_cannot_be_forged_even_with_a_matching_series(): void
    {
        $this->post(route('rfp.draft.preview'), $this->payload($this->record(), [
            'from_region' => 'SOUTH LUZON', 'request_series_code' => 'Hon SL 10 099 26',
        ]))->assertSessionHasErrors('from_region')->assertSessionMissing('lto_request_drafts');

        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_composer_rejects_a_payee_that_is_not_available_for_the_selected_from_area(): void
    {
        FeePayee::create(['area' => 'NCR', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'NCR ONLY PAYEE']);
        FeePayee::create(['area' => 'SOUTH LUZON', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'SOUTH ONLY PAYEE']);
        $record = $this->record(['created_by' => $this->staff->id]);
        $payload = $this->payload($record, [
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => 'NCR ONLY PAYEE',
        ]);

        $this->post(route('rfp.draft.preview'), [...$payload, 'check_pay_to' => 'SOUTH ONLY PAYEE'])
            ->assertSessionHasErrors('check_pay_to')->assertSessionMissing('lto_request_drafts');

        $token = $this->stage($payload);
        $this->post(route('rfp.store'), [
            ...$payload, 'draft_token' => $token, 'check_pay_to' => 'SOUTH ONLY PAYEE',
        ])->assertSessionHasErrors('check_pay_to');
    }

    public function test_invisible_units_cannot_be_used_for_a_request_draft(): void
    {
        $hidden = $this->record(['region' => 'SOUTH LUZON', 'branch' => 'HONDA ALABANG']);

        $this->post(route('rfp.draft.preview'), $this->payload($hidden, [
            'request_series_code' => 'Hon SL 10 099 26',
        ]))->assertNotFound()->assertSessionMissing('lto_request_drafts');
        $this->get(route('lto.index', ['compose_record' => $hidden->id, 'compose_type' => 'registration']))->assertNotFound();

        $this->assertDatabaseEmpty('payment_requests');
    }

    #[DataProvider('nonStaffRoles')]
    public function test_other_roles_cannot_stage_request_details(string $role): void
    {
        $record = $this->record();
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']));

        $this->post(route('rfp.draft.preview'), $this->payload($record))->assertForbidden();
        $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']))->assertForbidden();
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function nonStaffRoles(): array
    {
        return [
            'supervisor' => [User::ROLE_LTO_SUPERVISOR],
            'dealer' => [User::ROLE_DEALERS], 'IT administrator' => [User::ROLE_IT_ADMIN],
        ];
    }

    public function test_another_user_cannot_view_or_submit_a_draft_from_the_same_session(): void
    {
        $payload = $this->payload($this->record());
        $token = $this->stage($payload);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']));

        $this->get(route('rfp.create', ['draft' => $token]))
            ->assertRedirect(route('lto.index'))->assertSessionHasErrors('draft_token');
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])->assertSessionHasErrors('draft_token');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_expired_previews_cannot_be_viewed_or_submitted(): void
    {
        $payload = $this->payload($this->record());
        $token = $this->stage($payload);
        $this->travel(31)->minutes();

        $this->get(route('rfp.create', ['draft' => $token]))
            ->assertRedirect(route('lto.index'))->assertSessionHasErrors('draft_token');
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])->assertSessionHasErrors('draft_token');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_unit_eligibility_is_checked_again_when_a_preview_is_submitted(): void
    {
        $record = $this->record();
        $payload = $this->payload($record);
        $token = $this->stage($payload);
        $record->update(['status' => 'Closed']);

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])
            ->assertSessionHasErrors('record_ids')->assertSessionHas('lto_request_drafts.'.$token);

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('Closed', $record->fresh()->status);
    }

    public function test_a_series_claimed_after_preview_is_rejected_at_submission_without_overwriting_it(): void
    {
        $record = $this->record();
        $payload = $this->payload($record);
        $token = $this->stage($payload);
        PaymentRequest::create(['rfp_number' => 'RFP-TAKEN', 'request_series_code' => 'HON NCR 10 099 26']);

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])
            ->assertSessionHasErrors('request_series_code')->assertSessionHas('lto_request_drafts.'.$token);

        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('Encoded', $record->fresh()->status);
    }

    public function test_short_payment_draft_keeps_the_confirmed_registration_source(): void
    {
        $record = $this->record();
        $source = PaymentRequest::create([
            'rfp_number' => 'RFP-CONFIRMED-REGISTRATION', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'status' => 'Closed', 'requested_by' => $this->staff->id,
        ]);
        $item = $source->items()->create(['lto_record_id' => $record->id, 'amount' => 800]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => $this->staff->id,
            ]);
        }
        $payload = $this->payload($record, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'short_payments' => [['item_name' => 'Plate Ending', 'plate_number' => 'ABC 1234', 'amount' => 5000,
                'lto_record_id' => $record->id]],
        ]);
        $token = $this->stage($payload);

        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('sourceRfp', fn ($rfp) => $rfp->id === $source->id)
            ->assertViewHas('selectedRecordIds', [(string) $record->id])
            ->assertSee('RFP Short payment')->assertSee('RFP-CONFIRMED-REGISTRATION');
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('payment_request_sequences');

        $this->post(route('rfp.store'), [...$payload,
            'draft_token' => $token, 'source_rfp_id' => $source->id,
            'short_payments' => [['item_name' => 'Plate Ending', 'plate_number' => 'ABC 1234', 'item_description' => 'Plate ending fee', 'amount' => 5000,
                'lto_record_id' => $record->id]],
        ])->assertSessionHasNoErrors()->assertSessionMissing('lto_request_drafts.'.$token);

        $shortPayment = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame($source->id, $shortPayment->source_rfp_id);
        $this->assertSame('HONDA MAKATI', $shortPayment->rate_snapshot['branch']);
        $this->assertSame('Hon NCR 10 099 26', $shortPayment->request_series_code);
        $this->assertSame('5000.00', $shortPayment->total_amount);
        $this->assertSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $record->fresh()->status);
    }

    public function test_closed_import_with_or_cr_can_create_short_payment_without_registration_request(): void
    {
        $record = $this->record([
            'created_by' => $this->staff->id,
            'status' => 'Closed', 'yana_status' => 'Closed',
            'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 1024,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        $this->get(route('lto.index'))->assertOk()
            ->assertSee('RFP Short payment for vehicle '.$record->cs_no)
            ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_short_payment_selectable === true
                && $rows->firstWhere('id', $record->id)?->rfp_selectable === false);
        $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'short_payment']))
            ->assertOk()->assertSee('data-request-composer', false);
        $this->assertTrue($record->hasConfirmedRegistrationDocuments());

        $payload = $this->payload($record, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'short_payments' => [['item_name' => 'MVUC Fees', 'item_description' => 'Additional registration fees',
                'amount' => '1250.50', 'lto_record_id' => $record->id]],
        ]);
        $token = $this->stage($payload);
        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('sourceRfp', null)
            ->assertViewHas('selectedRecordIds', [(string) $record->id])
            ->assertSee('Confirmed');
        $this->assertDatabaseEmpty('payment_requests');

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])
            ->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame(LtoRequestWorkflow::SHORT_PAYMENT, $rfp->request_type);
        $this->assertNull($rfp->source_rfp_id);
        $this->assertSame('1250.50', $rfp->total_amount);
        $this->assertSame($record->id, $rfp->items()->sole()->lto_record_id);
        $this->assertSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $record->fresh()->status);
        $this->assertSame('Closed', $record->fresh()->yana_status);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->get(route('rfp.show', $rfp))->assertOk();

        // Resetting the vehicle's status must not bypass the active request.
        $record->refresh()->update(['status' => 'Closed', 'short_payment_status' => 'None']);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasErrors('record_ids');
        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors('record_ids');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    #[DataProvider('incompleteImportedDocuments')]
    public function test_closed_import_requires_both_or_and_cr_for_short_payment(array $types): void
    {
        $record = $this->record([
            'created_by' => $this->staff->id,
            'status' => 'Closed', 'yana_status' => 'Closed',
            'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ]);
        foreach ($types as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 1024,
                'uploaded_by' => $this->staff->id,
            ]);
        }
        $payload = $this->payload($record, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'short_payments' => [['item_name' => 'MVUC Fees', 'item_description' => 'Additional fees',
                'amount' => 500, 'lto_record_id' => $record->id]],
        ]);

        $this->get(route('lto.index'))->assertOk()
            ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_short_payment_selectable === false);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasErrors('record_ids');
        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors('record_ids');
        $this->assertFalse($record->hasConfirmedRegistrationDocuments());
        $this->assertDatabaseEmpty('payment_requests');
    }

    public static function incompleteImportedDocuments(): array
    {
        return ['no documents' => [[]], 'OR only' => [['official_receipt']], 'CR only' => [['certificate_of_registration']]];
    }

    private function stage(array $payload): string
    {
        $response = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $token = $query['draft'] ?? '';
        $this->assertTrue(Str::isUuid($token));
        $response->assertRedirect(route('rfp.create', ['draft' => $token]));

        return $token;
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Draft Customer', 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
        ], $overrides));
    }

    private function payload(LtoRecord $record, array $overrides = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => [$record->id],
            'branch' => $record->branch, 'from_region' => $record->region, 'brand' => $record->brand,
            'payment_mode' => 'Check', 'requested_date' => '2026-10-21', 'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Accounts Payable', 'from_department' => 'LTO NCR Department',
            'check_pay_to' => RfpRates::ltoPayeeFor('NCR'),
        ], $overrides);
    }
}
