<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use App\Support\VehicleFields;
use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
    }

    #[DataProvider('selectionSizes')]
    public function test_one_or_multiple_processing_rows_arrive_selected_and_create_only_the_chosen_units(int $count): void
    {
        $records = collect(range(1, 3))->map(fn () => $this->record());
        $selected = $records->take($count);
        $ids = $selected->pluck('id')->all();

        $this->get(route('lto.index'))->assertOk()->assertSee('data-vehicle-rfp-proceed', false)->assertDontSee('data-compose-request', false);
        $response = $this->get(route('rfp.create', ['record_ids' => $ids]))->assertOk()
            ->assertViewHas('brand', 'HONDA')->assertViewHas('region', 'NCR')
            ->assertViewHas('selectedRecordIds', array_map('strval', $ids));

        foreach ($records as $record) {
            $this->assertCheckboxState($response, $record, $selected->contains('id', $record->id), false);
        }

        $payload = $this->payload($selected->first(), ['record_ids' => $ids, 'processing_channel' => 'Gateway Liason']);
        $this->post(route('rfp.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirect();

        $request = PaymentRequest::sole();
        $expectedTotal = collect($selected)->sum(fn ($rec) => (float) RfpRates::feeBreakdownFor($rec, 'LTO Registration Fees', $payload['processing_channel'])['total']);
        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $request->total_amount);
        foreach ($records as $record) {
            $this->assertSame($selected->contains('id', $record->id) ? 'Funds Requested' : 'Encoded', $record->fresh()->status);
        }
    }

    public static function selectionSizes(): array
    {
        return ['one unit' => [1], 'multiple units' => [2]];
    }

    public function test_encoded_released_and_for_request_rows_share_the_same_ready_status_in_both_tables(): void
    {
        $records = collect(['Encoded', 'Released', 'FOR REQUEST'])->map(fn ($status) => $this->record(['status' => $status]));

        foreach ([['lto.index', 'records'], ['rfp.index', 'processingRecords']] as [$route, $viewKey]) {
            $response = $this->followingRedirects()->get(route($route))->assertOk()
                ->assertViewHas($viewKey, fn ($rows) => $rows->count() === 3
                    && $rows->every(fn ($row) => $row->rfp_selectable === true && $row->rfp_status === 'FOR REQUEST'));
            foreach ($records as $record) {
                $this->assertCheckboxState($response, $record, false, false);
            }
        }
    }

    public function test_dashboard_closed_card_and_lto_filter_use_finished_registration_rfp_not_raw_closed_record(): void
    {
        $rawClosed = $this->record([
            'customer' => 'Raw Closed Card Customer',
            'status' => 'Closed',
        ]);
        $finishedRecord = $this->record([
            'customer' => 'Finished Registration Card Customer',
            'status' => 'Under Registration',
        ]);
        $finishedRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CLOSED-CARD-001',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON-NCR-10-001-26',
            'requested_date' => now()->toDateString(),
            'total_amount' => 800,
            'status' => 'Finished',
            'requested_by' => auth()->id(),
            'finished_by' => auth()->id(),
            'finished_at' => now(),
        ]);
        $finishedRfp->items()->create([
            'lto_record_id' => $finishedRecord->id,
            'item_description' => 'Registration',
            'amount' => 800,
        ]);

        $response = $this->followingRedirects()->get(route('rfp.queue'))->assertOk()
            ->assertViewHas('closedCount', 1);

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($this->get(route('dashboard'))->assertOk()->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $closedCards = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " filter-card ") and contains(@href, "scope=requests") and contains(@href, "rfp_status=Finished")]');
        $this->assertSame(1, $closedCards->length, 'The dashboard should have one Closed filter card.');
        $closedCard = $closedCards->item(0);
        $this->assertInstanceOf(DOMElement::class, $closedCard);
        $this->assertSame('CLOSED', strtoupper(trim((string) $xpath->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " stat-label ")])', $closedCard))));
        $this->assertSame('1', trim((string) $xpath->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " stat-value ")])', $closedCard)));

        $this->get($closedCard->getAttribute('href'))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['rfp']->id === $finishedRfp->id)
            ->assertSee($finishedRecord->customer)->assertDontSee($rawClosed->customer);

        $this->get(route('lto.index', ['scope' => 'all', 'unit_status' => 'closed', 'rfp_status' => 'Finished']))->assertOk()
            ->assertViewHas('totalFilteredUnits', 1)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1
                && $rows->getCollection()->pluck('kind')->all() === ['unit']
                && $rows->first()['record']->id === $finishedRecord->id)
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$finishedRecord->id])
            ->assertSee($finishedRecord->customer)
            ->assertDontSee($rawClosed->customer);
    }

    #[DataProvider('closedStatuses')]
    public function test_closed_rows_stay_visible_but_disabled_in_processing_queue_and_request_form(array $overrides): void
    {
        $open = $this->record();
        $closed = $this->record($overrides);

        foreach ([['lto.index', 'records'], ['rfp.index', 'processingRecords']] as [$route, $viewKey]) {
            $response = $this->followingRedirects()->get(route($route))->assertOk()->assertSee($closed->customer)
                ->assertViewHas($viewKey, fn ($rows) => $rows->firstWhere('id', $closed->id)?->rfp_selectable === false);
            $this->assertCheckboxState($response, $closed, false, true);
            $this->assertCheckboxState($response, $open, false, false);
        }

        $response = $this->get(route('rfp.create', ['record_ids' => [$open->id, $closed->id]]))
            ->assertOk()->assertSee($closed->customer)
            ->assertViewHas('selectedRecordIds', [(string) $open->id])
            ->assertViewHas('selectionWarnings', fn ($warnings) => count($warnings) > 0)
            ->assertViewHas('availableRecords', fn ($rows) => $rows->firstWhere('id', $closed->id)?->rfp_selectable === false);
        $this->assertCheckboxState($response, $closed, false, true);
        $this->assertCheckboxState($response, $open, true, false);
    }

    public static function closedStatuses(): array
    {
        return [
            'legacy title case' => [['status' => 'Closed']],
            'legacy uppercase' => [['status' => 'CLOSED']],
            'legacy lowercase and whitespace' => [['status' => ' closed ']],
            'YANA closed with encoded operational status' => [['yana_status' => 'Closed']],
        ];
    }

    #[DataProvider('closedRequestTypes')]
    public function test_forcing_a_closed_id_into_either_request_type_rejects_the_entire_batch(string $type, array $overrides): void
    {
        $open = $this->record(['plate_assignment' => 'ABC 1234']);
        $closed = $this->record([...$overrides, 'plate_assignment' => 'ABC 5678']);

        $this->post(route('rfp.store'), $this->payload($open, [
            'request_type' => $type, 'record_ids' => [$open->id, $closed->id],
        ]))->assertSessionHasErrors('record_ids');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertSame('Encoded', $open->fresh()->status);
        $this->assertSame('None', $open->fresh()->short_payment_status);
        $this->assertSame($closed->status, $closed->fresh()->status);
        $this->assertSame($closed->yana_status, $closed->fresh()->yana_status);
    }

    public static function closedRequestTypes(): array
    {
        $cases = [];
        foreach (self::requestTypes() as $typeName => [$type]) {
            $cases[$typeName.' legacy Closed'] = [$type, ['status' => 'Closed']];
            $cases[$typeName.' YANA Closed'] = [$type, ['yana_status' => 'Closed']];
        }

        return $cases;
    }

    public static function requestTypes(): array
    {
        return [
            'registration' => ['LTO Registration Fees'],
            'short payment' => ['LTO Fees - Short Payment'],
        ];
    }

    public function test_for_request_status_is_accepted_by_the_registration_endpoint(): void
    {
        $record = $this->record(['status' => 'FOR REQUEST']);

        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($record->id, PaymentRequest::sole()->items()->sole()->lto_record_id);
        $this->assertSame('Funds Requested', $record->fresh()->status);
    }

    #[DataProvider('advancedRequestStatuses')]
    public function test_registration_documents_workflow_does_not_make_an_existing_request_available_again(string $status): void
    {
        $record = $this->record();
        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasNoErrors();
        PaymentRequest::sole()->update(['status' => $status]);
        $record->refresh()->update(['status' => 'Encoded']);

        $this->followingRedirects()->get(route('rfp.index'))->assertOk()
            ->assertViewHas('processingRecords', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_selectable === false);
        $this->post(route('rfp.store'), $this->payload($record))->assertSessionHasErrors('record_ids');

        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('payment_request_items', 1);
    }

    public static function advancedRequestStatuses(): array
    {
        return ['processing' => ['Processing'], 'verification' => ['To be verified'], 'closed' => ['Closed']];
    }

    #[DataProvider('requestTypes')]
    public function test_stale_ids_with_an_active_request_are_unselected_and_cannot_partially_create_a_second_request(string $type): void
    {
        $alreadyRequested = $this->record(['plate_assignment' => 'ABC 1234']);
        $open = $this->record(['plate_assignment' => 'ABC 5678']);

        $firstPayload = ['request_type' => $type];
        $secondPayload = [
            'request_type' => $type,
            'record_ids' => [$alreadyRequested->id, $open->id],
        ];

        if ($type === 'LTO Fees - Short Payment') {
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
            foreach ([$alreadyRequested, $open] as $rec) {
                $item = $regRfp->items()->create([
                    'lto_record_id' => $rec->id,
                    'item_description' => 'Reg: '.$rec->model,
                    'amount' => 800.00,
                ]);
                $item->registrationDocuments()->createMany([
                    ['document_type' => 'official_receipt', 'disk' => 'local', 'path' => 'or.pdf', 'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => auth()->id()],
                    ['document_type' => 'certificate_of_registration', 'disk' => 'local', 'path' => 'cr.pdf', 'original_name' => 'cr.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => auth()->id()],
                ]);
            }
            $firstPayload['short_payments'] = [
                [
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1234',
                    'item_description' => 'Plate Ending 5k',
                    'amount' => 5000.00,
                    'lto_record_id' => $alreadyRequested->id,
                ],
            ];
            $secondPayload['short_payments'] = [
                [
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'XYZ 5678',
                    'item_description' => 'Plate Ending 5k',
                    'amount' => 5000.00,
                    'lto_record_id' => $open->id,
                ],
            ];
        }

        $this->post(route('rfp.store'), $this->payload($alreadyRequested, $firstPayload))
            ->assertSessionHasNoErrors();
        // A reset vehicle status must not bypass the existing active request.
        $alreadyRequested->refresh()->update(['status' => 'Encoded', 'short_payment_status' => 'None']);

        $expectedDatabaseCount = $type === 'LTO Fees - Short Payment' ? 2 : 1;

        $response = $this->get(route('rfp.create', [
            'type' => $type, 'record_ids' => [$alreadyRequested->id, $open->id],
        ]))->assertOk()->assertViewHas('selectedRecordIds', [(string) $open->id])
            ->assertViewHas('selectionWarnings', fn ($warnings) => count($warnings) > 0);
        $this->assertCheckboxState($response, $alreadyRequested, false, true);
        $this->assertCheckboxState($response, $open, true, false);

        $this->post(route('rfp.store'), $this->payload($open, $secondPayload))
            ->assertSessionHasErrors('record_ids');

        $this->assertDatabaseCount('payment_requests', $expectedDatabaseCount);
        $this->assertSame('Encoded', $open->fresh()->status);
        $this->assertSame('None', $open->fresh()->short_payment_status);
    }

    #[DataProvider('mixedScopes')]
    public function test_proceeding_with_mixed_brands_or_areas_returns_an_explicit_error(array $overrides): void
    {
        $first = $this->record();
        $different = $this->record($overrides);

        $this->get(route('rfp.create', ['record_ids' => [$first->id, $different->id]]))
            ->assertRedirect(route('lto.index'))->assertSessionHasErrors('record_ids');

        $this->post(route('rfp.store'), $this->payload($first, ['record_ids' => [$first->id, $different->id]]))
            ->assertSessionHasErrors('record_ids');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
    }

    public static function mixedScopes(): array
    {
        return ['different brands' => [['brand' => 'MG', 'branch' => 'MG GREENHILLS']], 'different branches' => [['branch' => 'HONDA ALABANG']], 'different areas' => [['region' => 'SOUTH LUZON']]];
    }

    public function test_old_form_input_warns_about_removed_and_mismatched_selections_without_reselecting_them(): void
    {
        $open = $this->record();
        $closed = $this->record(['status' => 'Closed']);
        $otherArea = $this->record(['region' => 'SOUTH LUZON']);
        $missingId = $otherArea->id + 100;

        $response = $this->withSession(['_old_input' => [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'record_ids' => [$open->id, $closed->id, $otherArea->id, $missingId],
        ]])->get(route('rfp.create'))->assertOk()
            ->assertViewHas('selectedRecordIds', [(string) $open->id])
            ->assertViewHas('selectionWarnings', fn ($warnings) => count($warnings) > 0);

        $this->assertCheckboxState($response, $open, true, false);
        $this->assertCheckboxState($response, $closed, false, true);
        $response->assertViewHas('availableRecords', fn ($rows) => ! $rows->contains('id', $otherArea->id));
    }

    public function test_area_aliases_are_treated_as_a_single_area_when_proceeding_with_multiple_units(): void
    {
        $first = $this->record(['region' => 'SABELA']);
        $second = $this->record(['region' => 'ISABELA']);

        $this->get(route('rfp.create', ['record_ids' => [$first->id, $second->id]]))->assertOk()
            ->assertViewHas('region', 'ISABELA')
            ->assertViewHas('selectedRecordIds', [(string) $first->id, (string) $second->id]);
    }

    #[DataProvider('scopedRoles')]
    public function test_scoped_roles_can_review_processing_but_cannot_create_requests(string $role, array $hiddenScope): void
    {
        $this->actingAs(User::factory()->create([
            'role' => $role, 'status' => 'active', 'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
        $visible = $this->record();
        $hidden = $this->record([...$hiddenScope, 'customer' => 'Outside Account Scope']);
        $otherBrand = $this->record(['brand' => 'MG', 'branch' => 'MG GREENHILLS', 'customer' => 'Other Brand Private Customer']);
        $expectedIds = $role === User::ROLE_DEALERS ? [$otherBrand->id, $visible->id] : [$visible->id];

        foreach ([['lto.index', 'records'], ['rfp.index', 'processingRecords']] as [$route, $viewKey]) {
            $response = $this->followingRedirects()->get(route($route))->assertOk()->assertDontSee($hidden->customer)
                ->assertDontSee('data-proceed-request', false)->assertDontSee('name="record_ids[]"', false)
                ->assertViewHas($viewKey, fn ($rows) => $rows->pluck('id')->sortDesc()->values()->all() === $expectedIds);
            if ($role === User::ROLE_DEALERS) {
                $response->assertSee($otherBrand->customer);
            } else {
                $response->assertDontSee($otherBrand->customer);
            }
        }
        $this->get(route('rfp.create', ['record_ids' => [$visible->id, $hidden->id, $otherBrand->id]]))
            ->assertForbidden();

        $this->post(route('rfp.store'), $this->payload($visible, ['record_ids' => [$visible->id, $hidden->id]]))
            ->assertForbidden();
        $this->post(route('rfp.store'), $this->payload($visible))->assertForbidden();
        $this->post(route('rfp.store'), $this->payload($otherBrand))->assertForbidden();
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertSame('Encoded', $visible->fresh()->status);
    }

    public static function scopedRoles(): array
    {
        return [
            'dealer area' => [User::ROLE_DEALERS, ['region' => 'SOUTH LUZON']],
        ];
    }

    public function test_rfp_processing_filters_find_the_same_vehicle_by_template_fields_and_branch(): void
    {
        $matching = $this->record(['color' => 'Pearl White']);
        $this->record(['color' => 'Blue']);
        $this->record(['color' => 'Pearl White', 'branch' => 'HONDA ALABANG']);

        $this->followingRedirects()->get(route('rfp.index', ['unit_search' => 'Pearl White', 'unit_branch' => 'HONDA MAKATI']))
            ->assertOk()->assertViewHas('processingRecords', fn ($rows) => $rows->pluck('id')->all() === [$matching->id]);
    }

    public function test_rfp_queue_refreshes_after_encoding_batch_import_editing_and_closing_a_vehicle(): void
    {
        $this->followingRedirects()->get(route('rfp.index'))->assertOk()->assertViewHas('processingRecords', fn ($rows) => $rows->isEmpty());
        $vehicle = ['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT', 'cs_no' => 'ENCODED-001',
            'customer' => 'Encoded Customer', 'yana_status' => 'For Request'];
        $this->post(route('lto.store'), $vehicle)->assertSessionHasNoErrors();

        $this->followingRedirects()->get(route('rfp.index'))->assertOk()->assertViewHas('processingRecords', fn ($rows) => $rows->count() === 1
            && $rows->first()->customer === 'Encoded Customer' && $rows->first()->rfp_selectable === true);

        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray([
            VehicleFields::headers(),
            ['HONDA MAKATI', 'NCR', 'CITY 1.5 RS CVT', null, '2026-10-16', 'IMPORTED-001', '000123', 'VIN-001', 'First Batch Customer', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'BRIO 1.2 RS BLACK TOP CVT', null, '2026-10-16', 'IMPORTED-002', '000456', 'VIN-002', 'Second Batch Customer', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY 1.5 RS CVT', null, '2026-10-16', 'IMPORTED-003', '000789', 'VIN-003', 'Third Batch Customer', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY 1.5 RS CVT', null, '2026-10-16', 'IMPORTED-004', '000790', 'VIN-004', 'Fourth Batch Customer', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY 1.5 RS CVT', null, '2026-10-16', 'IMPORTED-005', '000791', 'VIN-005', 'Fifth Batch Customer', 'For Request'],
        ]);
        $this->post(route('lto.import'), ['file' => $this->xlsx($book)])
            ->assertSessionHasNoErrors()->assertSessionHas('success')->assertSessionMissing('error');

        $this->followingRedirects()->get(route('rfp.index', ['units_per_page' => 100, 'per_page' => 100]))->assertOk()->assertSee('First Batch Customer')->assertSee('Second Batch Customer')
            ->assertViewHas('processingRecords', fn ($rows) => $rows->count() === 6 && $rows->every(fn ($row) => $row->rfp_selectable === true));

        $encoded = LtoRecord::where('cs_no', 'ENCODED-001')->firstOrFail();
        $this->put(route('lto.update', $encoded), [...$vehicle,
            'customer' => 'Updated Encoded Customer', 'yana_status' => 'Closed',
        ])->assertSessionHasNoErrors();
        $response = $this->followingRedirects()->get(route('rfp.index', ['units_per_page' => 100, 'per_page' => 100]))->assertOk()->assertSee('Updated Encoded Customer')
            ->assertViewHas('processingRecords', fn ($rows) => $rows->count() === 6
                && $rows->firstWhere('id', $encoded->id)?->rfp_selectable === false);
        $this->assertCheckboxState($response, $encoded, false, true);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Workflow Customer '.Str::uuid(), 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
        ], $overrides));
    }

    private function payload(LtoRecord $record, array $overrides = []): array
    {
        return array_replace([
            'request_type' => 'LTO Registration Fees', 'brand' => $record->brand,
            'from_region' => RfpRates::canonicalArea($record->region), 'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea($record->region)['payee'], 'record_ids' => [$record->id],
        ], $overrides);
    }

    private function assertCheckboxState(TestResponse $response, LtoRecord $record, bool $checked, bool $disabled): void
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $nodes = (new DOMXPath($document))->query('//input[@type="checkbox" and @name="record_ids[]" and @value="'.$record->id.'"]');
        $this->assertSame(1, $nodes->length, 'Each visible vehicle should have one selection checkbox.');
        $checkbox = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $checkbox);
        $this->assertSame($checked, $checkbox->hasAttribute('checked'), 'Unexpected selection state for '.$record->cs_no);
        $this->assertSame($disabled, $checkbox->hasAttribute('disabled'), 'Unexpected availability for '.$record->cs_no);
    }

    private function xlsx(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'lto-workflow-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('workflow-vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
