<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ShortPaymentParticularsTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_table_bulk_short_payment_accepts_multiple_confirmed_units_in_the_same_group(): void
    {
        [$first, $second] = $this->confirmedUnits();
        foreach ([$first, $second] as $unit) {
            $unit->update(['status' => 'Closed', 'yana_status' => 'Closed']);
        }
        $html = $this->get(route('lto.index'))->assertOk()->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($dom);
        $this->assertSame(2, $xpath->query('//input[@data-unit-select and @data-compose-type="short_payment" and not(@disabled)]')->length);
        foreach ([$first, $second] as $unit) {
            $box = $xpath->query('//input[@data-unit-select and @value="'.$unit->id.'"]')->item(0);
            $this->assertNotNull($box);
            $this->assertSame('false', $box->getAttribute('data-registration-selectable'));
            $this->assertSame('true', $box->getAttribute('data-short-payment-selectable'));
            $this->assertSame('HONDA MAKATI', $box->getAttribute('data-branch'));
        }
        $this->get(route('lto.index', [
            'compose_type' => 'short_payment', 'record_ids' => [$first->id, $second->id],
        ]))->assertOk()->assertViewHas('requestComposer', fn ($composer) => $composer['type'] === LtoRequestWorkflow::SHORT_PAYMENT
            && $composer['records']->modelKeys() === [$first->id, $second->id]
            && $composer['branch'] === 'HONDA MAKATI');
    }

    #[DataProvider('mismatchedUnitGroups')]
    public function test_short_payment_rejects_mixed_groups_when_opening_previewing_and_saving(array $overrides): void
    {
        [$first, $second, $source] = $this->confirmedUnits();
        $second->update($overrides);
        $ids = [$first->id, $second->id];
        $rows = array_map(fn ($id) => ['lto_record_id' => $id, 'item_name' => 'Fees & Penalties', 'amount' => '100.00'], $ids);
        $payload = [...$this->payload([$first, $second], $rows), 'source_rfp_id' => $source->id];

        $this->get(route('lto.index', ['compose_type' => 'short_payment', 'record_ids' => $ids]))
            ->assertSessionHasErrors('record_ids');
        $this->withSession(['_old_input' => []])->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => $ids]))
            ->assertRedirect(route('lto.index'))->assertSessionHasErrors('record_ids');
        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            $this->post(route($route), $payload)->assertSessionHasErrors('record_ids');
        }
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function mismatchedUnitGroups(): array
    {
        return [
            'different branch' => [['branch' => 'HONDA ALABANG']],
            'different brand' => [['brand' => 'MG']],
            'different area' => [['region' => 'CEBU']],
        ];
    }

    public function test_manual_short_payment_rows_survive_preview_and_are_saved_against_the_correct_vehicles(): void
    {
        [$feesUnit, $plateUnit, $registration] = $this->confirmedUnits();
        $payload = $this->payload([$feesUnit, $plateUnit], [
            $feesUnit->id => ['item_name' => 'Fees & Penalties', 'amount' => '1250.25', 'lto_record_id' => $feesUnit->id,
                'plate_number' => 'IGNORED 123'],
            $plateUnit->id => ['item_name' => 'Plate Ending', 'amount' => '2345.67', 'lto_record_id' => $plateUnit->id,
                'plate_number' => 'ABC 1234', 'item_description' => 'Customer plate ending request'],
        ]);
        $response = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $token = $query['draft'];

        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['short_payments'][$feesUnit->id]['item_description'] === 'Fees & Penalties'
                && $draft['short_payments'][$feesUnit->id]['plate_number'] === null
                && $draft['short_payments'][$plateUnit->id]['plate_number'] === 'ABC 1234'
                && $draft['short_payments'][$plateUnit->id]['amount'] === '2345.67')
            ->assertSee('ABC 1234');
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('payment_request_sequences');

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token, 'source_rfp_id' => $registration->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('3595.92', $rfp->total_amount);
        $this->assertSame('1250.25', $feesUnit->fresh()->short_payment_amount);
        $this->assertSame('2345.67', $plateUnit->fresh()->short_payment_amount);
        $this->assertSame('2345.67', $plateUnit->fresh()->plate_ending_fee);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id, 'lto_record_id' => $feesUnit->id,
            'short_type' => 'Fees & Penalties', 'plate_number' => null, 'item_description' => 'Fees & Penalties', 'amount' => 1250.25,
        ]);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id, 'lto_record_id' => $plateUnit->id,
            'short_type' => 'Plate Ending', 'plate_number' => 'ABC 1234', 'amount' => 2345.67,
        ]);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('ABC 1234')->assertSee('Fees &amp; Penalties', false);
        $browserPrint = view('rfp.print', ['rfp' => $rfp->fresh()])->render();
        foreach (['ABC 1234', 'Fees &amp; Penalties', '1,250.25', '2,345.67', '3,595.92'] as $value) {
            $this->assertStringContainsString($value, $browserPrint);
        }
        $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $pages = (new Parser)->parseContent($pdf)->getPages();
        $this->assertCount(2, $pages);
        foreach (['Short Type', 'Plate Number', 'Fees & Penalties', 'Plate Ending', 'ABC 1234', '1,250.25', '2,345.67', '3,595.92'] as $value) {
            $this->assertStringContainsString($value, $pages[1]->getText());
        }
    }

    #[DataProvider('invalidRows')]
    public function test_bad_short_payment_entries_are_rejected_in_both_preview_and_store(array $rows, string $field): void
    {
        [$unit] = $this->confirmedUnits();
        $payload = $this->payload([$unit], $rows);

        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            $this->post(route($route), $payload)->assertSessionHasErrors($field);
        }

        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('Encoded', $unit->fresh()->status);
    }

    public function test_short_payment_print_pages_keep_later_plate_numbers_and_continuous_item_numbers(): void
    {
        [$unit] = $this->confirmedUnits();
        $rows = array_map(fn ($number) => [
            'item_name' => 'Plate Ending', 'plate_number' => 'ABC '.$number, 'amount' => '100.00',
        ], range(1, 11));
        $this->post(route('rfp.store'), $this->payload([$unit], $rows))->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $browserPrint = view('rfp.print', ['rfp' => $rfp])->render();
        $this->assertSame(2, substr_count($browserPrint, 'Short Payment Items &amp; Particulars'));
        $this->assertStringContainsString('ABC 11', $browserPrint);

        $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->getContent();
        $pages = (new Parser)->parseContent($pdf)->getPages();
        // Two account pages precede the two short-payment particulars pages.
        $this->assertCount(4, $pages);
        $this->assertStringContainsString('ABC 11', $pages[3]->getText());
        $this->assertStringContainsString('11', $pages[3]->getText());
        $this->assertStringContainsString('1,100.00', $pages[3]->getText());
    }

    public static function invalidRows(): array
    {
        $fees = ['item_name' => 'Fees & Penalties', 'amount' => '100.00'];

        return [
            'empty entries' => [[], 'short_payments'],
            'scalar row' => [['malformed'], 'short_payments.0'],
            'missing type' => [[['amount' => '100.00']], 'short_payments.0.item_name'],
            'unknown type' => [[array_replace($fees, ['item_name' => 'Unknown'])], 'short_payments.0.item_name'],
            'missing amount' => [[['item_name' => 'Fees & Penalties']], 'short_payments.0.amount'],
            'zero amount' => [[array_replace($fees, ['amount' => '0'])], 'short_payments.0.amount'],
            'negative amount' => [[array_replace($fees, ['amount' => '-0.01'])], 'short_payments.0.amount'],
            'amount above column limit' => [[array_replace($fees, ['amount' => '100000000'])], 'short_payments.0.amount'],
            'fractional cents' => [[array_replace($fees, ['amount' => '1.005'])], 'short_payments.0.amount'],
            'invalid amount text' => [[array_replace($fees, ['amount' => 'two hundred'])], 'short_payments.0.amount'],
            'missing actual plate' => [[['item_name' => 'Plate Ending', 'amount' => '100']], 'short_payments.0.plate_number'],
            'invalid actual plate' => [[['item_name' => 'Plate Ending', 'amount' => '100', 'plate_number' => '<script>']], 'short_payments.0.plate_number'],
            'unselected vehicle' => [[array_replace($fees, ['lto_record_id' => 999999])], 'short_payments.0.lto_record_id'],
        ];
    }

    public function test_short_payment_draft_requires_items_and_plate_number_is_optional_for_fees(): void
    {
        [$unit] = $this->confirmedUnits();
        $payload = $this->payload([$unit], [['item_name' => 'Fees & Penalties', 'amount' => '100']]);
        $withoutItems = $payload;
        unset($withoutItems['short_payments']);
        $this->post(route('rfp.draft.preview'), $withoutItems)->assertSessionHasErrors('short_payments');
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_multiple_selected_units_require_an_explicit_vehicle_on_each_payment_entry(): void
    {
        [$first, $second] = $this->confirmedUnits();
        $payload = $this->payload([$first, $second], [['item_name' => 'Fees & Penalties', 'amount' => '100']]);

        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasErrors('short_payments.0.lto_record_id');
        $this->post(route('rfp.store'), $payload)->assertSessionHasErrors('short_payments.0.lto_record_id');
        $this->assertDatabaseCount('payment_requests', 1);
    }

    public function test_linked_short_payment_ignores_legacy_registration_payment_tracking(): void
    {
        [$unit, $other, $registration] = $this->confirmedUnits();
        $this->post(route('rfp.store'), [
            ...$this->payload([$unit], [['lto_record_id' => $unit->id, 'item_name' => 'Fees & Penalties', 'amount' => '1250.25']]),
            'source_rfp_id' => $registration->id, 'track_vehicle_paid' => '1',
            'vehicle_paid' => [$unit->id => '0', $other->id => '0'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $short = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('1250.25', $short->total_amount);
        $this->assertCount(1, $short->items);
        $this->assertSame('1250.25', $unit->fresh()->short_payment_amount);
        $this->assertSame('Closed', $registration->fresh()->status);
        $this->get(route('rfp.create', ['type' => LtoRequestWorkflow::SHORT_PAYMENT, 'source_rfp' => $registration->id]))
            ->assertOk()->assertDontSee('name="track_vehicle_paid"', false);
    }

    public function test_existing_short_payment_view_and_pdf_exclude_carried_registration_fees_and_correct_totals(): void
    {
        [$unit, , $registration] = $this->confirmedUnits();
        $short = PaymentRequest::create([
            'rfp_number' => 'LEGACY-SHORT', 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Approved',
            'source_rfp_id' => $registration->id, 'requested_by' => $this->staff->id,
            'total_amount' => 2100.25, 'convenience_fee' => 50,
            'amount_in_words' => RfpRates::amountInWords(2100.25),
            'rate_snapshot' => ['account_rows' => [
                ['description' => 'Fees & Penalties', 'amount' => '1250.25'],
                ['description' => 'Unpaid Registration Fee: CITY', 'amount' => '800.00'],
            ]],
        ]);
        $short->items()->create(['lto_record_id' => $unit->id, 'short_type' => 'Fees & Penalties',
            'item_description' => 'Fees & Penalties', 'amount' => 1250.25]);
        $short->items()->create(['lto_record_id' => $unit->id,
            'item_description' => 'Unpaid Registration Fee: CITY', 'amount' => 800]);

        $this->get(route('rfp.show', $short))->assertOk()
            ->assertDontSee('Unpaid Registration Fee')->assertDontSee('2,100.25')
            ->assertSee('1,300.25')->assertSee('1,250.25')->assertSee('50.00');
        $browserPrint = view('rfp.print', ['rfp' => $short->fresh()])->render();
        $this->assertStringNotContainsString('Unpaid Registration Fee', $browserPrint);
        $this->assertStringContainsString('1,300.25', $browserPrint);
        $this->assertStringNotContainsString('2,100.25', $browserPrint);
        $pdf = $this->get(route('rfp.export', $short))->assertOk()->getContent();
        $pdfText = (new Parser)->parseContent($pdf)->getText();
        $this->assertStringNotContainsString('Unpaid Registration Fee', $pdfText);
        $this->assertStringNotContainsString('2,100.25', $pdfText);
        $this->assertStringContainsString('1,300.25', $pdfText);
        $this->assertStringContainsString('Fees & Penalties', $pdfText);
        $this->assertSame('2100.25', $short->fresh()->total_amount);
        $this->assertCount(2, $short->fresh()->items);
    }

    public function test_staff_confirms_short_payment_as_accomplished_in_its_view_and_parent_request(): void
    {
        [$unit, , $registration] = $this->confirmedUnits();
        $short = PaymentRequest::create([
            'rfp_number' => 'STAFF-SHORT', 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Approved',
            'source_rfp_id' => $registration->id, 'requested_by' => $this->staff->id, 'total_amount' => 125,
        ]);
        $short->items()->create(['lto_record_id' => $unit->id, 'short_type' => 'Fees & Penalties',
            'item_description' => 'Fees & Penalties', 'amount' => 125]);
        $this->get(route('rfp.show', $short))->assertOk()->assertSee('Mark as Accomplished')
            ->assertSee('Mark this short payment request as Accomplished?')->assertDontSee('Mark as paid');
        $this->get(route('rfp.show', $registration))->assertOk()->assertSee('Mark Short Payment Accomplished');
        $this->postJson(route('rfp.paid', $short))->assertOk()->assertJson([
            'display_status' => 'Accomplished', 'message' => 'Payment Request STAFF-SHORT marked as Accomplished.',
        ]);
        $this->assertSame('Accomplished', $short->fresh()->displayStatus());
        $this->assertStringContainsString('Marked as Accomplished by', $short->fresh()->notes);
        $this->assertSame('Paid', $unit->fresh()->short_payment_status);
        $this->get(route('rfp.show', $short))->assertOk()->assertSee('Accomplished')->assertDontSee('Mark as Accomplished');
        $this->get(route('rfp.show', $registration))->assertOk()->assertSee('Accomplished')
            ->assertDontSee('Mark Short Payment Accomplished');
    }

    public function test_short_payment_view_locks_rfp_fields_and_selected_unit_and_shows_mvuc_and_penalty_fees_options(): void
    {
        [$unit, , $registration] = $this->confirmedUnits();

        $response = $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$unit->id],
            'source_rfp' => $registration->id,
        ]))->assertOk();

        $html = $response->getContent();

        // Selected LTO Processed unit section heading
        $this->assertStringContainsString('Selected LTO Processed unit', $html);

        // RFP fields are readonly
        $this->assertStringContainsString('name="from_region" id="fromRegionSelect" class="form-control rfp-muted-field" value="NCR" readonly', $html);
        $this->assertStringContainsString('name="brand" id="brandSelect" class="form-control rfp-muted-field" value="HONDA" readonly', $html);
        $this->assertStringContainsString('name="requested_date" id="requestedDate" class="form-control rfp-muted-field"', $html);
        $this->assertStringContainsString('name="request_series_code" id="seriesCode" class="form-control rfp-muted-field"', $html);
        $this->assertStringContainsString('name="to_department" id="toDepartment" class="form-control rfp-muted-field"', $html);
        $this->assertStringContainsString('name="from_department" id="fromDepartment" class="form-control rfp-muted-field"', $html);
        $this->assertStringContainsString('name="check_pay_to" id="checkPayTo" class="form-control rfp-muted-field"', $html);

        // Unit checkbox is locked
        $this->assertStringContainsString('onclick="return false;" onkeydown="return false;" style="pointer-events:none;cursor:not-allowed;" tabindex="-1" readonly', $html);

        // Short type options in createShortPaymentRow
        $this->assertStringContainsString('<option value="MVUC Fees">MVUC Fees</option>', $html);
        $this->assertStringContainsString('<option value="Penalty Fees">Penalty Fees</option>', $html);
        $this->assertStringContainsString('Particular', $html);
    }

    public function test_short_payment_stores_mvuc_fees_and_penalty_fees_with_particulars(): void
    {
        [$unit, , $registration] = $this->confirmedUnits();

        $payload = [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'record_ids' => [$unit->id],
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'payment_mode' => 'Check',
            'requested_date' => '2026-10-21',
            'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => RfpRates::liaisonPayees()[0],
            'source_rfp_id' => $registration->id,
            'short_payments' => [
                [
                    'lto_record_id' => $unit->id,
                    'item_name' => 'MVUC Fees',
                    'item_description' => 'Motor Vehicle User Charge Adjustment',
                    'amount' => '1500.00',
                ],
                [
                    'lto_record_id' => $unit->id,
                    'item_name' => 'Penalty Fees',
                    'item_description' => 'Late filing penalty',
                    'amount' => '350.50',
                ],
            ],
        ];

        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $short = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)
            ->where('source_rfp_id', $registration->id)
            ->first();

        $this->assertNotNull($short);
        $this->assertSame('1850.50', $short->total_amount);
        $this->assertCount(2, $short->items);

        $mvucItem = $short->items->firstWhere('short_type', 'MVUC Fees');
        $this->assertNotNull($mvucItem);
        $this->assertSame('Motor Vehicle User Charge Adjustment', $mvucItem->item_description);
        $this->assertSame('1500.00', $mvucItem->amount);

        $penaltyItem = $short->items->firstWhere('short_type', 'Penalty Fees');
        $this->assertNotNull($penaltyItem);
        $this->assertSame('Late filing penalty', $penaltyItem->item_description);
        $this->assertSame('350.50', $penaltyItem->amount);

        $expectedRows = [
            ['1', (string) $unit->cs_no, $unit->customer, 'MVUC Fees', 'Motor Vehicle User Charge Adjustment', '1,500.00'],
            ['2', (string) $unit->cs_no, $unit->customer, 'Penalty Fees', 'Late filing penalty', '350.50'],
        ];
        $savedView = $this->get(route('rfp.show', $short))->assertOk()->getContent();
        $browserPrint = view('rfp.print', ['rfp' => $short->fresh()])->render();
        foreach ([$savedView, $browserPrint] as $html) {
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new DOMXPath($dom);
            $tables = $xpath->query('//table[contains(concat(" ", normalize-space(@class), " "), " vehicle-table ")]');
            $this->assertGreaterThan(0, $tables->length);
            foreach ($tables as $table) {
                $headers = array_map(fn ($cell) => trim($cell->textContent), iterator_to_array($xpath->query('./thead/tr/th', $table)));
                $this->assertSame(['No.', 'CS Number', 'Customer', 'Short Type', 'Particulars', 'Amount'], $headers);
                $actualRows = [];
                foreach ($xpath->query('./tbody/tr', $table) as $row) {
                    $actualRows[] = array_map(fn ($cell) => trim($cell->textContent), iterator_to_array($xpath->query('./td', $row)));
                }
                $this->assertSame($expectedRows, $actualRows);
                $totalLabel = $xpath->query('./tfoot/tr[last()]/td[1]', $table)->item(0);
                $this->assertSame('5', $totalLabel->getAttribute('colspan'));
                $this->assertSame('1,850.50', trim($xpath->query('./tfoot/tr[last()]/td[last()]', $table)->item(0)->textContent));
            }
        }
        $pdf = $this->get(route('rfp.export', $short))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $pages = (new Parser)->parseContent($pdf)->getPages();
        $this->assertCount(2, $pages);
        $scheduleText = $pages[1]->getText();
        foreach (['MVUC Fees', 'Motor Vehicle User Charge Adjustment', 'Penalty Fees', 'Late filing penalty', '1,500.00', '350.50', '1,850.50'] as $value) {
            $this->assertStringContainsString($value, $scheduleText);
        }
        $this->assertStringNotContainsString('Plate Number', $scheduleText);
    }

    private function confirmedUnits(): array
    {
        $registration = PaymentRequest::create([
            'rfp_number' => 'CONFIRMED-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Closed', 'requested_by' => $this->staff->id,
        ]);
        $units = collect(range(1, 2))->map(function () use ($registration) {
            $unit = LtoRecord::create([
                'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
                'cs_no' => Str::uuid(), 'customer' => 'Payment Customer', 'status' => 'Encoded',
            ]);
            $item = $registration->items()->create(['lto_record_id' => $unit->id, 'amount' => 800]);
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $item->registrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $this->staff->id,
                ]);
            }

            return $unit;
        });

        return [$units[0], $units[1], $registration];
    }

    private function payload(array $units, array $rows): array
    {
        return [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => array_map(fn ($unit) => $unit->id, $units),
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check',
            'requested_date' => '2026-10-21', 'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
            'check_pay_to' => RfpRates::liaisonPayees()[0], 'short_payments' => $rows,
        ];
    }
}
