<?php

namespace Tests\Feature;

use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LtoInlineRequestComposerTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_staff_selects_registration_vehicles_and_has_one_rfp_toolbar_button(): void
    {
        $unit = $this->record('INLINE-MENU');
        $response = $this->get(route('lto.index'))->assertOk()
            ->assertDontSee('+ Short payment RFP')->assertDontSee('+ New RFP');
        $xpath = $this->xpath($response);

        $this->assertSame(0, $xpath->query('//table//*[@data-compose-request or contains(@class,"unified-row-dropdown")]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="vehicleRfpSelectAllBtn" and @data-vehicle-rfp-proceed and @aria-expanded="false" and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//input[@data-unit-select and @value="'.$unit->id.'" and @data-compose-type="registration" and not(@disabled)]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-unit-selection] | //select[@data-unit-request-type] | //*[@data-proceed-request]')->length);
        $this->assertSame(1, $xpath->query('//thead//input[@data-select-all-units]')->length);
        $response->assertDontSee('Proceed to RFP')->assertDontSee('Select available units');
        $this->assertSame(1, $xpath->query('//tr[@data-record-id="'.$unit->id.'" and @data-row-href]')->length);

        $this->followingRedirects()->get(route('rfp.queue'))->assertOk()->assertSee('New Entry')->assertDontSee('+ Short payment RFP')->assertDontSee('+ New RFP');
    }

    public function test_unavailable_vehicles_have_disabled_checkboxes_for_staff_and_supervisors(): void
    {
        $unit = $this->record('INLINE-CLOSED', ['status' => 'Closed', 'yana_status' => 'Closed']);
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $this->assertSame(1, $xpath->query('//input[@data-unit-select and @value="'.$unit->id.'" and @disabled and @title]')->length);
        $this->assertSame(0, $xpath->query('//a[@data-compose-request]')->length);

        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $xpath = $this->xpath($this->actingAs($supervisor)->get(route('lto.index'))->assertOk());
        $this->assertSame(0, $xpath->query('//a[@data-compose-request] | //button[contains(@class,"unified-row-dropdown")]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="vehicleRfpSelectAllBtn" and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-unit-selection]')->length);
    }

    public function test_registration_composer_expands_below_its_row_and_keeps_the_original_table(): void
    {
        $other = $this->record('INLINE-OTHER-UNIT');
        $unit = $this->record('INLINE-COMPOSER');
        $response = $this->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk();
        $xpath = $this->xpath($response);

        $this->assertSame(4, $xpath->query('//table')->length);
        $this->assertSame(1, $xpath->query('//table[@id="unifiedProcessingTable"]')->length);
        $this->assertSame(2, $xpath->query('//table[@id="unifiedProcessingTable"]/tbody/tr[@data-row-kind="unit"]')->length);
        $this->assertSame((string) $unit->id, $xpath->evaluate('string(//tr[@data-row-composer]/preceding-sibling::tr[1]/@data-record-id)'));
        $this->assertSame((string) $other->id, $xpath->evaluate('string(//tr[@data-row-composer]/following-sibling::tr[1]/@data-record-id)'));
        $colspan = count(\App\Support\VehicleFields::tableDefinitions()) + 1;
        $this->assertSame(1, $xpath->query('//tr[@data-row-composer]/td[@colspan="'.$colspan.'"]//form[@data-request-composer]')->length);
        $this->assertSame(1, $xpath->query('//a[starts-with(@href,"'.route('lto.export').'") and @data-loading-skip]')->length);
        $this->assertSame(1, $xpath->query('//button[@data-add-composer-fee]')->length);
        $this->assertSame(0, $xpath->query('//tbody[@data-composer-fee-list]/tr')->length);
        $headers = array_map(fn ($node) => trim(str_replace('*', '', $node->textContent)), iterator_to_array($xpath->query('//table[@id="composerRequestTable"]/thead/tr/th')));
        $this->assertSame(['Branch / Brand', 'Area', 'Request date', 'Request Series Code', 'To', 'From', 'Payee'], $headers);
        $this->assertSame(1, $xpath->query('//form[@data-request-composer and @method="POST" and @action="'.route('rfp.draft.preview').'"]')->length);
        $this->assertSame($unit->branch, $xpath->evaluate('string(//input[@id="composerBranch" and @readonly]/@value)'));
        $this->assertSame('NCR', $xpath->evaluate('string(//input[@id="composerArea" and @readonly]/@value)'));
        $this->assertSame('NCR', $xpath->evaluate('string(//form[@data-request-composer]/input[@name="from_region"]/@value)'));
        $this->assertSame('HONDA', $xpath->evaluate('string(//form[@data-request-composer]/input[@name="brand"]/@value)'));
        $this->assertSame(LtoRequestWorkflow::REGISTRATION, $xpath->evaluate('string(//form[@data-request-composer]/input[@name="request_type"]/@value)'));
        $this->assertSame((string) $unit->id, $xpath->evaluate('string(//form[@data-request-composer]/input[@name="record_ids[]"]/@value)'));
        $this->assertSame(1, $xpath->query('//input[@name="requested_date" and @type="date" and @required and @value=""]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="request_series_code" and @required and not(@readonly)]')->length);
        $this->assertMatchesRegularExpression('/^HON NCR \d{2} \d{3,} \d{2}$/', $xpath->evaluate('string(//input[@name="request_series_code"]/@value)'));
        $this->assertSame('Finance Department', $xpath->evaluate('string(//input[@name="to_department" and not(@readonly)]/@value)'));
        $this->assertSame('LTO NCR Department', $xpath->evaluate('string(//input[@name="from_department" and @readonly]/@value)'));
        $this->assertSame(1, $xpath->query('//select[@name="check_pay_to" and @required]/option[@value="" and @selected]')->length);
        $this->assertSame(0, $xpath->query('//select[@name="check_pay_to"]/option[@value="Others"]')->length);
        $this->assertSame(1, $xpath->query('//div[@data-other-payee and @hidden]//input[@name="liaison_officer_other" and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-request-composer]//button[normalize-space(.)="Preview request"]')->length);
        $this->assertSame(1, $xpath->query('//button[@data-preview-request and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//button[@data-toggle-composer-units]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="composerSelectedUnits" and not(@hidden)]')->length);
        $response->assertDontSee('unified-unit-count-toggle');
        $this->assertSame(1, $xpath->query('//div[@id="emptyRequestModal" and @role="dialog" and @aria-hidden="true"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="emptyRequestModal"]//button[@data-confirm-empty-request and normalize-space(.)="Continue"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="emptyRequestModal"]//button[@data-keep-empty-request and normalize-space(.)="Cancel"]')->length);
        $this->assertSame(1, $xpath->query('//tr[@data-composer-unit-row and @data-record-id="'.$unit->id.'"]/td[last()]//button[@data-remove-composer-unit and @type="button"]')->length);
        $this->assertSame('Actions', $xpath->evaluate('string(//*[@id="composerSelectedUnits"]//thead/tr/th[last()])'));
        $this->assertSame(0, $xpath->query('//*[@data-save-composer-row]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-request-composer]//a[@data-cancel-request-composer and @href="'.route('lto.index').'" and normalize-space(.)="Cancel"]')->length);
        $this->assertSame(10, $xpath->query('//th[@data-sort-field]')->length);
    }

    public function test_from_department_and_payee_options_follow_the_logged_in_users_area(): void
    {
        FeePayee::create(['area' => 'NCR', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'NCR ONLY PAYEE']);
        FeePayee::create(['area' => 'SOUTH LUZON', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'SOUTH ONLY PAYEE']);
        $unit = $this->record('INLINE-AREA-PAYEES');

        $xpath = $this->xpath($this->get(route('lto.index', [
            'compose_record' => $unit->id, 'compose_type' => 'registration',
        ]))->assertOk());
        $payees = array_map(
            fn ($option) => $option->getAttribute('value'),
            iterator_to_array($xpath->query('//select[@id="composerPayee"]/option'))
        );
        $this->assertSame('LTO NCR Department', $xpath->evaluate('string(//input[@name="from_department" and @readonly]/@value)'));
        $this->assertContains('NCR ONLY PAYEE', $payees);
        $this->assertNotContains('SOUTH ONLY PAYEE', $payees);
        $this->assertNotContains('Others', $payees);
        $this->assertSame('', $xpath->evaluate('string(//select[@id="composerPayee"]/option[@selected]/@value)'));

        $xpath = $this->xpath($this->withSession(['_old_input' => [
            'from_department' => 'LTO SOUTH LUZON Department',
            'check_pay_to' => 'SOUTH ONLY PAYEE',
        ]])->get(route('lto.index', [
            'compose_record' => $unit->id, 'compose_type' => 'registration',
        ]))->assertOk());
        $payees = array_map(
            fn ($option) => $option->getAttribute('value'),
            iterator_to_array($xpath->query('//select[@id="composerPayee"]/option'))
        );
        $this->assertSame('LTO NCR Department', $xpath->evaluate('string(//input[@name="from_department" and @readonly]/@value)'));
        $this->assertContains('NCR ONLY PAYEE', $payees);
        $this->assertNotContains('SOUTH ONLY PAYEE', $payees);
        $this->assertSame('', $xpath->evaluate('string(//select[@id="composerPayee"]/option[@selected]/@value)'));
    }

    public function test_direct_composer_links_open_the_page_containing_the_selected_unit(): void
    {
        $unit = $this->record('INLINE-OLDER-PAGE');
        $this->record('INLINE-NEWER-PAGE');
        $response = $this->get(route('lto.index', [
            'compose_record' => $unit->id, 'compose_type' => 'registration', 'per_page' => 1,
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 2 && $rows->total() === 2);
        $xpath = $this->xpath($response);
        $this->assertSame((string) $unit->id, $xpath->evaluate('string(//tr[@data-row-composer]/preceding-sibling::tr[1]/@data-record-id)'));
    }

    public function test_bulk_selection_carries_matching_units_and_their_branch_into_composer(): void
    {
        $first = $this->record('INLINE-MULTI-1');
        $second = $this->record('INLINE-MULTI-2');
        $xpath = $this->xpath($this->get(route('lto.index', [
            'compose_type' => 'registration', 'record_ids' => [$first->id, $second->id],
        ]))->assertOk());

        $this->assertSame([(string) $first->id, (string) $second->id], array_map(
            fn ($node) => $node->getAttribute('value'),
            iterator_to_array($xpath->query('//form[@data-request-composer]/input[@name="record_ids[]"]'))
        ));
        $this->assertSame('HONDA MAKATI', $xpath->evaluate('string(//input[@name="branch"]/@value)'));
        $this->assertSame(2, $xpath->query('//tbody/tr[@data-composer-unit-row]')->length);
        foreach ([$first, $second] as $unit) {
            $row = $xpath->query('//tr[@data-composer-unit-row and @data-record-id="'.$unit->id.'"]')->item(0);
            $this->assertNotNull($row);
            $this->assertStringContainsString($unit->cs_no, $xpath->evaluate('string(./td[1])', $row));
            $this->assertStringContainsString($unit->customer, $xpath->evaluate('string(./td[1])', $row));
            $this->assertSame($unit->branch, $xpath->evaluate('string(./td[2]/strong)', $row));
            $this->assertSame(1, $xpath->query('./td[last()]//button[@data-remove-composer-unit and @type="button"]', $row)->length);
            $edit = $xpath->query('./td[last()]//a[@data-edit-composer-unit]', $row)->item(0);
            $this->assertNotNull($edit);
            parse_str(parse_url($edit->getAttribute('href'), PHP_URL_QUERY), $query);
            $this->assertSame('registration', $query['compose_type']);
            $this->assertSame([(string) $first->id, (string) $second->id], $query['record_ids']);
            $this->assertStringContainsString('/lto/'.$unit->id.'/edit', $edit->getAttribute('href'));
        }
        $this->assertSame(1, $xpath->query('//input[@name="requested_date"]')->length);
        $this->assertSame(1, $xpath->query('//button[@data-preview-request and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-selected-unit-count]')->length);
    }

    public function test_editing_a_selected_unit_returns_to_the_same_rfp_selection(): void
    {
        $first = $this->record('EDIT-SELECTED-1');
        $second = $this->record('EDIT-SELECTED-2');
        $params = ['compose_type' => 'registration', 'record_ids' => [$first->id, $second->id], 'composer_resume' => 'resume-selected-test'];
        $editUrl = route('lto.edit', ['record' => $first->id, ...$params]);
        $returnUrl = route('lto.index', $params);
        $xpath = $this->xpath($this->get($editUrl)->assertOk());
        $this->assertSame(2, $xpath->query('//form/input[@name="record_ids[]"]')->length);
        $this->assertSame('resume-selected-test', $xpath->evaluate('string(//input[@name="composer_resume"]/@value)'));
        $this->assertSame($returnUrl, $xpath->evaluate('string(//a[normalize-space(.)="Cancel"]/@href)'));

        $this->put(route('lto.update', $first), [
            ...$first->only(['brand', 'branch', 'region', 'model', 'cs_no', 'yana_status']),
            'customer' => 'Updated selected customer', ...$params,
        ])->assertSessionHasNoErrors()->assertRedirect($returnUrl);
        $this->assertSame('Updated selected customer', $first->fresh()->customer);
        $xpath = $this->xpath($this->get($returnUrl)->assertOk());
        $this->assertSame(2, $xpath->query('//tr[@data-composer-unit-row]')->length);
        $this->assertStringContainsString('Updated selected customer', $xpath->evaluate('string(//tr[@data-record-id="'.$first->id.'"])'));
        $this->assertSame('resume-selected-test', $xpath->evaluate('string(//form[@data-request-composer]/@data-composer-resume)'));
    }

    public function test_unit_edit_validation_and_cancel_keep_the_rfp_selection(): void
    {
        $unit = $this->record('EDIT-SELECTED-INVALID');
        $params = ['compose_type' => 'registration', 'record_ids' => [$unit->id], 'composer_resume' => 'resume-validation'];
        $editUrl = route('lto.edit', ['record' => $unit->id, ...$params]);
        $this->from($editUrl)->put(route('lto.update', $unit), [
            ...$unit->only(['brand', 'branch', 'region', 'model', 'cs_no', 'yana_status']),
            'customer' => '', ...$params,
        ])->assertRedirect($editUrl)->assertSessionHasErrors('customer');
        $xpath = $this->xpath($this->get($editUrl)->assertOk());
        $this->assertSame(route('lto.index', $params), $xpath->evaluate('string(//a[normalize-space(.)="Cancel"]/@href)'));
        $this->assertSame((string) $unit->id, $xpath->evaluate('string(//form/input[@name="record_ids[]"]/@value)'));
    }

    public function test_edit_return_context_rejects_unselected_units_and_invalid_resume_tokens(): void
    {
        $selected = $this->record('EDIT-IN-CONTEXT');
        $other = $this->record('EDIT-OUTSIDE-CONTEXT');
        $params = ['compose_type' => 'registration', 'record_ids' => [$selected->id]];
        $this->get(route('lto.edit', ['record' => $other->id, ...$params]))->assertNotFound();
        $this->getJson(route('lto.edit', ['record' => $selected->id, ...$params, 'composer_resume' => 'https://example.com/']))
            ->assertUnprocessable()->assertJsonValidationErrors('composer_resume');
    }

    public function test_unit_no_longer_available_after_edit_is_removed_and_remaining_selection_returns(): void
    {
        $first = $this->record('EDIT-CLOSED-UNIT');
        $second = $this->record('EDIT-STILL-SELECTED');
        $params = ['compose_type' => 'registration', 'record_ids' => [$first->id, $second->id], 'composer_resume' => 'resume-remaining'];
        $this->put(route('lto.update', $first), [
            ...$first->only(['brand', 'branch', 'region', 'model', 'cs_no', 'customer']),
            'yana_status' => 'Closed', ...$params,
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'removed from the selection'))
            ->assertRedirect(route('lto.index', [...$params, 'record_ids' => [$second->id]]));
    }

    public function test_editing_a_selected_units_branch_removes_it_from_the_request_group(): void
    {
        $first = $this->record('EDIT-CHANGED-BRANCH');
        $second = $this->record('EDIT-SAME-BRANCH');
        $params = ['compose_type' => 'registration', 'record_ids' => [$first->id, $second->id], 'composer_resume' => 'resume-branch'];
        $this->put(route('lto.update', $first), [
            ...$first->only(['brand', 'region', 'model', 'cs_no', 'customer', 'yana_status']),
            'branch' => 'HONDA ALABANG', ...$params,
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'removed from the selection'))
            ->assertRedirect(route('lto.index', [...$params, 'record_ids' => [$second->id]]));
    }

    public function test_validation_return_retains_manual_header_values_and_other_payee_details(): void
    {
        $unit = $this->record('INLINE-OLD');
        $xpath = $this->xpath($this->withSession(['_old_input' => [
            'requested_date' => '2026-11-05',
            'request_series_code' => 'HON NCR 11 043 26',
            'to_department' => 'Finance Review Team',
            'from_department' => 'LTO SOUTH LUZON Department',
            'check_pay_to' => 'Others',
            'liaison_officer_other' => 'Custom Liason Officer',
        ]])->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk());

        $this->assertSame('2026-11-05', $xpath->evaluate('string(//input[@name="requested_date"]/@value)'));
        $this->assertSame('HON NCR 11 043 26', $xpath->evaluate('string(//input[@name="request_series_code"]/@value)'));
        $this->assertSame('Finance Review Team', $xpath->evaluate('string(//input[@name="to_department"]/@value)'));
        $this->assertSame('LTO NCR Department', $xpath->evaluate('string(//input[@name="from_department" and @readonly]/@value)'));
        $this->assertSame('', $xpath->evaluate('string(//select[@name="check_pay_to"]/option[@selected]/@value)'));
        $this->assertSame(0, $xpath->query('//select[@name="check_pay_to"]/option[@value="Others"]')->length);
        $this->assertSame(1, $xpath->query('//div[@data-other-payee and @hidden]//input[@name="liaison_officer_other" and @disabled]')->length);
    }

    public function test_confirmed_registration_enables_short_payment_selection_and_composer(): void
    {
        $unit = $this->record('INLINE-SHORT');
        $registration = PaymentRequest::create([
            'rfp_number' => 'INLINE-CONFIRMED-RFP', 'request_series_code' => 'INLINE-CONFIRMED-SERIES',
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Finished', 'requested_by' => $this->staff->id, 'total_amount' => 5000,
        ]);
        $item = $registration->items()->create(['lto_record_id' => $unit->id, 'item_description' => 'Registration fee', 'amount' => 5000]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100,
                'uploaded_by' => $this->staff->id,
            ]);
        }
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $this->assertSame(1, $xpath->query('//input[@data-unit-select and @value="'.$unit->id.'" and @data-compose-type="short_payment" and not(@disabled)]')->length);
        $this->assertSame(0, $xpath->query('//table//*[@data-compose-request or contains(@class,"unified-row-dropdown")]')->length);
        $url = route('lto.index', ['compose_type' => 'short_payment', 'record_ids' => [$unit->id]]);

        $xpath = $this->xpath($this->get($url)->assertOk());
        $this->assertSame(LtoRequestWorkflow::SHORT_PAYMENT, $xpath->evaluate('string(//form[@data-request-composer]/input[@name="request_type"]/@value)'));
        $this->assertSame(1, $xpath->query('//input[@name="requested_date" and @value=""]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="shortPaymentItemsList"]/div[contains(@class,"sp-item-card") and @data-composer-short-payment and @data-record-id="'.$unit->id.'"]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="addShortPaymentBtn"]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="addShortPaymentBottomBtn"]')->length);
        $this->assertSame(['', 'MVUC Fees', 'Penalty Fees'], array_map(
            fn ($node) => $node->getAttribute('value'), iterator_to_array($xpath->query('//select[@data-composer-short-type]/option'))
        ));
        $this->assertSame((string) $unit->id, $xpath->evaluate('string(//select[contains(@class,"sp-unit-select")]/option[@selected]/@value)'));
        $this->assertSame(1, $xpath->query('//input[contains(@class,"sp-desc-input") and @required]')->length);
        $this->assertSame(1, $xpath->query('//input[@data-composer-short-amount and @type="text" and @inputmode="decimal" and @required]')->length);

        $xpath = $this->xpath($this->withSession(['_old_input' => ['short_payments' => [[
            'lto_record_id' => $unit->id, 'item_name' => 'MVUC Fees', 'item_description' => 'Particular details', 'amount' => '1250.50',
        ]]]])->get($url)->assertOk());
        $this->assertSame('MVUC Fees', $xpath->evaluate('string(//select[@data-composer-short-type]/option[@selected]/@value)'));
        $this->assertSame('Particular details', $xpath->evaluate('string(//input[contains(@class,"sp-desc-input")]/@value)'));
        $this->assertSame('1250.50', $xpath->evaluate('string(//input[@data-composer-short-amount]/@value)'));
    }

    private function record(string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'CUSTOMER '.$csNo, 'cs_no' => $csNo, 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ], $overrides));
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
