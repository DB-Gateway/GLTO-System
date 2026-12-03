<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Support\VehicleFields;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UnifiedProcessingTableTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);
        $this->supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
        ]);
    }

    public function test_legacy_request_view_groups_requested_vehicles_in_the_lto_request_queue(): void
    {
        $free = $this->record('Unified Free Customer', 'UNIFIED-CS-001');
        $linked = $this->record('Unified Linked Customer', 'UNIFIED-CS-002', [
            'color' => 'Pearl White',
            'release_date' => '2026-10-18',
            'engine_no' => 'ENGINE-UNIFIED-2',
            'chassis_no' => 'CHASSIS-UNIFIED-2',
            'yana_status' => 'For Request',
        ]);
        $pending = $this->paymentRequest('UNIFIED-RFP-001', 'UNIFIED-SERIES-001', PaymentRequest::STATUS_FOR_APPROVAL, $linked);
        $approved = $this->paymentRequest('UNIFIED-RFP-002', 'UNIFIED-SERIES-002', 'Approved');

        foreach (['rfp.index'] as $routeName) {
            $response = $this->actingAs($this->staff)->followingRedirects()->get(route($routeName, ['scope' => 'requests', 'per_page' => 20]))->assertOk()->assertViewIs('lto.index');
            $xpath = $this->xpath($response);

            $this->assertSame(1, $xpath->query('//table')->length, $routeName.' should render one literal table.');
            $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length);
            $this->assertSame(2, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);

            $vehicleHeadings = array_column(array_intersect_key(VehicleFields::definitions(), array_flip([
                'cs_no', 'customer', 'model', 'color', 'branch', 'release_date', 'engine_no', 'chassis_no',
            ])), 'label');
            foreach ($vehicleHeadings as $heading) {
                $this->assertStringContainsString($heading, $xpath->evaluate('string(//table/thead)'));
            }
            $this->assertSame(1, $xpath->query('//table/thead/tr/th[normalize-space(.)="STATUS"]')->length);
            foreach (['RFP / Series code', 'Type / Area', 'Payee', 'Items', 'Amount', 'OR / CR documents', 'Request status', 'Requested'] as $heading) {
                $this->assertStringContainsString($heading, $xpath->evaluate('string(//table/thead)'));
            }

            $unitRows = $xpath->query('//table/tbody/tr[@data-row-kind="unit"]');
            $requestRows = $xpath->query('//table/tbody/tr[@data-row-kind="request"]');
            $this->assertSame(0, $this->rowsContaining($unitRows, $free->cs_no));
            $this->assertSame(0, $this->rowsContaining($unitRows, $linked->cs_no));
            $this->assertSame(1, $this->rowsContaining($requestRows, $pending->request_series_code));
            $this->assertSame(1, $this->rowsContaining($requestRows, $approved->request_series_code));

            $linkedRow = $this->rowContaining($requestRows, $linked->cs_no);
            $this->assertInstanceOf(DOMElement::class, $linkedRow);
            foreach (['Gateway NCR', 'CITY 1.5 RS CVT', 'Pearl White', '2026-10-18', $linked->cs_no,
                'ENGINE-UNIFIED-2', 'CHASSIS-UNIFIED-2', $linked->customer] as $value) {
                $this->assertStringContainsString($value, $linkedRow->textContent);
            }
            if ($routeName === 'lto.index') {
                $this->assertStringContainsString('For Request', $linkedRow->textContent);
            }

            $pendingRow = $this->rowContaining($requestRows, $pending->request_series_code);
            $this->assertInstanceOf(DOMElement::class, $pendingRow);
            foreach ([$pending->rfp_number, 'Registration RFP', 'NCR', 'Unified Payee', '1 item(s)',
                '5,000.00', '0 / 1 complete', PaymentRequest::STATUS_FOR_APPROVAL, 'Oct 19, 2026', $linked->cs_no] as $value) {
                $this->assertStringContainsString($value, $pendingRow->textContent);
            }

            $this->assertSame(0, $xpath->query('//table//img')->length);
            $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " gls-vehicle-thumb-cell ")]')->length);
            $this->assertStringNotContainsString('_vehicle-thumb', $response->getContent());
        }
    }

    public function test_vehicle_and_request_searches_and_status_filters_can_be_applied_together(): void
    {
        $free = $this->record('Find This Unit', 'UNIFIED-SEARCH-CS-1');
        $linked = $this->record('Other Unit', 'UNIFIED-SEARCH-CS-2');
        $pending = $this->paymentRequest('UNIFIED-SEARCH-RFP-1', 'UNIFIED-SEARCH-SERIES-1', PaymentRequest::STATUS_FOR_APPROVAL, $linked);
        $this->paymentRequest('UNIFIED-SEARCH-RFP-2', 'UNIFIED-SEARCH-SERIES-2', 'Approved');

        $response = $this->actingAs($this->staff)->followingRedirects()->get(route('rfp.index', [
            'scope' => 'requests',
            'unit_search' => $free->cs_no,
            'request_search' => $pending->request_series_code,
            'unit_status' => 'for_request',
            'rfp_status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'per_page' => 20,
        ]))->assertOk();
        $xpath = $this->xpath($response);

        $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length);
        $this->assertSame(1, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);
        $this->assertStringNotContainsString($free->cs_no, $xpath->evaluate('string(//table/tbody)'));
        $this->assertStringContainsString($pending->request_series_code, $xpath->evaluate('string(//table/tbody)'));
        $this->assertStringNotContainsString('UNIFIED-SEARCH-SERIES-2', $xpath->evaluate('string(//table/tbody)'));

        $this->actingAs($this->staff)->followingRedirects()->get(route('rfp.index', [
            'scope' => 'requests', 'rfp_status' => 'Approved', 'per_page' => 20,
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $this->actingAs($this->staff)->get(route('lto.index', [
            'scope' => 'units', 'unit_status' => 'for_request', 'per_page' => 20,
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
    }

    public function test_unit_creation_and_request_approval_have_separate_role_scoped_selection_controls(): void
    {
        $free = $this->record('Selectable Unit', 'UNIFIED-SELECT-CS-1');
        $linked = $this->record('Unavailable Unit', 'UNIFIED-SELECT-CS-2');
        $pending = $this->paymentRequest('UNIFIED-SELECT-RFP-1', 'UNIFIED-SELECT-SERIES-1', PaymentRequest::STATUS_FOR_APPROVAL, $linked);
        $approved = $this->paymentRequest('UNIFIED-SELECT-RFP-2', 'UNIFIED-SELECT-SERIES-2', 'Approved');

        $staffResponse = $this->actingAs($this->staff)->get(route('lto.index', ['scope' => 'units', 'per_page' => 20]))->assertOk();
        $staffXpath = $this->xpath($staffResponse);
        $this->assertSame(2, $staffXpath->query('//table/tbody/tr[@data-row-kind="unit"]//input[@data-unit-select]')->length);
        $this->assertSame(0, $staffXpath->query('//table//input[@data-rfp-select]')->length);
        $this->assertSame(0, $staffXpath->query('//form[@data-unit-selection]')->length);
        $this->assertSame(1, $staffXpath->query('//button[@data-vehicle-rfp-proceed]')->length);
        $this->assertSame(0, $staffXpath->query('//*[@data-batch-approve or @data-batch-reject]')->length);
        $this->assertFalse($this->unitCheckbox($staffXpath, $free->cs_no)->hasAttribute('disabled'));
        $this->assertTrue($this->unitCheckbox($staffXpath, $linked->cs_no)->hasAttribute('disabled'));

        $supervisorResponse = $this->actingAs($this->supervisor)->followingRedirects()->get(route('rfp.index', ['scope' => 'requests', 'per_page' => 20]))->assertOk();
        $supervisorXpath = $this->xpath($supervisorResponse);
        $this->assertSame(0, $supervisorXpath->query('//table//input[@data-unit-select]')->length);
        $this->assertSame(2, $supervisorXpath->query('//table/tbody/tr[@data-row-kind="request"]//input[@data-rfp-select]')->length);
        $this->assertSame(1, $supervisorXpath->query('//*[@data-batch-approve]')->length);
        $this->assertSame(1, $supervisorXpath->query('//*[@data-batch-reject]')->length);
        $this->assertFalse($this->requestCheckbox($supervisorXpath, $pending->id)->hasAttribute('disabled'));
        $this->assertTrue($this->requestCheckbox($supervisorXpath, $approved->id)->hasAttribute('disabled'));
        $this->assertSame(0, $supervisorXpath->query('//form[@data-unit-selection]')->length);
    }

    public function test_legacy_queue_filters_are_preserved_in_the_table_without_summary_cards(): void
    {
        $request = $this->paymentRequest('UNIFIED-LEGACY-RFP', 'UNIFIED-LEGACY-SERIES', PaymentRequest::STATUS_FOR_APPROVAL);

        $response = $this->actingAs($this->staff)->followingRedirects()->get(route('rfp.queue', [
            'search' => $request->rfp_number,
            'from_region' => 'NCR',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
        ]))->assertOk();
        $xpath = $this->xpath($response);

        $this->assertSame(1, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);
        $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length);
        $this->assertSame($request->rfp_number, $xpath->evaluate('string(//input[@name="search"]/@value)'));
        $this->assertSame(0, $xpath->query('//a[contains(@class, "stat-card")]')->length);
        $this->assertSame('requests', $xpath->evaluate('string(//form[@data-processing-filters]/input[@name="scope"]/@value)'));
        $this->assertSame('NCR', $xpath->evaluate('string(//select[@name="area"]/option[@selected]/@value)'));
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $xpath->evaluate('string(//select[@name="rfp_status"]/option[@selected]/@value)'));
    }

    public function test_default_view_shows_all_entries_and_keeps_secondary_filters_collapsed(): void
    {
        $free = $this->record('Default Available', 'DEFAULT-FREE');
        $linked = $this->record('Already Requested', 'DEFAULT-LINKED');
        $finished = $this->record('Finished Registration', 'DEFAULT-FINISHED');
        $shortPayment = $this->record('Short Payment Requested', 'DEFAULT-SHORT');
        $retry = $this->record('Rejected Request', 'DEFAULT-RETRY');
        $this->paymentRequest('DEFAULT-PENDING', 'DEFAULT-SERIES-PENDING', PaymentRequest::STATUS_FOR_APPROVAL, $linked);
        $this->paymentRequest('DEFAULT-CLOSED', 'DEFAULT-SERIES-CLOSED', 'Finished', $finished);
        $this->paymentRequest('DEFAULT-REJECTED', 'DEFAULT-SERIES-REJECTED', 'Rejected', $retry);
        $this->paymentRequest('DEFAULT-SHORT-RFP', 'DEFAULT-SERIES-SHORT', 'Paid', $shortPayment)
            ->update(['request_type' => 'LTO Fees - Short Payment']);

        foreach (['lto.index', 'rfp.index'] as $routeName) {
            $response = $this->actingAs($this->staff)->followingRedirects()->get(route($routeName, ['per_page' => 20]))->assertOk()->assertViewIs('lto.index');
            $xpath = $this->xpath($response);
            $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " unified-overview ")]')->length);
            $this->assertSame(0, $xpath->query('//select[@name="scope"]')->length);
            $this->assertSame(1, $xpath->query('//select[@name="request_type"]')->length);
            $this->assertSame('All Entry', $xpath->evaluate('string(//select[@name="request_type"]/option[@selected])'));
            $this->assertSame('', $xpath->evaluate('string(//select[@name="request_type"]/option[@selected]/@value)'));
            $this->assertSame(1, $xpath->query('//div[@class="unified-filter-primary"]//select[@name="request_type"]')->length);
            $this->assertSame(5, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length);
            $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);
            $body = $xpath->evaluate('string(//table/tbody)');
            $this->assertStringContainsString($free->cs_no, $body);
            $this->assertStringContainsString($retry->cs_no, $body);
            $this->assertStringContainsString($linked->cs_no, $body);
            $this->assertStringContainsString($finished->cs_no, $body);
            $this->assertStringContainsString($shortPayment->cs_no, $body);
            $this->assertStringNotContainsString('RFP / Series code', $xpath->evaluate('string(//table/thead)'));
            $this->assertSame(1, $xpath->query('//input[@type="search"]')->length);
            $this->assertSame(0, $xpath->query('//input[@name="unit_search" or @name="request_search"]')->length);
            $this->assertSame(1, $xpath->query('//details[contains(@class,"unified-more-filters") and not(@open)]')->length);
            $this->assertSame(4, $xpath->query('//details[contains(@class,"unified-more-filters")]//select')->length);
            $this->assertSame($xpath->query('//table/thead/tr/th')->length, $xpath->query('//table/tbody/tr[@data-row-kind="unit"][1]/td')->length);
        }
    }

    public function test_request_type_filter_limits_requests_and_all_entry_restores_vehicle_rows(): void
    {
        $this->record('Available Unit', 'TYPE-FREE');
        $registration = $this->paymentRequest('TYPE-REGISTRATION', 'TYPE-REGISTRATION-SERIES', 'Approved');
        $shortPayment = $this->paymentRequest('TYPE-SHORT', 'TYPE-SHORT-SERIES', 'Paid');
        $shortPayment->update(['request_type' => 'LTO Fees - Short Payment']);

        foreach ([$registration, $shortPayment] as $paymentRequest) {
            $response = $this->actingAs($this->staff)->get(route('lto.index', [
                'request_type' => $paymentRequest->request_type,
            ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['rfp']->id === $paymentRequest->id);
            $xpath = $this->xpath($response);
            $this->assertSame($paymentRequest->request_type, $xpath->evaluate('string(//select[@name="request_type"]/option[@selected]/@value)'));
            $this->assertSame(0, $xpath->query('//details[contains(@class,"unified-more-filters") and @open]')->length);
            $this->assertSame(0, $xpath->query('//a[contains(@class,"stat-card")]')->length);
            $this->assertSame(3, $xpath->query('//div[@class="unified-actions"]/*')->length);
            $this->assertSame(1, $xpath->query('//div[@class="unified-actions"]/button[@data-export-table]')->length);
            $this->assertSame(1, $xpath->query('//div[@class="unified-actions"]/button[@data-open-dialog="importModal"]')->length);
            $this->assertSame(1, $xpath->query('//div[@class="unified-actions"]/a[@href="'.route('lto.create').'" and contains(@class,"btn-primary") and normalize-space(.)="New Entry"]')->length);
        }

        $this->actingAs($this->staff)->get(route('lto.index', ['request_type' => '']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['kind'] === 'unit');
        $this->actingAs($this->staff)->followingRedirects()->get(route('rfp.index', ['request_type' => '']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['kind'] === 'unit');
    }

    public function test_for_rfp_choice_shows_only_eligible_units(): void
    {
        $available = $this->record('Available Unit', 'FOR-RFP-AVAILABLE');
        $linked = $this->record('Requested Unit', 'FOR-RFP-LINKED');
        $this->paymentRequest('FOR-RFP-REQUEST', 'FOR-RFP-SERIES', 'Approved', $linked);
        $this->record('Closed Unit', 'FOR-RFP-CLOSED', ['status' => 'Closed']);
        $this->record('Short Payment Unit', 'FOR-RFP-SHORT', ['status' => 'For Short Payment']);

        $response = $this->actingAs($this->staff)->get(route('lto.index', [
            'request_type' => 'for_rfp',
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $available->id);
        $xpath = $this->xpath($response);
        $this->assertSame('For RFP', $xpath->evaluate('string(//select[@name="request_type"]/option[@selected])'));
        $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);

        $this->actingAs($this->staff)->get(route('lto.index', [
            'request_type' => 'for_rfp', 'search' => 'No matching unit',
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
    }

    public function test_one_search_finds_unrequested_units_request_fields_and_requested_vehicle_details(): void
    {
        $free = $this->record('Available Search Customer', 'GLOBAL-FREE');
        $linked = $this->record('Linked Search Customer', 'GLOBAL-LINKED', ['engine_no' => 'GLOBAL-ENGINE']);
        $request = $this->paymentRequest('GLOBAL-RFP', 'GLOBAL-SERIES', PaymentRequest::STATUS_FOR_APPROVAL, $linked);

        foreach ([$free->cs_no, $linked->cs_no, $linked->customer, $linked->engine_no, $request->rfp_number, $request->request_series_code, $request->check_pay_to] as $term) {
            $isFree = $term === $free->cs_no;
            foreach (['lto.index', 'rfp.index'] as $routeName) {
                $response = $this->actingAs($this->staff)->followingRedirects()->get(route($routeName, ['search' => $term]))->assertOk();
                $xpath = $this->xpath($response);
                $this->assertSame(1, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length, $term);
                $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length, $term);
                $this->assertStringContainsString($isFree ? $free->cs_no : $request->request_series_code, $xpath->evaluate('string(//table/tbody)'));
            }
        }
    }

    public function test_search_finds_preserved_vehicle_details_when_the_vehicle_was_deleted(): void
    {
        $request = $this->paymentRequest('SNAPSHOT-RFP', 'SNAPSHOT-SERIES', 'Approved');
        $request->items()->create([
            'item_description' => 'Registration fee', 'amount' => 5000,
            'unit_snapshot' => ['cs_no' => 'DELETED-VEHICLE-CS', 'customer' => 'Preserved Customer'],
        ]);

        $this->actingAs($this->staff)->get(route('lto.index', ['scope' => 'requests', 'search' => 'DELETED-VEHICLE-CS']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['rfp']->id === $request->id);
    }

    public function test_search_for_a_linked_vehicle_respects_dealer_area_visibility(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR',
        ]);
        $visible = $this->record('Visible Customer', 'VISIBLE-SEARCH-CS');
        $hidden = $this->record('Hidden Customer', 'HIDDEN-SEARCH-CS', ['region' => 'CEBU', 'branch' => 'MITSUBISHI MANDAUE', 'brand' => 'MITSUBISHI']);
        $request = $this->paymentRequest('BRANCH-RFP', 'BRANCH-SERIES', PaymentRequest::STATUS_FOR_APPROVAL, $visible);
        $request->items()->create(['lto_record_id' => $hidden->id, 'item_description' => 'Fee', 'amount' => 5000]);

        $this->actingAs($dealer)->get(route('lto.index', ['search' => $hidden->cs_no]))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->actingAs($dealer)->get(route('lto.index', ['scope' => 'requests', 'search' => $visible->cs_no]))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->assertSee($visible->cs_no)->assertDontSee($hidden->cs_no);
    }

    private function record(string $customer, string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => $customer,
            'cs_no' => $csNo,
            'status' => 'Encoded',
        ], $overrides));
    }

    private function paymentRequest(string $number, string $series, string $status, ?LtoRecord $record = null): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => $number,
            'request_series_code' => $series,
            'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => 'Unified Payee',
            'total_amount' => 5000,
            'status' => $status,
            'requested_by' => $this->staff->id,
            'requested_date' => '2026-10-19',
        ]);

        if ($record) {
            $request->items()->create([
                'lto_record_id' => $record->id,
                'item_description' => 'Registration fee',
                'amount' => 5000,
            ]);
        }

        return $request;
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

    private function rowsContaining(\DOMNodeList $rows, string $value): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if (str_contains($row->textContent, $value)) {
                $count++;
            }
        }

        return $count;
    }

    private function rowContaining(\DOMNodeList $rows, string $value): ?DOMElement
    {
        foreach ($rows as $row) {
            if ($row instanceof DOMElement && str_contains($row->textContent, $value)) {
                return $row;
            }
        }

        return null;
    }

    private function unitCheckbox(DOMXPath $xpath, string $csNo): DOMElement
    {
        $checkbox = $xpath->query('//table//input[@data-unit-select and @aria-label="Select unit '.$csNo.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $checkbox);

        return $checkbox;
    }

    private function requestCheckbox(DOMXPath $xpath, int $id): DOMElement
    {
        $checkbox = $xpath->query('//table//input[@data-rfp-select and @value="'.$id.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $checkbox);

        return $checkbox;
    }
}
