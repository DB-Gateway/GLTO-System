<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class LtoOptionalPlateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
    }

    public function test_table_starts_without_plate_requests_and_plate_inputs_are_optional(): void
    {
        $unit = $this->record();
        $html = $this->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))
            ->assertOk()->getContent();
        $xpath = $this->xpath($html);
        $this->assertSame(0, $xpath->query('//tbody[@data-composer-fee-list]/tr')->length);
        $this->assertSame(1, $xpath->query('//template[@data-composer-fee-template]//input[@data-composer-plate-number and not(@required)]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-composer-fee-template]//button[@data-remove-composer-fee and not(@disabled)]')->length);
    }

    #[DataProvider('absentRequests')]
    public function test_registration_can_be_previewed_and_submitted_without_plate_requests(array $extra): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], $extra);
        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $previewHtml = $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => empty($draft['short_payments']))->getContent();
        $xpath = $this->xpath($previewHtml);
        $this->assertSame(13, $xpath->query('//table[@id="previewVehicleScheduleTable"]/thead/tr/th')->length);
        $this->assertSame(13, $xpath->query('//table[@id="previewVehicleScheduleTable"]/colgroup/col')->length);
        $this->assertSame(1, $xpath->query('//td[@id="previewScheduleSubtotalPlateRequest" and @hidden]')->length);
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $query['draft']])
            ->assertSessionHasNoErrors()->assertRedirect();

        $item = PaymentRequest::sole()->items()->sole();
        $this->assertNull($unit->fresh()->plate_assignment);
        $this->assertEmpty($item->unit_snapshot['plate_assignment']);
        $this->assertEmpty($item->unit_snapshot['additional_fees'] ?? []);
        $this->assertSame('Funds Requested', $unit->fresh()->status);
        $this->assertPlateRequestDisplays(PaymentRequest::sole(), $unit, false);
    }

    public static function absentRequests(): array
    {
        return ['omitted' => [[]], 'empty array' => [['short_payments' => []]]];
    }

    #[DataProvider('plateTypes')]
    public function test_plate_request_amount_is_preserved_when_the_plate_number_is_blank(string $type): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], ['short_payments' => [
            ['lto_record_id' => $unit->id, 'item_name' => $type, 'plate_number' => '', 'amount' => '123.45'],
        ]]);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $item = PaymentRequest::sole()->items()->sole();
        $this->assertNull($unit->fresh()->plate_assignment);
        $this->assertSame('', $item->unit_snapshot['additional_fees'][0]['plate_number']);
        $this->assertSame('123.45', $item->unit_snapshot['additional_fees'][0]['amount']);
        $this->assertSame('123.45', $unit->fresh()->plate_ending_fee);
        $this->assertPlateRequestDisplays(PaymentRequest::sole(), $unit, true);
    }

    public static function plateTypes(): array
    {
        return ['regular' => ['Regular Plate Request'], 'special' => ['Special Plate Request']];
    }

    public function test_only_some_selected_vehicles_can_have_plate_requests(): void
    {
        $first = $this->record();
        $second = $this->record();
        $payload = $this->payload([$first, $second], ['short_payments' => [
            ['lto_record_id' => $second->id, 'item_name' => 'Regular Plate Request', 'plate_number' => '4', 'amount' => '100'],
        ]]);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('payment_request_items', 2);
        $this->assertNull($first->fresh()->plate_assignment);
        $this->assertNull($second->fresh()->plate_assignment);
        $this->assertSame('4', $second->fresh()->plate_ending_request);
    }

    public function test_invalid_plates_and_duplicate_unit_assignments_are_still_rejected(): void
    {
        $unit = $this->record();
        $fee = ['lto_record_id' => $unit->id, 'item_name' => 'Regular Plate Request', 'amount' => '100'];
        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            foreach (['INVALID', '12', '1.5', '-1', 'ABC 1234'] as $invalid) {
                $this->post(route($route), $this->payload([$unit], ['short_payments' => [
                    [...$fee, 'plate_number' => $invalid],
                ]]))->assertSessionHasErrors('short_payments.0.plate_number');
            }
            $this->post(route($route), $this->payload([$unit], ['short_payments' => [
                [...$fee, 'plate_number' => '4'], [...$fee, 'plate_number' => '8'],
            ]]))->assertSessionHasErrors('short_payments.1.lto_record_id');
            $this->post(route($route), $this->payload([$unit], ['short_payments' => [
                [...$fee, 'item_name' => 'Special Plate Request', 'plate_number' => str_repeat('A', 256)],
            ]]))->assertSessionHasErrors('short_payments.0.plate_number');
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    #[DataProvider('regularEndings')]
    public function test_regular_plate_ending_survives_preview_and_submission_without_replacing_the_assigned_plate(string $ending, ?string $assignedPlate): void
    {
        $unit = $this->record(['plate_assignment' => $assignedPlate]);
        $payload = $this->payload([$unit], ['short_payments' => [
            ['lto_record_id' => $unit->id, 'item_name' => 'Regular Plate Request', 'plate_number' => $ending, 'amount' => '123.45'],
        ]]);
        $composer = $this->withSession(['_old_input' => $payload])->get(route('lto.index', [
            'compose_record' => $unit->id, 'compose_type' => 'registration',
        ]))->assertOk();
        $input = $this->xpath($composer->getContent())->query('//tbody[@data-composer-fee-list]//input[@data-composer-plate-number]')->item(0);
        $this->assertNotNull($input);
        $this->assertSame('1', $input->getAttribute('maxlength'));
        $this->assertSame('[0-9]', $input->getAttribute('pattern'));
        $this->assertSame('numeric', $input->getAttribute('inputmode'));
        $this->assertSame($ending, $input->getAttribute('value'));

        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['short_payments'][0]['plate_number'] === $ending);
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $query['draft']])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $item = $rfp->items()->sole();
        $this->assertSame($ending, $unit->fresh()->plate_ending_request);
        $this->assertSame($assignedPlate, $unit->fresh()->plate_assignment);
        $this->assertSame($ending, $item->unit_snapshot['plate_ending_request']);
        $this->assertSame($assignedPlate, $item->unit_snapshot['plate_assignment']);
        $this->assertSame($assignedPlate ?? 'Ending '.$ending, $item->displayPlate());
        $this->get(route('lto.show', $unit))->assertOk()->assertSee('Plate Ending Number is: '.$ending);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Plate Ending Number is: '.$ending);
        if ($ending === '0') {
            $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->getContent();
            $text = preg_replace('/\s+/u', ' ', (new Parser)->parseContent($pdf)->getText());
            $this->assertStringContainsString('Plate Ending Number is: 0', $text);
        }
    }

    public static function regularEndings(): array
    {
        return ['zero' => ['0', null], 'four' => ['4', null], 'existing assigned plate' => ['9', 'ABC 1234']];
    }

    #[DataProvider('plateDetails')]
    public function test_special_plate_details_survive_preview_and_submission_as_free_text(string $details): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], ['short_payments' => [
            ['lto_record_id' => $unit->id, 'item_name' => 'Special Plate Request', 'plate_number' => $details, 'amount' => '123.45'],
        ]]);
        $composer = $this->withSession(['_old_input' => $payload])->get(route('lto.index', [
            'compose_record' => $unit->id, 'compose_type' => 'registration',
        ]))->assertOk();
        $input = $this->xpath($composer->getContent())->query('//tbody[@data-composer-fee-list]//input[@data-composer-plate-number]')->item(0);
        $this->assertNotNull($input);
        $this->assertSame('Plate details', $input->getAttribute('aria-label'));
        $this->assertSame('255', $input->getAttribute('maxlength'));
        $this->assertFalse($input->hasAttribute('pattern'));
        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['short_payments'][0]['plate_number'] === $details);
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $item = PaymentRequest::sole()->items()->sole();
        $this->assertSame($details, $unit->fresh()->plate_assignment);
        $this->assertSame($details, $item->displayPlate());
        $this->get(route('lto.show', $unit))->assertOk()->assertSee($details);
        $this->get(route('rfp.show', PaymentRequest::sole()))->assertOk()->assertSee($details);
    }

    public static function plateDetails(): array
    {
        return [
            'one character' => ['A'], 'five characters' => ['ABCDE'],
            'six characters' => ['CUSTOM'], 'letters and numbers' => ['ABC123'],
            'seven characters' => ['ABCDEFG'], 'with spaces' => ['ABC 1234'],
            'maximum length' => [str_repeat('A', 255)],
        ];
    }

    #[DataProvider('closedRecords')]
    public function test_closed_vehicles_can_have_their_plate_entered_manually(array $overrides): void
    {
        $unit = $this->record([...$overrides, 'status' => 'Closed', 'yana_status' => 'Closed']);
        $html = $this->get(route('lto.edit', $unit))->assertOk()->getContent();
        $this->assertSame(1, $this->xpath($html)->query('//input[@name="plate_assignment" and @placeholder="--" and not(@required)]')->length);
        $this->put(route('lto.update', $unit), $this->vehiclePayload($unit, ['plate_assignment' => ' ABC 1234 ']))
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $unit));
        $this->assertSame('ABC 1234', $unit->fresh()->plate_assignment);
        $this->assertSame('Closed', $unit->fresh()->status);
        $this->assertSame('Closed', $unit->fresh()->yana_status);
        $this->get(route('lto.edit', $unit))->assertOk()->assertSee('value="ABC 1234"', false);
        $this->get(route('lto.show', $unit))->assertOk()->assertSee('ABC 1234');
    }

    public static function closedRecords(): array
    {
        return ['closed' => [[]], 'imported as registered' => [['imported_closed_at' => '2026-10-26 10:00:00']]];
    }

    public function test_blank_or_dash_plate_is_saved_as_null_and_omitted_plate_preserves_the_existing_value(): void
    {
        $unit = $this->record(['plate_assignment' => 'ABC 1234']);
        $this->put(route('lto.update', $unit), $this->vehiclePayload($unit))->assertSessionHasNoErrors();
        $this->assertSame('ABC 1234', $unit->fresh()->plate_assignment);
        foreach (['', '--', null] as $blank) {
            $unit->update(['plate_assignment' => 'ABC 1234']);
            $this->put(route('lto.update', $unit), $this->vehiclePayload($unit, ['plate_assignment' => $blank]))
                ->assertSessionHasNoErrors();
            $this->assertNull($unit->fresh()->plate_assignment);
            $html = $this->get(route('lto.show', $unit))->assertOk()->getContent();
            $this->assertSame('--', $this->xpath($html)->evaluate('string(//dl/div[dt="Plate Number"]/dd)'));
        }
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Optional Plate Customer', 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
            'yana_status' => 'For Request', 'created_by' => auth()->id(),
        ], $overrides));
    }

    private function vehiclePayload(LtoRecord $unit, array $extra = []): array
    {
        return [...$unit->only(['brand', 'branch', 'region', 'model', 'customer', 'cs_no', 'yana_status']), ...$extra];
    }

    private function payload(array $units, array $extra = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'registration_plate_request_composer' => '1',
            'record_ids' => array_map(fn ($unit) => $unit->id, $units), 'from_region' => 'NCR', 'brand' => 'HONDA',
            'payment_mode' => 'Check', 'requested_date' => now()->toDateString(),
            'request_series_code' => 'HON NCR '.now()->format('m').' 099 '.now()->format('y'),
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
            'check_pay_to' => collect(RfpRates::liaisonPayees())->first(fn ($payee) => $payee !== 'REHISTRO PH'),
        ], $extra);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function assertPlateRequestDisplays(PaymentRequest $rfp, LtoRecord $unit, bool $hasRequest): void
    {
        foreach ([['rfp.show', 'rfp-vehicle-schedule-table'], ['rfp.print', 'vehicle-table']] as [$route, $tableClass]) {
            $html = $route === 'rfp.show'
                ? $this->get(route($route, $rfp))->assertOk()->getContent()
                : view('rfp.print', compact('rfp'))->render();
            $xpath = $this->xpath($html);
            $table = '//table[@class="'.$tableClass.'"]';
            $this->assertSame($hasRequest ? 14 : 13, $xpath->query($table.'/colgroup/col')->length);
            $this->assertSame($hasRequest ? 14 : 13, $xpath->query($table.'/thead/tr/th')->length);
            $this->assertSame($hasRequest ? 1 : 0, $xpath->query($table.'/thead/tr/th[normalize-space(.)="PLATE REQUEST"]')->length);
            $this->assertSame($hasRequest ? 14 : 13, $xpath->query($table.'/tbody/tr[1]/td')->length);
            if ($route === 'rfp.show') {
                $this->assertSame($hasRequest ? 1 : 0, $xpath->query('//dl[contains(@class,"rfp-registration-identity")]/div[dt[normalize-space(.)="Plate request / Ending"]]//div[contains(@class,"rfp-plate-request-entry")]')->length);
            }
        }
        $html = $this->get(route('lto.show', $unit))->assertOk()->getContent();
        $this->assertSame($hasRequest ? 1 : 0, $this->xpath($html)->query('//dl/div/dt[contains(.,"Plate Request")]')->length);
        foreach (['rfp.print', 'rfp.export'] as $route) {
            $pdf = $this->get(route($route, $rfp))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
            $text = preg_replace('/\s+/u', ' ', (new Parser)->parseContent($pdf)->getText());
            if ($hasRequest) {
                $this->assertStringContainsString('PLATE REQUEST', $text);
            } else {
                $this->assertStringNotContainsString('PLATE REQUEST', $text);
                $this->assertStringNotContainsString('Plate Requests', $text);
            }
        }
    }
}
