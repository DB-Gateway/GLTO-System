<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::create(2026, 10, 15, 12, 0, 0, 'Asia/Manila'));
    }

    public function test_guests_cannot_access_rfp_pages_or_import_export_endpoints(): void
    {
        $rfp = $this->storedRequest();

        foreach (['rfp.index', 'rfp.create', 'rfp.import'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->get(route('rfp.export', $rfp))->assertRedirect(route('login'));
        $this->post(route('rfp.import.preview'))->assertRedirect(route('login'));
        $this->post(route('rfp.import.store'))->assertRedirect(route('login'));
        $this->post(route('rfp.store'))->assertRedirect(route('login'));
    }

    public function test_index_keeps_request_actions_and_creation_opens_preview_with_edit_details(): void
    {
        $this->actingAs($this->staff());

        $index = $this->followingRedirects()->get(route('rfp.queue'))->assertOk()->assertSee('New Entry')->assertDontSee('+ Short payment RFP')->assertDontSee('+ New RFP');
        $this->assertSame(1, substr_count($index->getContent(), 'href="'.route('lto.create').'"'));
        $this->get(route('rfp.create'))->assertOk()
            ->assertSee('RFP Registration')
            ->assertSee('data-rfp-mode="preview"', false)
            ->assertSee('Edit details')
            ->assertSee('REQUEST FOR PAYMENT')
            ->assertDontSee('id="registrationSwitch"', false);
        $this->get(route('rfp.create', ['type' => 'LTO Fees - Short Payment']))->assertOk()
            ->assertSee('RFP Short payment')
            ->assertSee('data-rfp-mode="preview"', false)
            ->assertSee('Edit details')
            ->assertSee('REQUEST FOR PAYMENT')
            ->assertDontSee('id="registrationSwitch"', false);
        $this->get(route('rfp.import'))->assertOk()->assertSee('PDF');
    }

    public function test_creation_ajax_request_returns_json_for_realtime_unit_and_rate_updates_without_page_reload(): void
    {
        $this->actingAs($this->staff());
        $record = $this->record(['brand' => 'HONDA', 'region' => 'NCR']);

        $response = $this->getJson(route('rfp.create', [
            'type' => 'LTO Registration Fees',
            'region' => 'NCR',
            'brand' => 'HONDA',
        ]));

        $response->assertOk()
            ->assertJsonStructure([
                'region', 'brand', 'request_type', 'area_rate', 'processors',
                'suggested_series_code', 'suggested_rfp_number', 'eligible_record_count',
                'from_department', 'units_html',
            ])
            ->assertJson([
                'region' => 'NCR',
                'brand' => 'HONDA',
                'from_department' => 'LTO NCR Department',
            ]);

        $this->assertStringContainsString($record->cs_no, $response->json('units_html'));
    }

    public function test_unknown_area_filter_returns_an_empty_list_without_a_server_error(): void
    {
        $this->storedRequest();
        $this->actingAs($this->staff())->followingRedirects()->get(route('rfp.index', ['from_region' => 'UNKNOWN']))
            ->assertOk()->assertViewHas('rfps', fn ($rfps) => $rfps->isEmpty());
    }

    public function test_registration_recalculates_amount_and_series_and_ignores_approval_fields(): void
    {
        $staff = $this->staff();
        $other = User::factory()->create();
        $record = $this->record();

        $this->actingAs($staff)->post(route('rfp.store'), $this->registrationPayload($record, [
            'total_amount' => 1, 'amount_in_words' => 'ONE',
            'status' => 'Approved', 'approved_by' => $other->id, 'requested_by' => $other->id,
            'approved_date' => '2026-10-01',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('Hon NCR 10 001 26', $rfp->request_series_code);
        $this->assertSame('7216.00', $rfp->total_amount);
        $this->assertSame('SEVEN THOUSAND TWO HUNDRED SIXTEEN PESOS', $rfp->amount_in_words);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->status);
        $this->assertSame($staff->id, $rfp->requested_by);
        $this->assertNull($rfp->approved_by);
        $this->assertNull($rfp->approved_date);
        $this->assertSame('2026-10-15', $rfp->requested_date->format('Y-m-d'));
        $this->assertSame('7216.00', $rfp->items()->sole()->amount);
        $this->assertSame($record->id, $rfp->items()->sole()->lto_record_id);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertSame($rfp->request_series_code, $record->fresh()->request_series_code);
    }

    public function test_registration_accepts_legacy_area_aliases_and_uses_the_canonical_schedule(): void
    {
        $record = $this->record(['region' => 'SABELA', 'plate_ending_fee' => 0]);
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record, [
            'from_region' => 'ISABELA', 'check_pay_to' => 'LTO ISABELA DEPARTMENT',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('ISABELA', $rfp->from_region);
        $this->assertSame('Hon ISA 10 001 26', $rfp->request_series_code);
        $this->assertSame('7216.00', $rfp->total_amount);
    }

    public function test_series_increment_and_reset_for_a_different_area_or_month(): void
    {
        $this->actingAs($this->staff());
        $cases = [
            ['NCR', '2026-10-15', 'Hon NCR 10 001 26'],
            ['NCR', '2026-10-16', 'Hon NCR 10 002 26'],
            ['SOUTH LUZON', '2026-10-15', 'Hon SL 10 001 26'],
            ['NCR', '2026-11-01', 'Hon NCR 11 001 26'],
        ];

        foreach ($cases as [$region, $date, $expected]) {
            $record = $this->record(['region' => $region]);
            $this->post(route('rfp.store'), $this->registrationPayload($record, [
                'requested_date' => $date,
            ]))->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($expected, PaymentRequest::latest('id')->first()->request_series_code);
        }
    }

    public function test_series_preview_does_not_consume_the_next_number(): void
    {
        $this->actingAs($this->staff());
        $query = ['brand' => 'HONDA', 'from_region' => 'NCR', 'requested_date' => '2026-10-15'];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->getJson(route('rfp.series', $query))->assertOk()
                ->assertJson(['request_series_code' => 'Hon NCR 10 001 26']);
        }
        $record = $this->record();
        $this->post(route('rfp.store'), $this->registrationPayload($record))->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 001 26', PaymentRequest::sole()->request_series_code);
        $this->getJson(route('rfp.series', $query))->assertOk()
            ->assertJson(['request_series_code' => 'Hon NCR 10 002 26']);
    }

    public function test_default_request_date_uses_manila_when_the_utc_day_is_different(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 14, 18, 0, 0, 'UTC'));
        $record = $this->record();

        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record))
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-15', PaymentRequest::sole()->requested_date->format('Y-m-d'));
    }

    public function test_short_payment_uses_three_area_fees_and_refuses_a_second_pending_request(): void
    {
        $record = $this->record([
            'status' => 'Completed', 'plate_assignment' => 'ABC 1237',
            'plate_ending_fee' => 8000, 'short_payment_amount' => 1750.25,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-'.uniqid(),
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now()->toDateString(),
            'total_amount' => 800.00,
            'status' => 'Closed',
            'requested_by' => $this->staff()->id,
        ]);
        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Reg: '.$record->model,
            'amount' => 800.00,
        ]);
        $item->registrationDocuments()->createMany([
            ['document_type' => 'official_receipt', 'disk' => 'local', 'path' => 'or.pdf', 'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => $this->staff()->id],
            ['document_type' => 'certificate_of_registration', 'disk' => 'local', 'path' => 'cr.pdf', 'original_name' => 'cr.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => $this->staff()->id],
        ]);

        $payload = $this->registrationPayload($record, [
            'request_type' => 'LTO Fees - Short Payment',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => 'YSMAEL GUERRERO',
            'short_payments' => [
                [
                    'lto_record_id' => $record->id,
                    'item_name' => 'Plate Ending',
                    'plate_number' => 'ABC 1237',
                    'plate_ending_rule' => 'plate ending 8k pesos for 7 and 8',
                    'amount' => '8000.00',
                    'item_description' => 'Plate Ending - CS '.$record->cs_no,
                ],
            ],
        ]);

        $this->actingAs($this->staff())->post(route('rfp.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirect();
        $shortPayment = PaymentRequest::where('request_type', 'LTO Fees - Short Payment')->sole();
        $this->assertSame('LTO NCR Department', $shortPayment->rate_snapshot['from_department']);
        $this->assertSame('YSMAEL GUERRERO', $shortPayment->check_pay_to);
        $this->assertSame('YSMAEL GUERRERO', $shortPayment->liaison_officer);
        $this->assertSame('8000.00', (string) $shortPayment->total_amount);
        $this->assertSame('For Short Payment', $record->fresh()->status);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $record->fresh()->short_payment_status);

        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors();
        $this->assertSame(1, PaymentRequest::where('request_type', 'LTO Fees - Short Payment')->count());
    }

    #[DataProvider('invalidRegistrationFields')]
    public function test_registration_rejects_invalid_fields_without_changing_units(array $changes, string $error): void
    {
        $record = $this->record();
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record, $changes))
            ->assertSessionHasErrors($error);

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Released', $record->fresh()->status);
    }

    public static function invalidRegistrationFields(): array
    {
        return [
            'invalid type' => [['request_type' => 'Unrecognized request'], 'request_type'],
            'invalid payee' => [['check_pay_to' => 'Unlisted Person'], 'check_pay_to'],
            'invalid payment mode' => [['payment_mode' => 'Unknown'], 'payment_mode'],
            'invalid date' => [['requested_date' => '2026-02-30'], 'requested_date'],
            'relative date' => [['requested_date' => 'tomorrow'], 'requested_date'],
            'missing brand' => [['brand' => ''], 'brand'],
            'unknown area' => [['from_region' => 'UNKNOWN'], 'from_region'],
        ];
    }

    #[DataProvider('mismatchedRecordFields')]
    public function test_registration_rejects_units_outside_the_selected_brand_or_area(array $changes): void
    {
        $record = $this->record($changes);
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record, [
            'brand' => 'HONDA', 'from_region' => 'NCR',
        ]))->assertSessionHasErrors();

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Released', $record->fresh()->status);
    }

    public static function mismatchedRecordFields(): array
    {
        return [
            'different brand' => [['brand' => 'TOYOTA']],
            'different area' => [['region' => 'SOUTH LUZON']],
        ];
    }

    public function test_duplicate_unit_ids_cannot_charge_the_same_vehicle_twice(): void
    {
        $record = $this->record();
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record, [
            'record_ids' => [$record->id, $record->id],
        ]))->assertSessionHasErrors();

        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_active_registration_cannot_be_requested_twice_even_if_a_unit_status_is_reset(): void
    {
        $record = $this->record();
        $payload = $this->registrationPayload($record);
        $this->actingAs($this->staff())->post(route('rfp.store'), $payload)->assertSessionHasNoErrors();
        $record->update(['status' => 'Released']);

        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors();
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('payment_request_items', 1);
    }

    public function test_a_deleted_request_does_not_reuse_a_reserved_series_number(): void
    {
        $this->actingAs($this->staff());
        $this->post(route('rfp.store'), $this->registrationPayload($this->record()))->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 001 26', PaymentRequest::sole()->request_series_code);
        PaymentRequest::sole()->delete();

        $this->post(route('rfp.store'), $this->registrationPayload($this->record()))->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 002 26', PaymentRequest::sole()->request_series_code);
        $this->assertSame('RFP-2026-10-0002', PaymentRequest::sole()->rfp_number);
    }

    public function test_array_area_input_is_a_validation_error_without_a_server_error(): void
    {
        $record = $this->record();
        $this->actingAs($this->staff())->from(route('rfp.create'))->post(route('rfp.store'), $this->registrationPayload($record, [
            'from_region' => ['NCR'],
        ]))->assertRedirect(route('rfp.create'))->assertSessionHasErrors('from_region');
        $this->get(route('rfp.create'))->assertOk();

        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_export_is_a_real_pdf_and_import_preview_does_not_save_a_request(): void
    {
        $rfp = $this->storedRequest();
        $this->actingAs($this->staff());
        $response = $this->get(route('rfp.export', $rfp))->assertOk()->assertHeader('content-type', 'application/pdf');
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('%%EOF', $pdf);

        $path = tempnam(sys_get_temp_dir(), 'rfp-test-');
        try {
            file_put_contents($path, $pdf);
            $draft = app(RfpPdf::class)->parse($path);
        } finally {
            unlink($path);
        }
        $this->assertSame('HONDA', $draft['brand']);
        $this->assertSame('NCR', $draft['from_region']);
        $this->assertEquals(35808.72, $draft['items'][0]['amount']);

        $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('gateway-rfp.pdf', $pdf),
        ])->assertOk()->assertViewHas('draft');
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('payment_request_items', 1);
    }

    public function test_import_creates_reviewed_account_rows_with_fresh_series_and_recomputed_amounts(): void
    {
        $staff = $this->staff();
        $source = $this->storedRequest(['request_series_code' => 'Hon NCR 10 009 26']);
        $payload = [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'requested_date' => '2026-10-15', 'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'request_series_code' => 'FORGED SERIES', 'source_reference' => $source->request_series_code,
            'total_amount' => 1, 'amount_in_words' => 'FORGED AMOUNT', 'status' => 'Approved',
            'approved_by' => $staff->id, 'approved_date' => '2026-10-15', 'requested_by' => 999999,
            'purpose' => 'Reviewed imported check request',
            'items' => [
                ['account_number' => '6100', 'item_description' => 'PNP and miscellaneous fees', 'amount' => '1000.25', 'lto_record_id' => 999999],
                ['account_number' => '6200', 'item_description' => 'Registration processing', 'amount' => '250.50'],
            ],
        ];

        $this->actingAs($staff)->post(route('rfp.import.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::latest('id')->first();
        $this->assertNotSame($source->id, $rfp->id);
        $this->assertSame('Hon NCR 10 010 26', $rfp->request_series_code);
        $this->assertNotSame('FORGED SERIES', $rfp->request_series_code);
        $this->assertSame('1250.75', $rfp->total_amount);
        $this->assertSame('ONE THOUSAND TWO HUNDRED FIFTY AND 75/100 PESOS', $rfp->amount_in_words);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->status);
        $this->assertSame($staff->id, $rfp->requested_by);
        $this->assertNull($rfp->approved_by);
        $this->assertNull($rfp->approved_date);
        $this->assertSame($source->request_series_code, $rfp->source_reference);
        $this->assertCount(2, $rfp->items);
        $this->assertTrue($rfp->items->every(fn ($item) => $item->lto_record_id === null));
        $this->assertSame(['6100', '6200'], $rfp->items->pluck('account_number')->all());
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_unit_snapshot_and_batch_survive_pdf_export_import_and_export_again(): void
    {
        $snapshot = [
            'brand' => 'HONDA', 'branch' => 'Gateway NCR', 'customer' => 'Original Customer',
            'cs_no' => 'SNAP-CS-001', 'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'model' => 'CITY 1.5 RS CVT', 'plate_assignment' => 'ABC 1237', 'plate_ending_request' => '7',
        ];
        $source = $this->storedRequest(['batch_no' => 'BATCH-PDF-017']);
        $source->items()->sole()->update(['unit_snapshot' => $snapshot]);
        $this->actingAs($this->staff());

        $draft = $this->parseExport($source);
        $this->assertSame('BATCH-PDF-017', $draft['batch_no']);
        $this->assertEquals($snapshot, $draft['items'][0]['unit_snapshot']);
        $this->post(route('rfp.import.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();

        $imported = PaymentRequest::latest('id')->first();
        $this->assertSame('BATCH-PDF-017', $imported->batch_no);
        $this->assertEquals($snapshot, $imported->items()->sole()->unit_snapshot);
        $this->assertNull($imported->items()->sole()->lto_record_id);
        $exportedAgain = $this->parseExport($imported);
        $this->assertSame('BATCH-PDF-017', $exportedAgain['batch_no']);
        $this->assertEquals($snapshot, $exportedAgain['items'][0]['unit_snapshot']);
    }

    public function test_saved_vehicle_snapshot_remains_stable_after_the_linked_vehicle_is_edited(): void
    {
        $record = $this->record(['customer' => 'Original Customer', 'engine_no' => 'ENGINE-ORIGINAL']);
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record))
            ->assertSessionHasNoErrors();
        $record->update(['customer' => 'Changed Customer', 'engine_no' => 'ENGINE-CHANGED']);

        $draft = $this->parseExport(PaymentRequest::sole());
        $this->assertSame('Original Customer', $draft['items'][0]['unit_snapshot']['customer']);
        $this->assertSame('ENGINE-ORIGINAL', $draft['items'][0]['unit_snapshot']['engine_no']);
    }

    public function test_deleting_a_linked_vehicle_keeps_the_saved_rfp_item_snapshot_and_total(): void
    {
        $record = $this->record(['customer' => 'Preserved Customer', 'engine_no' => 'ENGINE-PRESERVED']);
        $this->actingAs($this->staff())->post(route('rfp.store'), $this->registrationPayload($record))
            ->assertSessionHasNoErrors();
        $rfp = PaymentRequest::sole();
        $itemId = $rfp->items()->sole()->id;

        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active']))
            ->delete(route('lto.destroy', $record))->assertRedirect(route('lto.index'));

        $item = $rfp->items()->sole();
        $this->assertSame($itemId, $item->id);
        $this->assertNull($item->lto_record_id);
        $this->assertSame('Preserved Customer', $item->unit_snapshot['customer']);
        $this->assertSame('7216.00', $item->amount);
        $this->assertSame('7216.00', $rfp->fresh()->total_amount);
        $draft = $this->parseExport($rfp->fresh());
        $this->assertSame('ENGINE-PRESERVED', $draft['items'][0]['unit_snapshot']['engine_no']);
    }

    public function test_import_rejects_malformed_files_and_oversized_uploads(): void
    {
        $this->actingAs($this->staff());

        foreach ([
            UploadedFile::fake()->createWithContent('invalid.pdf', 'This is not a PDF.'),
            UploadedFile::fake()->createWithContent('invalid.pdf', "%PDF-1.4\nBroken document\n%%EOF"),
            UploadedFile::fake()->create('too-large.pdf', 10241, 'application/pdf'),
        ] as $file) {
            $this->post(route('rfp.import.preview'), ['pdf_file' => $file])->assertSessionHasErrors('pdf_file');
        }

        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_import_requires_valid_account_rows_and_never_saves_a_partial_request(): void
    {
        $this->actingAs($this->staff())->post(route('rfp.import.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'items' => [['account_number' => '6100', 'item_description' => '', 'amount' => '-1']],
        ])->assertSessionHasErrors();

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
    }

    #[DataProvider('malformedImportedRows')]
    public function test_import_validation_returns_to_the_get_page_and_preserves_reviewed_values(array $badRow): void
    {
        $this->actingAs($this->staff())->from(route('rfp.import.preview'))->post(route('rfp.import.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'batch_no' => 'REVIEW-BATCH-022',
            'items' => [
                ['account_number' => '6100', 'item_description' => 'Valid reviewed registration', 'amount' => '100.25'],
                $badRow,
            ],
        ])->assertRedirect(route('rfp.import'))->assertSessionHasErrors();

        $this->get(route('rfp.import'))->assertOk()->assertSee('REVIEW-BATCH-022')->assertSee('Valid reviewed registration');
        $this->assertDatabaseEmpty('payment_requests');
    }

    public static function malformedImportedRows(): array
    {
        return [
            'array amount' => [['account_number' => '6200', 'item_description' => 'Invalid amount', 'amount' => ['100']]],
            'array description' => [['account_number' => '6200', 'item_description' => ['Invalid description'], 'amount' => '100']],
            'nested snapshot' => [['item_description' => 'Invalid snapshot', 'amount' => '100', 'unit_snapshot' => ['customer' => ['nested']]]],
            'scalar row' => [['bad_field' => ['nested']]],
        ];
    }

    public function test_import_preview_validation_returns_to_a_get_page_with_reviewed_input(): void
    {
        $this->actingAs($this->staff())->from(route('rfp.import.preview'))->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('invalid.pdf', 'Invalid PDF'),
            'brand' => 'HONDA', 'from_region' => 'NCR', 'batch_no' => 'REVIEW-BATCH-023',
            'items' => [['item_description' => 'Previously reviewed row', 'amount' => '100']],
        ])->assertRedirect(route('rfp.import'))->assertSessionHasErrors('pdf_file');

        $this->get(route('rfp.import'))->assertOk()->assertSee('REVIEW-BATCH-023')->assertSee('Previously reviewed row');
    }

    public function test_import_json_preserves_all_rows_beyond_ordinary_form_input_limits(): void
    {
        $items = array_map(fn ($number) => [
            'account_number' => (string) (6000 + $number), 'item_description' => 'Imported line '.$number,
            'amount' => '1.25',
        ], range(1, 501));
        $items[500]['unit_snapshot'] = ['cs_no' => 'CS-LAST', 'engine_no' => 'ENGINE-LAST'];

        $this->actingAs($this->staff())->post(route('rfp.import.store'), [
            ...$this->importHeader(), 'items_json' => json_encode($items), 'item_count' => 501,
            'items' => [['item_description' => 'Truncated browser fields', 'amount' => '9999']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame(501, $rfp->items()->count());
        $this->assertSame('626.25', $rfp->total_amount);
        $last = $rfp->items()->latest('id')->first();
        $this->assertSame('Imported line 501', $last->item_description);
        $this->assertSame('ENGINE-LAST', $last->unit_snapshot['engine_no']);
    }

    public function test_import_row_count_mismatch_and_malformed_json_refuse_partial_saves(): void
    {
        $this->actingAs($this->staff());
        $validRow = ['item_description' => 'Reviewed row', 'amount' => '100'];

        foreach ([
            ['items' => [$validRow], 'item_count' => 2],
            ['items_json' => json_encode([$validRow]), 'item_count' => 2],
            ['items_json' => '[broken', 'item_count' => 1],
        ] as $changes) {
            $this->post(route('rfp.import.store'), [...$this->importHeader(), ...$changes])
                ->assertRedirect(route('rfp.import'))->assertSessionHasErrors('items');
            $this->assertDatabaseEmpty('payment_requests');
        }
    }

    #[DataProvider('invalidJsonImportedRows')]
    public function test_json_import_still_validates_amounts_and_snapshot_fields(array $row): void
    {
        $this->actingAs($this->staff())->post(route('rfp.import.store'), [
            ...$this->importHeader(), 'items_json' => json_encode([$row]), 'item_count' => 1,
        ])->assertRedirect(route('rfp.import'))->assertSessionHasErrors();

        $this->assertDatabaseEmpty('payment_requests');
    }

    public static function invalidJsonImportedRows(): array
    {
        return [
            'negative amount' => [['item_description' => 'Invalid amount', 'amount' => '-1']],
            'fractional cent' => [['item_description' => 'Invalid amount', 'amount' => '1.001']],
            'unknown snapshot field' => [['item_description' => 'Invalid snapshot', 'amount' => '100', 'unit_snapshot' => ['id' => '999']]],
            'nested snapshot value' => [['item_description' => 'Invalid snapshot', 'amount' => '100', 'unit_snapshot' => ['customer' => ['nested']]]],
        ];
    }

    public function test_import_without_javascript_can_submit_an_empty_json_field_and_normal_rows(): void
    {
        $this->actingAs($this->staff())->post(route('rfp.import.store'), [
            ...$this->importHeader(), 'items_json' => '', 'item_count' => 1,
            'items' => [['item_description' => 'Ordinary form row', 'amount' => '100.25']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('100.25', PaymentRequest::sole()->total_amount);
    }

    public function test_unit_already_requested_but_not_approved_does_not_appear_in_registration_units_table(): void
    {
        $this->actingAs($this->staff());
        $pendingUnit = $this->record(['cs_no' => 'CS-PENDING-001', 'brand' => 'HONDA', 'region' => 'NCR']);
        $availableUnit = $this->record(['cs_no' => 'CS-AVAILABLE-002', 'brand' => 'HONDA', 'region' => 'NCR']);

        // Submit RFP for pendingUnit
        $this->post(route('rfp.store'), $this->registrationPayload($pendingUnit))->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->status);

        // When visiting rfp.create, pendingUnit must NOT appear in availableRecords or in the HTML table
        $response = $this->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR']));
        $response->assertOk();
        $response->assertViewHas('availableRecords', function ($records) use ($pendingUnit, $availableUnit) {
            return ! $records->contains('id', $pendingUnit->id)
                && $records->contains('id', $availableUnit->id);
        });
        $response->assertDontSee('CS-PENDING-001');
        $response->assertSee('CS-AVAILABLE-002');

        // Also verify JSON AJAX loadUnits request
        $ajaxResponse = $this->getJson(route('rfp.create', [
            'type' => 'LTO Registration Fees',
            'region' => 'NCR',
            'brand' => 'HONDA',
        ]));
        $ajaxResponse->assertOk();
        $this->assertStringNotContainsString('CS-PENDING-001', $ajaxResponse->json('units_html'));
        $this->assertStringContainsString('CS-AVAILABLE-002', $ajaxResponse->json('units_html'));
    }

    public function test_rfp_show_document_syncs_with_create_layout_and_optional_account_rows(): void
    {
        $this->actingAs($this->staff());
        $unit = $this->record(['cs_no' => 'CS-SYNC-001', 'brand' => 'HONDA', 'region' => 'NCR']);

        // 1. Submit RFP with completely blank account rows (not required)
        $this->post(route('rfp.store'), $this->registrationPayload($unit, [
            'accounts' => [
                ['account_no' => '', 'description' => '', 'amount' => ''],
                ['account_no' => '', 'description' => '', 'amount' => ''],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::latest('id')->first();
        $show = $this->get(route('rfp.show', $rfp))->assertOk();
        $show->assertSee('LTO NCR DEPARTMENT')
            ->assertSee('PNP &amp; MISC &amp; LTO', false)
            ->assertSee('1 VEHICLES HONDA')
            ->assertSee('NEW PROCESS REQUEST')
            ->assertSee('GATEWAY LIAISON')
            ->assertSee('AUGUSTO CEASAR CRUZ')
            ->assertDontSee('LTO. REHISTRO PH')
            ->assertDontSee('RE / PURPOSE')
            ->assertDontSee('BRAND / REQUEST TYPE')
            ->assertDontSee('PAYMENT MODE / CHANNEL')
            ->assertDontSee('LIAISON OFFICER')
            ->assertDontSee('Registration: CITY 1.5 RS CVT');
    }

    public function test_gateway_liaison_channel_omits_rehistro_ph_and_displays_liaison_officer(): void
    {
        $this->actingAs($this->staff());
        $unit = $this->record(['cs_no' => 'CS-GW-001', 'brand' => 'HONDA', 'region' => 'NCR']);

        $this->post(route('rfp.store'), $this->registrationPayload($unit, [
            'processing_channel' => 'Rehistro PH',
            'check_pay_to' => 'RICHARD AYSON',
            'from_department' => 'LTO CEBU Department',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::latest('id')->first();
        $this->assertSame('Gateway Liason', $rfp->rate_snapshot['processing_channel'] ?? null);
        $this->assertSame('RICHARD AYSON', $rfp->liaison_officer);
        $this->assertSame('RICHARD AYSON', $rfp->check_pay_to);
        $this->assertSame('LTO CEBU Department', $rfp->rate_snapshot['from_department']);

        $show = $this->get(route('rfp.show', $rfp))->assertOk();
        $show->assertSee('GATEWAY LIAISON')
            ->assertSee('LTO CEBU DEPARTMENT')
            ->assertSee('RICHARD AYSON')
            ->assertDontSee('LTO. REHISTRO PH')
            ->assertDontSee('REHISTRO PH CHARGE');

        $pdfHtml = view('rfp.pdf', app(RfpPdf::class)->viewData($rfp))->render();
        $this->assertStringContainsString('GATEWAY LIAISON', $pdfHtml);
        $this->assertStringContainsString('RICHARD AYSON', $pdfHtml);
        $this->assertStringContainsString('LTO CEBU DEPARTMENT', $pdfHtml);
        $this->assertStringNotContainsString('LTO. REHISTRO PH', $pdfHtml);
    }

    public function test_registration_payee_dropdown_does_not_offer_others(): void
    {
        $staff = $this->staff();
        $staff->update(['region' => 'NCR']);
        $this->actingAs($staff);

        $create = $this->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR']))->assertOk();
        $create->assertSee('<label for="checkPayTo">Payee', false)
            ->assertDontSee('<option value="Others"', false)
            ->assertDontSee('Processing Channel')
            ->assertDontSee('<label for="liaisonOfficerSelect">', false);
    }

    public function test_rehistro_ph_payee_does_not_add_a_separate_charge(): void
    {
        $this->actingAs($this->staff());
        $unit = $this->record(['cs_no' => 'CS-REH-001', 'brand' => 'HONDA', 'region' => 'NCR']);
        $expectedTotal = 7276.00; // 5817 LTO + 60 convenience + 1399 service

        $this->post(route('rfp.store'), $this->registrationPayload($unit, [
            'processing_channel' => 'Gateway Liason',
            'check_pay_to' => 'REHISTRO PH',
            'rehistro_charge' => '750.00',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::latest('id')->first();
        $this->assertSame('Rehistro PH', $rfp->rate_snapshot['processing_channel'] ?? null);
        $this->assertEquals(0.0, (float) ($rfp->rate_snapshot['rehistro_charge'] ?? 0));
        $this->assertEquals($expectedTotal, (float) $rfp->total_amount);

        // A stale or manually submitted extra charge must not create an item.
        $chargeItem = $rfp->items->firstWhere('item_description', 'Rehistro PH');
        $this->assertNull($chargeItem);

        $show = $this->get(route('rfp.show', $rfp))->assertOk();
        $show->assertSee('REHISTRO PH')
            ->assertDontSee('750.00')
            ->assertSee('7,276.00')
            ->assertDontSee('LTO. REHISTRO PH')
            ->assertDontSee('REHISTRO PH CHARGE')
            ->assertDontSee('GATEWAY LIAISON');

        $pdfHtml = view('rfp.pdf', app(RfpPdf::class)->viewData($rfp))->render();
        $this->assertStringContainsString('REHISTRO PH', $pdfHtml);
        $this->assertStringNotContainsString('750.00', $pdfHtml);
        $this->assertStringContainsString('7,276.00', $pdfHtml);
        $this->assertStringNotContainsString('LTO. REHISTRO PH', $pdfHtml);
        $this->assertStringNotContainsString('REHISTRO PH CHARGE', $pdfHtml);
        $this->assertStringNotContainsString('GATEWAY LIAISON', $pdfHtml);
    }

    public function test_voucher_branding_and_repeating_watermark_are_shared_by_preview_and_print_views(): void
    {
        $this->actingAs($this->staff());
        $unit = $this->record(['cs_no' => 'CS-BRAND-001', 'brand' => 'HONDA', 'region' => 'NCR']);

        // 1. In create preview
        $create = $this->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR']))->assertOk();
        $create->assertSee('images/no-bg-gateway-logo-black.png')
            ->assertSee('images/gateway-logo.png')
            ->assertSee('REQUEST FOR PAYMENT')
            ->assertDontSee('<h2>GATEWAY GROUP</h2>', false)
            ->assertSee('class="rfp-security-watermark"', false)
            ->assertDontSee('rfp-watermark-circle', false)
            ->assertDontSee('class="rfp-brand-badge"', false);

        // 2. In show view
        $this->post(route('rfp.store'), $this->registrationPayload($unit))->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::latest('id')->first();
        $show = $this->get(route('rfp.show', $rfp))->assertOk();
        $show->assertSee('images/no-bg-gateway-logo-black.png')
            ->assertSee('images/gateway-logo.png')
            ->assertSee('REQUEST FOR PAYMENT')
            ->assertDontSee('<h2>GATEWAY GROUP</h2>', false)
            ->assertSee('class="rfp-security-watermark"', false)
            ->assertDontSee('rfp-watermark-circle', false)
            ->assertDontSee('class="rfp-brand-badge"', false);

        // 3. In PDF view
        $viewData = app(RfpPdf::class)->viewData($rfp);
        $this->assertSame(
            'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/no-bg-gateway-logo-black.png'))),
            $viewData['watermark'],
        );
        $pdfHtml = view('rfp.pdf', $viewData)->render();
        $this->assertStringContainsString('REQUEST FOR PAYMENT', $pdfHtml);
        $this->assertStringNotContainsString('GATEWAY GROUP', $pdfHtml);
        $this->assertStringContainsString('class="rfp-security-watermark watermark"', $pdfHtml);
        $this->assertStringNotContainsString('watermark-circle', $pdfHtml);
        $this->assertStringNotContainsString('class="logo-frame"', $pdfHtml);

        $browserHtml = view('rfp.print', ['rfp' => $rfp])->render();
        $this->assertStringContainsString('class="rfp-security-watermark page-watermark"', $browserHtml);
        $this->assertStringNotContainsString('watermark-circle', $browserHtml);
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active']);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'RFP Test Customer', 'cs_no' => (string) Str::uuid(), 'status' => 'Released',
            'lto_fee' => 5817.18, 'pnp_fee' => 200, 'misc_fee' => 670, 'plate_ending_fee' => 5000,
        ], $overrides));
    }

    private function registrationPayload(LtoRecord $record, array $overrides = []): array
    {
        return array_replace([
            'request_type' => 'LTO Registration Fees', 'brand' => $record->brand,
            'from_region' => RfpRates::canonicalArea($record->region), 'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea($record->region)['payee'], 'record_ids' => [$record->id],
        ], $overrides);
    }

    private function storedRequest(array $overrides = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'RFP-2026-10-0001', 'request_series_code' => 'Hon NCR 10 001 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_date' => '2026-10-15', 'total_amount' => 35808.72,
            'amount_in_words' => RfpRates::amountInWords('35808.72'), 'purpose' => 'PNP & MISC & LTO for 4 units HONDA',
        ], $overrides));
        $rfp->items()->create(['lto_record_id' => null, 'account_number' => '6100', 'item_description' => 'Registration fees', 'amount' => 35808.72]);

        return $rfp;
    }

    private function parseExport(PaymentRequest $rfp): array
    {
        $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $path = tempnam(sys_get_temp_dir(), 'rfp-test-');
        try {
            file_put_contents($path, $pdf);

            return app(RfpPdf::class)->parse($path);
        } finally {
            unlink($path);
        }
    }

    private function importHeader(): array
    {
        return [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
        ];
    }
}
