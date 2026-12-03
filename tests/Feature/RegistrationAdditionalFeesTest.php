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

class RegistrationAdditionalFeesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
    }

    public function test_table_fees_survive_the_draft_and_can_be_edited_before_submission(): void
    {
        $first = $this->record();
        $second = $this->record();
        $fees = [
            ['lto_record_id' => $first->id, 'item_name' => 'Fees & Penalties', 'amount' => '0.10', 'item_description' => 'Late registration'],
            ['lto_record_id' => $first->id, 'item_name' => 'Plate Ending', 'amount' => '0.20', 'plate_number' => 'ABC 1234'],
            ['lto_record_id' => $second->id, 'item_name' => 'Fees & Penalties', 'amount' => '100.25'],
        ];
        $payload = $this->payload([$first, $second], ['short_payments' => $fees, 'check_pay_to' => 'REHISTRO PH', 'convenience_fee' => '12.34']);
        $this->get(route('lto.index', ['compose_type' => 'registration', 'record_ids' => [$first->id, $second->id]]))
            ->assertOk()->assertSee('Additional Fees / Short Payment')->assertSee('data-add-composer-fee', false)
            ->assertSee('data-composer-fee-template', false)->assertDontSee('Additional fee particulars');
        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => count($draft['short_payments']) === 3
                && $draft['short_payments'][1]['plate_number'] === 'ABC 1234')
            ->assertSee('Add additional fee')->assertSee('previewAdditionalFeesBody', false);
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');

        // Editing fees changes the saved amount and can remove another vehicle's fee.
        $payload['short_payments'] = array_slice($fees, 0, 2);
        $payload['short_payments'][0]['amount'] = '1250.25';
        $payload['draft_token'] = $query['draft'];
        $base = RfpRates::feeBreakdownFor($first, LtoRequestWorkflow::REGISTRATION, 'Gateway Liason');
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertCount(2, $rfp->items);
        $this->assertSame(number_format($base['total'] * 2 + 1250.45 + 12.34, 2, '.', ''), $rfp->total_amount);
        $this->assertSame(number_format($base['total'] + 1250.45, 2, '.', ''), $rfp->items->firstWhere('lto_record_id', $first->id)->amount);
        $this->assertSame(number_format($base['total'], 2, '.', ''), $rfp->items->firstWhere('lto_record_id', $second->id)->amount);
        $this->assertCount(2, $rfp->registrationAdditionalFeeItems());
        $this->assertSame($base['lto_fee'], $rfp->items->first()->registrationFeeBreakdown()['lto_fee']);
        $this->assertSame('Funds Requested', $first->fresh()->status);
        $this->assertSame('None', $first->fresh()->short_payment_status);
        $this->assertSame('0.20', $first->fresh()->plate_ending_fee);
        $this->assertSame('ABC 1234', $first->fresh()->plate_assignment);
        $this->assertSame(number_format($base['total'], 2, '.', ''), $first->fresh()->total_fee);
        $this->assertFalse($rfp->registrationDocumentsComplete());
        $shown = $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Additional Fees / Short Payment Particulars')->assertSee('ABC 1234');
        $xpath = $this->xpath($shown->getContent());
        $this->assertSame('₱1,250.25', $xpath->evaluate('string(//*[@data-saved-additional-fee="Fees & Penalties"]/b)'));
        $this->assertSame('₱0.20', $xpath->evaluate('string(//*[@data-saved-additional-fee="Plate Ending"]/b)'));
        $this->assertSame('₱'.number_format((float) $rfp->total_amount, 2), $xpath->evaluate('string(//*[@data-saved-request-total]/b)'));
        $this->assertSame('₱'.number_format($base['total'] * 2, 2), $xpath->evaluate('string(//*[@data-saved-fee="total"]/b)'));
        $this->assertSame('ABC 1234', $xpath->evaluate('string(//dl[contains(@class,"rfp-registration-identity")][1]/div[dt="Plate / Ending"]/dd)'));
        $this->assertSame('ABC 1234', $xpath->evaluate('string(//table[thead/tr/th="Plate / Ending"]/tbody/tr[1]/td[5])'));
        $this->assertSame(1, $xpath->query('//div[contains(@class,"rfp-page-break") and .//div[contains(text(),"NEW PROCESS REQUEST")] and .//div[contains(@class,"rfp-schedule-additional-fees")]]')->length);
        $html = view('rfp.print', ['rfp' => $rfp])->render();
        $this->assertStringContainsString('1,250.45', $html);
        $this->assertSame(2, $this->xpath($html)->query('//div[@class="page"]')->length);
        $this->assertSame(1, $this->xpath($html)->query('//div[@class="page" and .//table[@class="schedule-header"] and .//div[contains(@class,"rfp-schedule-additional-fees")]]')->length);
        $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->getContent();
        $pages = (new Parser)->parseContent($pdf)->getPages();
        $this->assertCount(2, $pages);
        foreach (['NEW PROCESS REQUEST', 'Additional Fees / Short Payment Particulars', 'Fees & Penalties', 'Plate Ending', 'ABC 1234', '1,250.45'] as $text) {
            $this->assertStringContainsString($text, $pages[1]->getText());
        }
    }

    #[DataProvider('invalidFees')]
    public function test_invalid_registration_fees_cannot_be_previewed_or_saved(array $rows, string $field): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], ['short_payments' => $rows]);
        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            $this->post(route($route), $payload)->assertSessionHasErrors($field);
        }
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('Encoded', $unit->fresh()->status);
    }

    public static function invalidFees(): array
    {
        return [
            'scalar rows' => [['invalid'], 'short_payments.0'],
            'missing type' => [[['amount' => '100']], 'short_payments.0.item_name'],
            'unknown type' => [[['item_name' => 'Unknown', 'amount' => '100']], 'short_payments.0.item_name'],
            'negative amount' => [[['item_name' => 'Fees & Penalties', 'amount' => '-1']], 'short_payments.0.amount'],
            'zero amount' => [[['item_name' => 'Fees & Penalties', 'amount' => '0']], 'short_payments.0.amount'],
            'fractional cents' => [[['item_name' => 'Fees & Penalties', 'amount' => '1.005']], 'short_payments.0.amount'],
            'missing plate' => [[['item_name' => 'Plate Ending', 'amount' => '100']], 'short_payments.0.plate_number'],
            'invalid plate' => [[['item_name' => 'Plate Ending', 'plate_number' => '<script>', 'amount' => '100']], 'short_payments.0.plate_number'],
            'unselected vehicle' => [[['lto_record_id' => 999999, 'item_name' => 'Fees & Penalties', 'amount' => '100']], 'short_payments.0.lto_record_id'],
            'over limit' => [[['item_name' => 'Fees & Penalties', 'amount' => '100000000']], 'short_payments.0.amount'],
        ];
    }

    public function test_registration_fees_are_optional_and_empty_entries_add_nothing(): void
    {
        $first = $this->record();
        $second = $this->record();
        $this->post(route('rfp.draft.preview'), $this->payload([$first]))->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $this->payload([$first], ['short_payments' => []]))->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $this->payload([$second], ['request_series_code' => 'Hon NCR 10 100 26']))->assertSessionHasNoErrors()->assertRedirect();
        foreach (PaymentRequest::all() as $rfp) {
            $this->assertCount(1, $rfp->items);
            $this->assertTrue($rfp->registrationAdditionalFeeItems()->isEmpty());
        }
    }

    public function test_multiple_vehicles_require_explicit_fee_assignment(): void
    {
        $payload = $this->payload([$this->record(), $this->record()], ['short_payments' => [
            ['item_name' => 'Fees & Penalties', 'amount' => '100'],
        ]]);
        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            $this->post(route($route), $payload)->assertSessionHasErrors('short_payments.0.lto_record_id');
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_already_saved_additional_plate_fees_override_stale_snapshot_and_vehicle_plates(): void
    {
        $unit = $this->record();
        $this->post(route('rfp.store'), $this->payload([$unit], ['short_payments' => [
            ['item_name' => 'Plate Ending', 'amount' => '10', 'plate_number' => 'ABC 1234'],
            ['item_name' => 'Plate Ending', 'amount' => '20', 'plate_number' => 'XYZ 5678'],
        ]]))->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $item = $rfp->items()->sole();
        // Reproduce requests saved before the plate synchronization fix.
        $item->update(['unit_snapshot' => [...$item->unit_snapshot, 'plate_assignment' => 'OLD 9997']]);
        $unit->update(['plate_assignment' => 'OTHER 8888']);
        $shown = $this->get(route('rfp.show', $rfp))->assertOk();
        $xpath = $this->xpath($shown->getContent());
        $this->assertSame('XYZ 5678', $xpath->evaluate('string(//table[thead/tr/th="Plate / Ending"]/tbody/tr/td[5])'));
        $this->assertSame('XYZ 5678', $xpath->evaluate('string(//dl[contains(@class,"rfp-registration-identity")]/div[dt="Plate / Ending"]/dd)'));
        $this->assertSame('₱30.00', $xpath->evaluate('string(//*[@data-saved-additional-fee="Plate Ending"]/b)'));
        $this->assertSame('OLD 9997', $item->fresh()->unit_snapshot['plate_assignment']);
    }

    public function test_registration_fee_inputs_have_no_visible_particulars_field_and_preview_fees_stay_in_the_schedule(): void
    {
        $unit = $this->record();
        $composer = $this->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk()->getContent();
        $this->assertSame(0, $this->xpath($composer)->query('//input[@type="text" and contains(@name,"item_description")]')->length);
        $preview = $this->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR', 'record_ids' => [$unit->id]]))->assertOk()->getContent();
        $xpath = $this->xpath($preview);
        $this->assertSame(1, $xpath->query('//*[@id="previewPage2"]//*[@id="previewAdditionalFeesSection"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="previewAdditionalFeesPage"]')->length);
        $this->assertSame(6, $xpath->query('//*[@id="previewAdditionalFeesSection"]//thead/tr/th')->length);
        $this->assertStringNotContainsString('id="spDescription', $preview);
    }

    public function test_aggregated_unit_amount_limits_roll_back_the_whole_request(): void
    {
        $unit = $this->record();
        $this->post(route('rfp.store'), $this->payload([$unit], ['short_payments' => [
            ['item_name' => 'Fees & Penalties', 'amount' => '99999999.99'],
        ]]))->assertSessionHasErrors('items');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('Encoded', $unit->fresh()->status);
    }

    private function record(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Registration Fee Customer', 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function payload(array $units, array $overrides = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => array_map(fn ($unit) => $unit->id, $units),
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check', 'requested_date' => '2026-10-21',
            'request_series_code' => 'Hon NCR 10 099 26', 'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department', 'check_pay_to' => RfpRates::liaisonPayees()[0],
        ], $overrides);
    }
}
