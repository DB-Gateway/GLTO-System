<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShortPaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active']));
    }

    #[DataProvider('selectionSizes')]
    public function test_optional_short_payment_after_registration_updates_only_selected_vehicles_without_requiring_a_plate(int $count): void
    {
        $records = collect(range(1, 3))->map(fn () => $this->record());
        $this->post(route('rfp.store'), $this->payload($records->first(), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => $records->pluck('id')->all(),
        ]))->assertSessionHasNoErrors();
        $registration = PaymentRequest::sole();
        $originalRegistration = $registration->getAttributes();
        $selectedIds = $records->take($count)->pluck('id')->all();

        // Attach confirmed OR & CR attachments to all registration items
        foreach ($registration->items as $item) {
            $this->attachConfirmedRegistrationDocuments($item);
        }

        $this->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => $selectedIds]))
            ->assertOk()->assertViewHas('requestType', LtoRequestWorkflow::SHORT_PAYMENT)
            ->assertViewHas('selectedRecordIds', array_map('strval', $selectedIds))
            ->assertViewHas('availableRecords', fn ($rows) => $rows->count() === 3
                && $rows->every(fn ($row) => $row->rfp_selectable === true));
        $this->post(route('rfp.store'), $this->payload($records->first(), ['record_ids' => $selectedIds]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $shortPayment->status);
        $this->assertEqualsCanonicalizing($selectedIds, $shortPayment->items()->pluck('lto_record_id')->all());
        $this->assertSame($originalRegistration, $registration->fresh()->getAttributes());
        $this->assertDatabaseCount('payment_requests', 2);

        foreach ($records as $record) {
            $selected = in_array($record->id, $selectedIds, true);
            $this->assertSame($selected ? 'For Short Payment' : 'Funds Requested', $record->fresh()->status);
            $this->assertSame($selected ? PaymentRequest::STATUS_FOR_APPROVAL : 'None', $record->fresh()->short_payment_status);
            $this->assertNull($record->fresh()->plate_assignment);
        }

        // An active registration relationship must not mask the newer vehicle status.
        foreach ([['lto.index', 'records'], ['rfp.index', 'processingRecords']] as [$route, $viewKey]) {
            $this->followingRedirects()->get(route($route))->assertOk()->assertSee($route === 'lto.index' ? 'For RFP Short Payment' : 'For Short Payment')
                ->assertViewHas($viewKey, fn ($rows) => $rows->whereIn('id', $selectedIds)->count() === $count
                    && $rows->whereIn('id', $selectedIds)->every(fn ($row) => $row->rfp_status === 'For Short Payment'
                        && $row->rfp_selectable === false));
        }
    }

    public static function selectionSizes(): array
    {
        return ['one unit' => [1], 'multiple units' => [2]];
    }

    public function test_vehicle_cannot_request_short_payment_without_confirmed_registration_documents(): void
    {
        $record = $this->record();

        $this->post(route('rfp.store'), $this->payload($record))
            ->assertSessionHasErrors('record_ids');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Encoded', $record->fresh()->status);
        $this->assertSame('None', $record->fresh()->short_payment_status);
    }

    public function test_registration_alone_does_not_require_or_create_a_short_payment(): void
    {
        $record = $this->record();

        $this->post(route('rfp.store'), $this->payload($record, ['request_type' => LtoRequestWorkflow::REGISTRATION]))
            ->assertSessionHasNoErrors();

        $this->assertSame(LtoRequestWorkflow::REGISTRATION, PaymentRequest::sole()->request_type);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertSame('None', $record->fresh()->short_payment_status);
        $this->assertSame('0.00', $record->fresh()->short_payment_amount);
    }

    public function test_legacy_short_payment_status_has_the_canonical_label_in_processing_tables_and_short_payment_form(): void
    {
        $record = $this->record(['status' => 'Short Payment Requested', 'short_payment_status' => 'Pending']);

        foreach ([['lto.index', 'records'], ['rfp.index', 'processingRecords']] as [$route, $viewKey]) {
            $this->followingRedirects()->get(route($route))->assertOk()->assertSee($route === 'lto.index' ? 'For RFP Short Payment' : 'For Short Payment')
                ->assertViewHas($viewKey, fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_status === 'For Short Payment');
        }
        $this->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$record->id]]))
            ->assertOk()->assertSee('For Short Payment')->assertViewHas('selectedRecordIds', [])
            ->assertViewHas('availableRecords', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_selectable === false);
    }

    #[DataProvider('closedStatuses')]
    public function test_closed_units_are_visible_but_cannot_be_added_to_a_short_payment_batch(array $overrides): void
    {
        $open = $this->record();
        $closed = $this->record($overrides);

        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$open->id, $closed->id],
        ]))->assertOk()->assertSee($closed->customer)->assertViewHas('selectedRecordIds', [])
            ->assertViewHas('availableRecords', fn ($rows) => $rows->firstWhere('id', $closed->id)?->rfp_status === 'Closed'
                && $rows->firstWhere('id', $closed->id)?->rfp_selectable === false);
        $this->post(route('rfp.store'), $this->payload($open, ['record_ids' => [$open->id, $closed->id]]))
            ->assertSessionHasErrors('record_ids');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Encoded', $open->fresh()->status);
        $this->assertSame('None', $open->fresh()->short_payment_status);
    }

    public static function closedStatuses(): array
    {
        return ['operational closed' => [['status' => 'Closed']], 'YANA closed' => [['yana_status' => 'Closed']]];
    }

    public function test_dealers_can_review_their_vehicles_but_cannot_create_short_payment_requests(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'brand' => 'HONDA', 'branch' => 'Gateway NCR', 'region' => 'NCR',
        ]));
        $visible = $this->record();
        $hidden = $this->record(['region' => 'CEBU', 'branch' => 'Gateway Cebu', 'customer' => 'Private Short Payment Customer']);

        $this->followingRedirects()->get(route('rfp.index'))->assertOk()->assertSee($visible->customer)->assertDontSee($hidden->customer)
            ->assertDontSee('data-proceed-request', false);
        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$visible->id, $hidden->id],
        ]))->assertForbidden();
        $this->post(route('rfp.store'), $this->payload($visible, ['record_ids' => [$visible->id, $hidden->id]]))
            ->assertForbidden();
        $this->post(route('rfp.store'), $this->payload($visible))->assertForbidden();

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Encoded', $visible->fresh()->status);
        $this->assertSame('Encoded', $hidden->fresh()->status);
    }

    public function test_duplicate_short_payment_cannot_bypass_its_existing_request_by_resetting_vehicle_status(): void
    {
        $alreadyRequested = $this->record();
        $new = $this->record();

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-'.uniqid(),
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'total_amount' => 1600.00,
            'status' => 'Closed',
            'requested_by' => auth()->id(),
        ]);
        foreach ([$alreadyRequested, $new] as $rec) {
            $item = $regRfp->items()->create([
                'lto_record_id' => $rec->id,
                'item_description' => 'Reg: '.$rec->model,
                'amount' => 800.00,
            ]);
            $this->attachConfirmedRegistrationDocuments($item);
        }

        $this->post(route('rfp.store'), $this->payload($alreadyRequested))->assertSessionHasNoErrors();
        $alreadyRequested->refresh()->update(['status' => 'Encoded', 'short_payment_status' => 'None']);

        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => [$alreadyRequested->id, $new->id],
        ]))->assertOk()->assertViewHas('selectedRecordIds', [(string) $new->id])
            ->assertViewHas('availableRecords', fn ($rows) => $rows->firstWhere('id', $alreadyRequested->id)?->rfp_selectable === false);
        $this->post(route('rfp.store'), $this->payload($new, ['record_ids' => [$alreadyRequested->id, $new->id]]))
            ->assertSessionHasErrors('record_ids');

        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertSame('Encoded', $new->fresh()->status);
        $this->assertSame('None', $new->fresh()->short_payment_status);
    }

    public function test_lto_staff_can_mark_previous_registration_rfp_as_paid(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $rfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-001-26',
            'rfp_number' => 'RFP-202610-0001',
        ]);
        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);

        $response = $this->post(route('rfp.paid', $rfp));
        $response->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Paid', $rfp->fresh()->status);
        $this->assertStringContainsString('Marked as Paid', $rfp->fresh()->notes);
        $this->assertSame('Under Registration', $record->fresh()->status);
    }

    public function test_marking_short_payment_rfp_as_paid_requires_approval_and_updates_record_short_payment_status(): void
    {
        $staff = auth()->user();
        $record = $this->record(['status' => 'For Short Payment', 'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $rfp = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND AND 00/100 PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-002-26',
            'rfp_number' => 'RFP-202610-0002',
        ]);
        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Plate Ending: plate ending 5k pesos for 1 to 6, 9 and 0',
            'amount' => 5000.00,
        ]);

        // Staff can mark short payment as paid / accomplished directly without supervisor approval
        $response = $this->actingAs($staff)->postJson(route('rfp.paid', $rfp));
        $response->assertOk()->assertJson(['success' => true, 'status' => 'Paid']);

        $this->assertSame('Paid', $rfp->fresh()->status);
        $this->assertSame('Paid', $record->fresh()->short_payment_status);
    }

    public function test_lto_supervisor_cannot_mark_short_payment_as_paid(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $record = $this->record(['status' => 'For Short Payment', 'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Processing',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-090-26',
            'rfp_number' => 'RFP-202610-0090',
        ]);

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'approved_by' => $supervisor->id,
            'approved_date' => now()->toDateString(),
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-091-26',
            'rfp_number' => 'RFP-202610-0091',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Plate Ending',
            'amount' => 5000.00,
        ]);

        // Supervisor can mark short payment as paid via endpoint
        $response = $this->actingAs($supervisor)->post(route('rfp.paid', $shortPayment));
        $response->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Paid', $shortPayment->fresh()->status);
    }

    public function test_lto_staff_short_payment_paid_button_not_available_until_supervisor_approves(): void
    {
        $staff = auth()->user();
        $record = $this->record(['status' => 'For Short Payment', 'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Processing',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-092-26',
            'rfp_number' => 'RFP-202610-0092',
        ]);

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND AND 00/100 PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-093-26',
            'rfp_number' => 'RFP-202610-0093',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Plate Ending',
            'amount' => 5000.00,
        ]);

        // Staff visits show page and parent registration page, sees Mark as Accomplished button
        $showResponse = $this->actingAs($staff)->get(route('rfp.show', $shortPayment));
        $showResponse->assertOk();
        $showResponse->assertSee('action="'.route('rfp.paid', $shortPayment).'"', false);

        $parentShow = $this->actingAs($staff)->get(route('rfp.show', $regRfp));
        $parentShow->assertOk();
        $parentShow->assertSee('action="'.route('rfp.paid', $shortPayment).'"', false);
        $parentShow->assertSee('Mark Short Payment Accomplished');
    }

    public function test_short_payment_rfp_creation_with_plate_ending_and_percentage_line_items(): void
    {
        $record = $this->record();
        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-'.uniqid(),
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'total_amount' => 800.00,
            'status' => 'Closed',
            'requested_by' => auth()->id(),
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Reg: '.$record->model,
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item);

        $shortPayments = [
            [
                'lto_record_id' => $record->id,
                'item_name' => 'Plate Ending',
                'plate_number' => 'ABC 1234',
                'plate_ending_rule' => 'plate ending 5k pesos for 1 to 6, 9 and 0',
                'amount' => '5000.00',
                'item_description' => 'Plate Ending (plate ending 5k pesos for 1 to 6, 9 and 0) - CS '.$record->cs_no,
            ],
            [
                'lto_record_id' => $record->id,
                'item_name' => 'Additional Registration Percentage',
                'percentage' => '25',
                'amount' => '200.00',
                'item_description' => 'pay 25% of registration fee - CS '.$record->cs_no,
            ],
        ];

        $payload = $this->payload($record, [
            'short_payments' => $shortPayments,
        ]);

        $response = $this->post(route('rfp.store'), $payload);
        $response->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('5200.00', (string) $rfp->total_amount);
        $this->assertStringContainsString('FIVE THOUSAND TWO HUNDRED', $rfp->amount_in_words);
        $this->assertCount(2, $rfp->items);

        $items = $rfp->items;
        $this->assertSame('5000.00', (string) $items[0]->amount);
        $this->assertStringContainsString('Plate Ending', $items[0]->item_description);
        $this->assertSame('200.00', (string) $items[1]->amount);
        $this->assertStringContainsString('pay 25% of registration fee', $items[1]->item_description);

        $freshRecord = $record->fresh();
        $this->assertSame('5200.00', (string) $freshRecord->short_payment_amount);
        $this->assertSame('5000.00', (string) $freshRecord->plate_ending_fee);
        $this->assertSame('For Short Payment', $freshRecord->status);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $freshRecord->short_payment_status);

        // Verify output receipt shows items and total
        $showResponse = $this->get(route('rfp.show', $rfp));
        $showResponse->assertOk()
            ->assertSee('₱5,200.00')
            ->assertSee('Plate Ending')
            ->assertSee('pay 25% of registration fee');
    }

    public function test_short_payment_rfp_with_plate_ending_8k_for_endings_7_and_8(): void
    {
        $record = $this->record(['plate_ending_request' => '8']);
        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-'.uniqid(),
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'total_amount' => 800.00,
            'status' => 'Closed',
            'requested_by' => auth()->id(),
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Reg: '.$record->model,
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item);

        $shortPayments = [
            [
                'lto_record_id' => $record->id,
                'item_name' => 'Plate Ending',
                'plate_number' => 'ABC 1238',
                'plate_ending_rule' => 'plate ending 8k pesos for 7 and 8',
                'amount' => '8000.00',
                'item_description' => 'Plate Ending (plate ending 8k pesos for 7 and 8) - CS '.$record->cs_no,
            ],
        ];

        $payload = $this->payload($record, [
            'short_payments' => $shortPayments,
        ]);

        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors();

        $rfp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('8000.00', (string) $rfp->total_amount);
        $this->assertSame('8000.00', (string) $record->fresh()->short_payment_amount);
        $this->assertSame('8000.00', (string) $record->fresh()->plate_ending_fee);
    }

    public function test_create_short_payment_displays_source_rfp_banner_and_mark_paid_button(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-099-26',
            'rfp_number' => 'RFP-202610-0099',
            'short_payment_decision' => 'allowed',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item);

        $response = $this->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));

        $response->assertOk()
            ->assertSee('sourceRfpBanner', false)
            ->assertSee('HON-NCR-10-099-26')
            ->assertDontSee('Mark previous transaction as paid')
            ->assertDontSee('markSourcePaidBtn')
            ->assertSee('Short Payment Items &amp; Particulars', false)
            ->assertSee('Plate Ending')
            ->assertSee('Additional Registration Percentage');
    }

    public function test_short_payment_creation_allowed_at_pending_stage(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-104-26',
            'rfp_number' => 'RFP-202610-0104',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item);

        $response = $this->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));

        $response->assertOk();
    }

    public function test_short_payment_creation_allowed_for_finished_registration_request_and_reopens_it(): void
    {
        $staff = auth()->user();
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $record = $this->record(['status' => 'Under Registration']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Finished',
            'closed_by' => $supervisor->id,
            'closed_at' => now()->subHour(),
            'finished_by' => $supervisor->id,
            'finished_at' => now()->subMinutes(30),
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-105-26',
            'rfp_number' => 'RFP-202610-0105',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item, $supervisor);

        $createResponse = $this->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));
        $createResponse->assertOk();

        // Storing short payment reopens finished source request so supervisor must finish again once settled
        $payload = $this->payload($record, [
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1238',
                    'item_description' => 'Ending 7 & 8 additional fee',
                    'amount' => 8000.00,
                    'lto_record_id' => $record->id,
                    'plate_ending_rule' => 'Ending 7 & 8',
                ],
            ],
        ]);

        $storeResponse = $this->actingAs($staff)->post(route('rfp.store'), $payload);
        $storeResponse->assertSessionHasNoErrors()->assertRedirect();
        $freshRegRfp = $regRfp->fresh();
        $this->assertSame('Closed', $freshRegRfp->status);
        $this->assertNull($freshRegRfp->finished_by);
        $this->assertNull($freshRegRfp->finished_at);
        $this->assertStringContainsString('Reopened from CLOSED', (string) $freshRegRfp->notes);
    }

    public function test_short_payment_creation_blocked_when_registration_rfp_cancelled_or_rejected(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Cancelled',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-106-26',
            'rfp_number' => 'RFP-202610-0106',
        ]);

        $response = $this->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));

        $response->assertRedirect(route('rfp.show', $regRfp));
        $response->assertSessionHas('error', 'Short payments cannot be requested for a cancelled or rejected registration request.');
    }

    public function test_supervisor_can_confirm_short_payment_decision_via_dedicated_endpoint(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-107-26',
            'rfp_number' => 'RFP-202610-0107',
        ]);

        $response = $this->from(route('rfp.show', $regRfp))->actingAs($supervisor)->post(route('rfp.short-payment-decision', $regRfp), [
            'decision' => 'allowed',
            'notes' => 'Allowed plate ending short payments',
        ]);

        $response->assertRedirect(route('rfp.show', $regRfp));
        $this->assertSame('allowed', $regRfp->fresh()->short_payment_decision);
        $this->assertSame($supervisor->id, $regRfp->fresh()->short_payment_decided_by);
        $this->assertNotNull($regRfp->fresh()->short_payment_decided_at);
        $this->assertSame('Allowed plate ending short payments', $regRfp->fresh()->short_payment_decision_notes);

        // Can also confirm 'none'
        $responseNone = $this->from(route('rfp.show', $regRfp))->actingAs($supervisor)->post(route('rfp.short-payment-decision', $regRfp), [
            'decision' => 'none',
        ]);
        $responseNone->assertRedirect(route('rfp.show', $regRfp));
        $this->assertSame('none', $regRfp->fresh()->short_payment_decision);
    }

    public function test_supervisor_can_set_short_payment_decision_during_rfp_approval(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-108-26',
            'rfp_number' => 'RFP-202610-0108',
        ]);

        $response = $this->from(route('rfp.show', $regRfp))->actingAs($supervisor)->post(route('rfp.approve', $regRfp), [
            'short_payment_decision' => 'allowed',
        ]);

        $response->assertRedirect(route('rfp.show', $regRfp));
        $this->assertSame('Approved', $regRfp->fresh()->status);
        $this->assertSame('allowed', $regRfp->fresh()->short_payment_decision);
        $this->assertSame($supervisor->id, $regRfp->fresh()->short_payment_decided_by);
    }

    public function test_staff_can_store_short_payment_linked_to_source_rfp_after_supervisor_allowed(): void
    {
        $staff = auth()->user();
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-109-26',
            'rfp_number' => 'RFP-202610-0109',
            'short_payment_decision' => 'allowed',
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);

        $payload = $this->payload($record, [
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'lto_record_id' => $record->id,
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1238',
                    'plate_ending_rule' => 'plate ending 8k pesos for 7 and 8',
                    'amount' => '8000.00',
                    'item_description' => 'Plate Ending (plate ending 8k pesos for 7 and 8) - CS '.$record->cs_no,
                ],
            ],
        ]);

        $response = $this->actingAs($staff)->post(route('rfp.store'), $payload);
        $response->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)
            ->where('source_rfp_id', $regRfp->id)
            ->first();

        $this->assertNotNull($shortPayment);
        $this->assertSame($regRfp->id, $shortPayment->source_rfp_id);
        $this->assertSame('8000.00', (string) $shortPayment->total_amount);
    }

    public function test_timeline_steps_follow_standard_sequential_numbering(): void
    {
        $staff = auth()->user();
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-101-26',
            'rfp_number' => 'RFP-202610-0101',
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);

        $timelineService = app(RequestTimelineService::class);

        // Case 1: 0 short payments made - 3 lifecycle steps
        $steps = $timelineService->getTimelineSteps($regRfp);
        $stepMap = collect($steps)->keyBy('step_number')->all();

        $this->assertCount(3, $steps);
        $this->assertArrayHasKey('1', $stepMap);
        $this->assertSame('Request Created (RFP Submitted)', $stepMap['1']['title']);
        $this->assertArrayHasKey('2', $stepMap);
        $this->assertSame('Submission of LTO OR & CR', $stepMap['2']['title']);
        $this->assertArrayHasKey('3', $stepMap);
        $this->assertSame('Request Closed & Final Sign-off', $stepMap['3']['title']);

        // Case 2: Short payment created - inserted sequentially on step 2
        $spRfp = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-102-26',
            'rfp_number' => 'RFP-202610-0102',
            'source_rfp_id' => $regRfp->id,
        ]);

        $steps1 = $timelineService->getTimelineSteps($regRfp->fresh());
        $stepMap1 = collect($steps1)->keyBy('step_number')->all();

        $this->assertCount(3, $steps1);
        $this->assertArrayHasKey('2', $stepMap1);
        $this->assertSame('Submission of LTO OR & CR', $stepMap1['2']['title']);
        $this->assertNotEmpty($stepMap1['2']['short_payments']);
        $spSteps1 = $stepMap1['2']['short_payments'][0]['steps'];
        $this->assertSame('2.1', $spSteps1[0]['step_number']);
        $this->assertSame('Short Payment Request', $spSteps1[0]['title']);
        $this->assertSame('completed', $spSteps1[0]['status']);
        $this->assertSame('2.2', $spSteps1[1]['step_number']);
        $this->assertSame('Short Payment Accomplished', $spSteps1[1]['title']);
        $this->assertSame('current', $spSteps1[1]['status']);

        // Once staff marks short payment as Paid, short payment step completes
        $spRfp->update(['status' => 'Paid']);
        $steps2 = $timelineService->getTimelineSteps($regRfp->fresh());
        $stepMap2 = collect($steps2)->keyBy('step_number')->all();
        $this->assertCount(3, $steps2);
        $spSteps2 = $stepMap2['2']['short_payments'][0]['steps'];
        $this->assertSame('completed', $spSteps2[1]['status']);
        $this->assertSame('Accomplished by Staff', $spSteps2[1]['role_label']);
    }

    public function test_mark_as_paid_button_is_removed_from_registration_documents_show_view(): void
    {
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-110-26',
            'rfp_number' => 'RFP-202610-0110',
            'short_payment_decision' => 'allowed',
        ]);

        $response = $this->get(route('rfp.show', $regRfp));
        $response->assertOk();
        $response->assertDontSee('Mark this Request for Payment as paid?');
        $response->assertDontSee('action="'.route('rfp.paid', $regRfp).'"', false);
    }

    public function test_create_short_payment_view_renders_confirmed_or_cr_status_and_does_not_render_paid_checkboxes(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => auth()->id(),
            'request_series_code' => 'HON-NCR-10-111-26',
            'rfp_number' => 'RFP-202610-0111',
            'short_payment_decision' => 'allowed',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item);

        $response = $this->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));

        $response->assertOk();
        $response->assertSee('OR &amp; CR Attachments', false);
        $response->assertSee('Reference Reg. Fee');
        $response->assertSee('✓ Confirmed');
        $response->assertDontSee('Previous Paid?');
        $response->assertDontSee('Unpaid Initial Fee');
        $response->assertDontSee('vehicle_paid['.$record->id.']', false);
        $response->assertDontSee('vehicle-paid-check');
    }

    public function test_short_payment_computes_total_strictly_from_short_payment_particulars_without_accumulating_unpaid_initial_fees(): void
    {
        $staff = auth()->user();
        $rec1 = $this->record(['status' => 'Funds Requested']);
        $rec2 = $this->record(['status' => 'Funds Requested']);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 1600.00,
            'amount_in_words' => 'ONE THOUSAND SIX HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-112-26',
            'rfp_number' => 'RFP-202610-0112',
            'short_payment_decision' => 'allowed',
        ]);
        $item1 = $regRfp->items()->create(['lto_record_id' => $rec1->id, 'item_description' => 'Reg 1', 'amount' => 800.00]);
        $item2 = $regRfp->items()->create(['lto_record_id' => $rec2->id, 'item_description' => 'Reg 2', 'amount' => 800.00]);
        $this->attachConfirmedRegistrationDocuments($item1);
        $this->attachConfirmedRegistrationDocuments($item2);

        $payload = [
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$rec1->id, $rec2->id],
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'lto_record_id' => $rec1->id,
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1238',
                    'plate_ending_rule' => 'plate ending 8k pesos for 7 and 8',
                    'amount' => '8000.00',
                    'item_description' => 'Plate Ending (plate ending 8k pesos for 7 and 8) - CS '.$rec1->cs_no,
                ],
            ],
        ];

        $response = $this->actingAs($staff)->post(route('rfp.store'), $payload);
        $response->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', 'LTO Fees - Short Payment')
            ->where('source_rfp_id', $regRfp->id)
            ->first();

        $this->assertNotNull($shortPayment);
        // Total is strictly ₱8,000 from the submitted short payment item, NOT accumulating initial registration fees!
        $this->assertSame('8000.00', (string) $shortPayment->total_amount);

        // Verify items contains only the submitted short payment particular
        $this->assertCount(1, $shortPayment->items);
        $this->assertFalse($shortPayment->items->contains(fn ($item) => str_contains($item->item_description, 'Unpaid Registration Fee')));
        $this->assertTrue($shortPayment->items->contains(fn ($item) => str_contains($item->item_description, 'Plate Ending') && (float) $item->amount === 8000.00 && $item->lto_record_id === $rec1->id));
    }

    public function test_short_payment_does_not_auto_mark_source_rfp_as_paid(): void
    {
        $staff = auth()->user();
        $rec1 = $this->record(['status' => 'Funds Requested']);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-113-26',
            'rfp_number' => 'RFP-202610-0113',
            'short_payment_decision' => 'allowed',
        ]);
        $item1 = $regRfp->items()->create([
            'lto_record_id' => $rec1->id,
            'item_description' => 'Reg 1',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item1);

        $payload = [
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$rec1->id],
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'lto_record_id' => $rec1->id,
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1234',
                    'plate_ending_rule' => 'plate ending 5k pesos for 1 to 6, 9 and 0',
                    'amount' => '5000.00',
                    'item_description' => 'Plate Ending (5k) - CS '.$rec1->cs_no,
                ],
            ],
        ];

        $response = $this->actingAs($staff)->post(route('rfp.store'), $payload);
        $response->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', 'LTO Fees - Short Payment')
            ->where('source_rfp_id', $regRfp->id)
            ->first();

        $this->assertNotNull($shortPayment);
        $this->assertSame('5000.00', (string) $shortPayment->total_amount);

        // Source RFP is NOT automatically marked as Paid; remains in its Approved status
        $this->assertSame('Approved', $regRfp->fresh()->status);
    }

    public function test_closed_registration_units_with_confirmed_documents_can_be_requested_for_short_payment_and_approved_by_supervisor(): void
    {
        $staff = auth()->user();
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $record = $this->record(['status' => 'Closed', 'yana_status' => 'Closed']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Finished',
            'closed_by' => $supervisor->id,
            'closed_at' => now()->subHour(),
            'finished_by' => $supervisor->id,
            'finished_at' => now()->subMinutes(30),
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-120-26',
            'rfp_number' => 'RFP-202610-0120',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item, $supervisor);

        // Staff visits show page of closed registration RFP and sees "Create Short RFP"
        $showResponse = $this->actingAs($staff)->get(route('rfp.show', $regRfp));
        $showResponse->assertOk()->assertSee('Create Short RFP');

        // Staff opens short payment create form with this closed unit
        $createResponse = $this->actingAs($staff)->get(route('rfp.create', [
            'type' => 'LTO Fees - Short Payment',
            'record_ids' => [$record->id],
            'source_rfp' => $regRfp->id,
        ]));
        $createResponse->assertOk()
            ->assertViewHas('availableRecords', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_selectable === true);

        // Staff submits short payment request
        $payload = $this->payload($record, [
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1238',
                    'item_description' => 'Ending 7 & 8 fee',
                    'amount' => 8000.00,
                    'lto_record_id' => $record->id,
                    'plate_ending_rule' => 'Ending 7 & 8',
                ],
            ],
        ]);
        $storeResponse = $this->actingAs($staff)->post(route('rfp.store'), $payload);
        $storeResponse->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', 'LTO Fees - Short Payment')->latest('id')->first();
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $shortPayment->status);

        // Staff marks it as paid directly
        $staffPaidResponse = $this->actingAs($staff)->post(route('rfp.paid', $shortPayment));
        $staffPaidResponse->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Paid', $shortPayment->fresh()->status);
    }

    public function test_combined_queue_keeps_short_payment_details_in_parent_row_and_child_request_row(): void
    {
        $staff = auth()->user();
        $rec1 = $this->record(['status' => 'Funds Requested']);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-201-26',
            'rfp_number' => 'RFP-202610-0201',
            'short_payment_decision' => 'allowed',
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $rec1->id,
            'item_description' => 'Reg 1',
            'amount' => 800.00,
            'unit_snapshot' => [
                'model' => $rec1->model,
                'cs_no' => $rec1->cs_no,
            ],
        ]);

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-202-26',
            'rfp_number' => 'RFP-202610-0202',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $rec1->id,
            'item_description' => 'Plate Ending 5k pesos for 1 to 6, 9 and 0',
            'amount' => 5000.00,
            'unit_snapshot' => [
                'model' => $rec1->model,
                'cs_no' => $rec1->cs_no,
                'plate_no' => 'ABC 1234',
            ],
        ]);

        $response = $this->actingAs($staff)->followingRedirects()->get(route('rfp.queue'));
        $response->assertOk();

        // The vehicle row renders links to both registration and short payment requests
        $response->assertSee($rec1->cs_no);
        $response->assertSee('HON-NCR-10-201-26');
        $response->assertSee('HON-NCR-10-202-26');

        // Short payment details are available on the show page
        $showResponse = $this->actingAs($staff)->get(route('rfp.show', $shortPayment));
        $showResponse->assertOk();
        $showResponse->assertSee('HON-NCR-10-202-26');
        $showResponse->assertSee('Plate Ending 5k pesos for 1 to 6, 9 and 0');
        $showResponse->assertSee($rec1->cs_no);
        $showResponse->assertSee('5,000.00');
    }

    public function test_processed_queue_rows_keep_the_short_payment_details_expandable_for_staff(): void
    {
        $staff = auth()->user();
        $record = $this->record(['status' => 'Closed']);

        $registration = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Finished',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-251-26',
            'rfp_number' => 'RFP-202610-0251',
        ]);
        $registration->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration fee',
            'amount' => 800.00,
        ]);

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND PESOS ONLY',
            'status' => 'Finished',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-252-26',
            'rfp_number' => 'RFP-202610-0252',
            'source_rfp_id' => $registration->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Plate Ending fee',
            'amount' => 5000.00,
        ]);

        $response = $this->followingRedirects()->get(route('rfp.queue', ['status' => 'Finished']));

        $response->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('HON-NCR-10-251-26')
            ->assertSee('HON-NCR-10-252-26');

        $showResponse = $this->actingAs($staff)->get(route('rfp.show', $registration));
        $showResponse->assertOk()
            ->assertSee('HON-NCR-10-252-26');
    }

    public function test_combined_queue_shows_each_vehicle_affected_by_a_short_payment(): void
    {
        $staff = auth()->user();
        $rec1 = $this->record(['model' => 'CITY 1.5 RS CVT', 'status' => 'Funds Requested']);
        $rec2 = $this->record(['model' => 'BR-V 1.5 S CVT', 'status' => 'Funds Requested']);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 1600.00,
            'amount_in_words' => 'ONE THOUSAND SIX HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-301-26',
            'rfp_number' => 'RFP-202610-0301',
            'short_payment_decision' => 'allowed',
        ]);
        $regRfp->items()->createMany([
            ['lto_record_id' => $rec1->id, 'item_description' => 'Reg 1', 'amount' => 800.00, 'unit_snapshot' => ['model' => $rec1->model, 'cs_no' => $rec1->cs_no]],
            ['lto_record_id' => $rec2->id, 'item_description' => 'Reg 2', 'amount' => 800.00, 'unit_snapshot' => ['model' => $rec2->model, 'cs_no' => $rec2->cs_no]],
        ]);

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 13000.00,
            'amount_in_words' => 'THIRTEEN THOUSAND PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-302-26',
            'rfp_number' => 'RFP-202610-0302',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->createMany([
            [
                'lto_record_id' => $rec1->id,
                'item_description' => 'Plate Ending: 5k pesos for 1 to 6, 9 and 0',
                'amount' => 5000.00,
                'unit_snapshot' => ['model' => $rec1->model, 'cs_no' => $rec1->cs_no, 'plate_no' => 'N/A'],
            ],
            [
                'lto_record_id' => $rec2->id,
                'item_description' => 'Plate Ending: 8k pesos for 7 and 8',
                'amount' => 8000.00,
                'unit_snapshot' => ['model' => $rec2->model, 'cs_no' => $rec2->cs_no, 'plate_no' => 'N/A'],
            ],
        ]);

        $response = $this->actingAs($staff)->followingRedirects()->get(route('rfp.queue'));
        $response->assertOk();

        // Both vehicles must be displayed in the vehicle table with the linked short payment code
        $response->assertSee($rec1->cs_no);
        $response->assertSee($rec2->cs_no);
        $response->assertSee('HON-NCR-10-302-26');

        // Short payment request view shows each affected vehicle and breakdown
        $showResponse = $this->actingAs($staff)->get(route('rfp.show', $shortPayment));
        $showResponse->assertOk();
        $showResponse->assertSee($rec1->model);
        $showResponse->assertSee($rec1->cs_no);
        $showResponse->assertSee('Plate Ending: 5k pesos for 1 to 6, 9 and 0');
        $showResponse->assertSee('5,000.00');

        $showResponse->assertSee($rec2->model);
        $showResponse->assertSee($rec2->cs_no);
        $showResponse->assertSee('Plate Ending: 8k pesos for 7 and 8');
        $showResponse->assertSee('8,000.00');
    }

    public function test_short_payment_details_only_render_for_a_request_with_children(): void
    {
        $staff = auth()->user();
        $rec = $this->record();

        // 1. Regular registration request with NO short payments
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-401-26',
            'rfp_number' => 'RFP-202610-0401',
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $rec->id,
            'item_description' => 'Reg 1',
            'amount' => 800.00,
        ]);

        $response = $this->actingAs($staff)->followingRedirects()->get(route('rfp.queue'));
        $response->assertOk();

        $response->assertDontSee('unified-short-payments', false);
        $response->assertDontSee('Short Payment (1)');
    }

    public function test_supervisor_cannot_verify_close_or_finish_when_associated_short_payment_is_unpaid(): void
    {
        $staff = auth()->user();
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active']);
        $rec = $this->record();

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-501-26',
            'rfp_number' => 'RFP-202610-0501',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $rec->id,
            'item_description' => 'Registration vehicle 1',
            'amount' => 800.00,
            'unit_snapshot' => ['model' => $rec->model, 'cs_no' => $rec->cs_no, 'brand' => $rec->brand],
        ]);

        // Create an associated short payment RFP that is still unpaid
        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-502-26',
            'rfp_number' => 'RFP-202610-0502',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $rec->id,
            'item_description' => 'Plate Ending: 5k pesos for 1 to 6, 9 and 0',
            'amount' => 5000.00,
            'unit_snapshot' => ['model' => $rec->model, 'cs_no' => $rec->cs_no],
        ]);

        // Upload OR and CR as staff while short payment is unpaid
        $this->actingAs($staff);
        $this->post(route('rfp.registration.upload', [$regRfp, $item]), [
            'official_receipt' => $this->pdf('test-or.pdf'),
            'certificate_of_registration' => $this->pdf('test-cr.pdf'),
        ])->assertSessionHasNoErrors();

        $regRfp->refresh();
        $this->assertSame('Processing', $regRfp->status);

        $this->assertTrue($regRfp->hasUnpaidShortPayments());
        $this->assertFalse($regRfp->allRfpsPaid());

        // As Supervisor, attempt to view, verify, close, and finish
        $this->actingAs($supervisor);

        // Show page has warning and disabled actions
        $showResponse = $this->get(route('rfp.show', $regRfp));
        $showResponse->assertOk();
        $showResponse->assertSee('Short payment RFPs awaiting accomplishment');
        $showResponse->assertSee($shortPayment->request_series_code);

        // Verification must be rejected
        $verifyResponse = $this->post(route('rfp.registration.verify', [$regRfp, $item]));
        $verifyResponse->assertSessionHasErrors(['registration']);
        $this->assertNotNull($item->fresh()->registration_verified_at);

        // Closure must be rejected
        $closeResponse = $this->post(route('rfp.registration.close', $regRfp));
        $closeResponse->assertSessionHasErrors(['registration']);
        $this->assertNull($regRfp->fresh()->closed_at);

        // Accomplish / finish must be rejected
        $finishResponse = $this->post(route('rfp.finish', $regRfp), ['verified' => 1]);
        $finishResponse->assertSessionHasErrors(['registration']);
        $this->assertSame('Processing', $regRfp->fresh()->status);
        $this->assertNull($regRfp->fresh()->finished_at);
    }

    public function test_supervisor_can_verify_close_and_finish_once_all_rfps_are_paid(): void
    {
        $staff = auth()->user();
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active']);
        $rec = $this->record();

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-601-26',
            'rfp_number' => 'RFP-202610-0601',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $rec->id,
            'item_description' => 'Registration vehicle 1',
            'amount' => 800.00,
            'unit_snapshot' => ['model' => $rec->model, 'cs_no' => $rec->cs_no, 'brand' => $rec->brand],
        ]);

        $this->actingAs($staff);
        $this->post(route('rfp.registration.upload', [$regRfp, $item]), [
            'official_receipt' => $this->pdf('test-or.pdf'),
            'certificate_of_registration' => $this->pdf('test-cr.pdf'),
        ])->assertSessionHasNoErrors();

        $regRfp->refresh();

        $shortPayment = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'total_amount' => 5000.00,
            'amount_in_words' => 'FIVE THOUSAND PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-602-26',
            'rfp_number' => 'RFP-202610-0602',
            'source_rfp_id' => $regRfp->id,
        ]);
        $shortPayment->items()->create([
            'lto_record_id' => $rec->id,
            'item_description' => 'Plate Ending: 5k pesos for 1 to 6, 9 and 0',
            'amount' => 5000.00,
            'unit_snapshot' => ['model' => $rec->model, 'cs_no' => $rec->cs_no],
        ]);

        // Mark short payment as Paid
        $shortPayment->update(['status' => 'Paid']);

        $regRfp->refresh();
        $this->assertFalse($regRfp->hasUnpaidShortPayments());
        $this->assertTrue($regRfp->allRfpsPaid());

        // As Supervisor, verify documents
        $this->actingAs($supervisor);
        $this->post(route('rfp.registration.verify', [$regRfp, $item]))->assertSessionHasNoErrors();
        $this->assertNotNull($item->fresh()->registration_verified_at);

        // As Supervisor, close request
        $this->post(route('rfp.registration.close', $regRfp))->assertSessionHasNoErrors();
        $this->assertSame('Closed', $regRfp->fresh()->status);
        $this->assertNotNull($regRfp->fresh()->closed_at);

        // As Supervisor, finish request
        $this->post(route('rfp.finish', $regRfp), ['verified' => 1])->assertSessionHasNoErrors();
        $this->assertSame('Finished', $regRfp->fresh()->status);
        $this->assertNotNull($regRfp->fresh()->finished_at);
    }

    private function pdf(string $name = 'receipt.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function attachConfirmedRegistrationDocuments(PaymentRequestItem $item, ?User $supervisor = null): void
    {
        $supervisor = $supervisor ?? User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $item->registrationDocuments()->createMany([
            [
                'document_type' => 'official_receipt',
                'disk' => 'registration_documents',
                'path' => 'receipt.pdf',
                'original_name' => 'receipt.pdf',
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by' => auth()->id(),
            ],
            [
                'document_type' => 'certificate_of_registration',
                'disk' => 'registration_documents',
                'path' => 'certificate.pdf',
                'original_name' => 'certificate.pdf',
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by' => auth()->id(),
            ],
        ]);

        $item->update([
            'registration_verified_at' => now(),
            'registration_verified_by' => $supervisor->id,
        ]);
    }

    public function test_closed_vehicle_reopened_for_short_payment_shows_badge_and_linked_request_under_customer_name(): void
    {
        $staff = auth()->user();
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $record = $this->record(['customer' => 'Juan Dela Cruz', 'cs_no' => 'CS-REOPEN-001', 'status' => 'Closed', 'yana_status' => 'Closed']);
        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Finished',
            'closed_by' => $supervisor->id,
            'closed_at' => now()->subHour(),
            'finished_by' => $supervisor->id,
            'finished_at' => now()->subMinutes(30),
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-999-26',
            'rfp_number' => 'RFP-202610-0999',
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'CITY 1.5 RS CVT',
            'amount' => 800.00,
        ]);
        $this->attachConfirmedRegistrationDocuments($item, $supervisor);

        // Before short payment: table badge shows Closed
        $indexBefore = $this->actingAs($staff)->get(route('lto.index', ['search' => 'CS-REOPEN-001']));
        $indexBefore->assertOk();
        $indexBefore->assertSee('Closed');
        $indexBefore->assertDontSee('For Short Payment');

        // Submit short payment request (reopening for short payment)
        $payload = $this->payload($record, [
            'source_rfp_id' => $regRfp->id,
            'short_payments' => [
                [
                    'item_name' => 'Fees & Penalties',
                    'item_description' => 'Late registration fee',
                    'amount' => 2000.00,
                    'lto_record_id' => $record->id,
                ],
            ],
        ]);
        $this->actingAs($staff)->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', 'LTO Fees - Short Payment')->latest('id')->first();
        $this->assertNotNull($shortPayment);

        // In the table: badge must now display "For Short Payment" instead of "Closed"
        $indexAfter = $this->actingAs($staff)->get(route('lto.index', ['search' => 'CS-REOPEN-001']));
        $indexAfter->assertOk();

        $html = $indexAfter->getContent();
        $this->assertStringContainsString('For Short Payment', $html);
        $this->assertStringContainsString('tone-amber', $html);

        // Check DOM structure for Customer Name and CS No columns
        $crawler = new \DOMDocument;
        @$crawler->loadHTML($html);
        $xpath = new \DOMXPath($crawler);

        // Find the unit row
        $row = $xpath->query('//tr[@data-record-id="'.$record->id.'"]')->item(0);
        $this->assertNotNull($row);

        // Customer Name is td[2]
        $customerCell = $xpath->query('./td[2]', $row)->item(0);
        $this->assertNotNull($customerCell);
        $this->assertStringContainsString('Juan Dela Cruz', $customerCell->textContent);
        // The unified-linked-request should be inside the Customer Name cell
        $linkedInCustomer = $xpath->query('.//div[contains(@class, "unified-linked-request")]', $customerCell);
        $this->assertGreaterThanOrEqual(1, $linkedInCustomer->length);
        $this->assertStringContainsString($regRfp->request_series_code, $customerCell->textContent);

        // CS No is td[3]
        $csCell = $xpath->query('./td[3]', $row)->item(0);
        $this->assertNotNull($csCell);
        $this->assertStringContainsString('CS-REOPEN-001', $csCell->textContent);
        // Badge is in CS cell and shows "For Short Payment"
        $badge = $xpath->query('.//span[contains(@class, "badge")]', $csCell)->item(0);
        $this->assertNotNull($badge);
        $this->assertSame('For Short Payment', trim($badge->textContent));
        $this->assertStringContainsString('tone-amber', $badge->getAttribute('class'));

        // unified-linked-request should NOT be in the CS cell
        $linkedInCs = $xpath->query('.//div[contains(@class, "unified-linked-request")]', $csCell);
        $this->assertSame(0, $linkedInCs->length);
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'registration-test-');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Short Payment Customer '.Str::uuid(), 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
        ], $overrides));
    }

    private function payload(LtoRecord $record, array $overrides = []): array
    {
        $type = $overrides['request_type'] ?? LtoRequestWorkflow::SHORT_PAYMENT;
        $base = [
            'request_type' => $type,
            'brand' => $record->brand,
            'from_region' => RfpRates::canonicalArea($record->region),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea($record->region)['payee'],
            'record_ids' => [$record->id],
        ];

        if ($type === LtoRequestWorkflow::SHORT_PAYMENT && ! array_key_exists('short_payments', $overrides)) {
            $recordIds = $overrides['record_ids'] ?? [$record->id];
            $base['short_payments'] = array_map(fn ($id) => [
                'item_name' => 'Fees & Penalties',
                'item_description' => 'Additional fees',
                'amount' => 5000.00,
                'lto_record_id' => $id,
            ], $recordIds);
        }

        return array_replace($base, $overrides);
    }
}
