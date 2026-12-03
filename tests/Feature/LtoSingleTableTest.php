<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoSingleTableTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_all_scopes_and_request_type_filters_use_one_row_per_vehicle_and_the_current_columns(): void
    {
        $free = $this->record('SINGLE-FREE');
        $first = $this->record('SINGLE-FIRST');
        $second = $this->record('SINGLE-SECOND');
        $registration = $this->paymentRequest('SINGLE-REG', LtoRequestWorkflow::REGISTRATION, 'Approved', [$first, $second]);
        $this->paymentRequest('SINGLE-SHORT', LtoRequestWorkflow::SHORT_PAYMENT, 'Paid', [$first]);

        foreach ([
            [[], [$free->id, $first->id, $second->id]],
            [['scope' => 'all'], [$free->id, $first->id, $second->id]],
            [['scope' => 'units'], [$free->id, $first->id, $second->id]],
            [['scope' => 'unrequested'], [$free->id]],
            [['scope' => 'requests'], [$first->id, $second->id]],
            [['request_type' => LtoRequestWorkflow::REGISTRATION], [$first->id, $second->id]],
            [['request_type' => LtoRequestWorkflow::SHORT_PAYMENT], [$first->id]],
            [['scope' => 'requests', 'request_type' => LtoRequestWorkflow::REGISTRATION], [$first->id, $second->id]],
        ] as [$filters, $expectedIds]) {
            $response = $this->get(route('lto.index', $filters))->assertOk()->assertViewIs('lto.index');
            $this->assertVehicleRows($response, $expectedIds);
            $xpath = $this->xpath($response);
            $this->assertSame(array_keys(VehicleFields::tableDefinitions()), array_map(
                fn ($header) => $header->getAttribute('data-sort-field'),
                iterator_to_array($xpath->query('//table/thead/tr/th[@data-sort-field]')),
            ));
            $this->assertStringNotContainsString('RFP / Series code', $xpath->evaluate('string(//table/thead)'));
            $this->assertStringNotContainsString('Request availability', $xpath->evaluate('string(//table/thead)'));
        }

        $xpath = $this->xpath($this->get(route('lto.index', ['scope' => 'requests']))->assertOk());
        $this->assertSame(2, $xpath->query('//table/tbody//a[@href="'.route('rfp.show', $registration).'"]')->length);
    }

    public function test_request_type_and_status_must_match_the_same_request_for_a_vehicle(): void
    {
        $mixed = $this->record('SAME-REQUEST-MIXED');
        $matching = $this->record('SAME-REQUEST-MATCH');
        $this->paymentRequest('MIXED-REG', LtoRequestWorkflow::REGISTRATION, 'Approved', [$mixed]);
        $this->paymentRequest('MIXED-SHORT', LtoRequestWorkflow::SHORT_PAYMENT, 'Paid', [$mixed]);
        $this->paymentRequest('MATCH-SHORT', LtoRequestWorkflow::SHORT_PAYMENT, 'Approved', [$matching]);

        $response = $this->get(route('lto.index', [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'rfp_status' => 'Approved',
        ]))->assertOk();
        $this->assertVehicleRows($response, [$matching->id]);
        $this->assertStringNotContainsString($mixed->cs_no, $this->xpath($response)->evaluate('string(//table/tbody)'));

        $this->assertVehicleRows($this->get(route('lto.index', [
            'scope' => 'requests', 'rfp_status' => 'Paid',
        ]))->assertOk(), [$mixed->id]);
    }

    public function test_supervisors_can_select_each_pending_request_once_across_its_vehicle_rows(): void
    {
        $first = $this->record('APPROVAL-FIRST');
        $second = $this->record('APPROVAL-SECOND');
        $pending = $this->paymentRequest('APPROVAL-PENDING', LtoRequestWorkflow::REGISTRATION, PaymentRequest::STATUS_FOR_APPROVAL, [$first, $second]);
        $approved = $this->paymentRequest('APPROVAL-APPROVED', LtoRequestWorkflow::SHORT_PAYMENT, 'Approved', [$first]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR',
        ]);

        $response = $this->actingAs($supervisor)->get(route('lto.index', ['scope' => 'requests']))->assertOk();
        $this->assertVehicleRows($response, [$first->id, $second->id]);
        $xpath = $this->xpath($response);
        $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="unit"]//input[@data-rfp-select]')->length);
        $this->assertSame(2, $xpath->query('//table//input[@data-unit-select]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-batch-approve]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-batch-reject]')->length);

        $response = $this->actingAs($this->staff)->get(route('lto.index', ['scope' => 'requests']))->assertOk();
        $this->assertVehicleRows($response, [$first->id, $second->id]);
        $xpath = $this->xpath($response);
        $this->assertSame(0, $xpath->query('//table//input[@data-rfp-select]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-batch-approve or @data-batch-reject]')->length);
    }

    public function test_request_filters_retain_vehicle_and_request_visibility_for_staff_and_dealers(): void
    {
        $local = $this->record('SCOPED-LOCAL');
        $foreign = $this->record('SCOPED-FOREIGN', ['region' => 'CEBU', 'branch' => 'HONDA CEBU']);
        $this->paymentRequest('SCOPED-LOCAL-RFP', LtoRequestWorkflow::REGISTRATION, 'Processing', [$local]);
        $hidden = $this->paymentRequest('SCOPED-FOREIGN-RFP', LtoRequestWorkflow::REGISTRATION, 'Approved', [$foreign], ['from_region' => 'CEBU']);
        $hidden->items()->create(['lto_record_id' => $local->id, 'item_description' => 'Foreign request attachment', 'amount' => 5000]);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);

        foreach ([$this->staff, $dealer] as $user) {
            $this->actingAs($user);
            $response = $this->get(route('lto.index', ['scope' => 'requests']))->assertOk();
            $this->assertVehicleRows($response, [$local->id]);
            $tableText = $this->xpath($response)->evaluate('string(//table/tbody)');
            $this->assertStringNotContainsString($foreign->cs_no, $tableText);
            $this->assertStringNotContainsString($hidden->rfp_number, $tableText);
            $this->assertVehicleRows($this->get(route('lto.index', [
                'request_type' => LtoRequestWorkflow::REGISTRATION, 'rfp_status' => 'Approved',
            ]))->assertOk(), []);
            $this->assertVehicleRows($this->get(route('lto.index', [
                'scope' => 'requests', 'search' => $hidden->rfp_number,
            ]))->assertOk(), []);
        }
    }

    public function test_legacy_request_queue_routes_return_to_lto_and_preserve_request_status_filters(): void
    {
        foreach ([
            ['rfp.queue', []],
            ['rfp.index', ['tab' => 'requests']],
            ['rfp.index', ['tab' => 'queue']],
        ] as [$route, $parameters]) {
            $this->get(route($route, $parameters))->assertRedirect(route('lto.index'));
            $this->get(route($route, [...$parameters, 'search' => 'ABC', 'status' => 'Approved']))
                ->assertRedirect(route('lto.index', ['search' => 'ABC', 'rfp_status' => 'Approved']));
        }
    }

    public function test_release_month_filters_units_and_linked_requests_by_release_date_and_preserves_other_filters(): void
    {
        $first = $this->record('MONTH-FIRST', ['release_date' => '2026-10-01']);
        $last = $this->record('MONTH-LAST', ['release_date' => '2026-10-31']);
        $free = $this->record('MONTH-FREE', ['release_date' => '2026-10-15']);
        $previous = $this->record('MONTH-PREVIOUS', ['release_date' => '2026-09-30']);
        $this->record('MONTH-NEXT', ['release_date' => '2026-11-01']);
        $this->record('MONTH-OTHER-YEAR', ['release_date' => '2025-10-15']);
        $this->record('MONTH-UNDATED');
        $this->record('MONTH-OTHER-AREA', ['release_date' => '2026-10-15', 'region' => 'CEBU']);
        $this->paymentRequest('MONTH-RFP', LtoRequestWorkflow::REGISTRATION, 'Approved', [$first, $last, $previous], [
            'requested_date' => '2026-09-10',
        ]);

        $filters = ['release_month' => '2026-10', 'per_page' => 100];
        $response = $this->get(route('lto.index', $filters))->assertOk();
        $this->assertVehicleRows($response, [$first->id, $last->id, $free->id]);
        $xpath = $this->xpath($response);
        $this->assertSame('2026-10', $xpath->evaluate('string(//input[@type="month" and @name="release_month"]/@value)'));
        $this->assertStringContainsString('October 2026', $xpath->evaluate('string(//div[contains(@class,"unified-filter-summary")])'));

        $this->assertVehicleRows($this->get(route('lto.index', [...$filters, 'scope' => 'requests']))->assertOk(), [$first->id, $last->id]);
        $this->assertVehicleRows($this->get(route('lto.index', [
            ...$filters, 'request_type' => LtoRequestWorkflow::REGISTRATION, 'rfp_status' => 'Approved',
        ]))->assertOk(), [$first->id, $last->id]);
        $this->assertVehicleRows($this->get(route('lto.index', [
            ...$filters, 'unit_status' => 'for_request', 'search' => 'MONTH-FREE', 'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI', 'area' => 'NCR',
        ]))->assertOk(), [$free->id]);
        $this->assertVehicleRows($this->followingRedirects()->get(route('rfp.queue', [
            ...$filters, 'status' => 'Approved',
        ]))->assertOk(), [$first->id, $last->id]);
        $this->get(route('lto.index', ['release_month' => '', 'per_page' => 100]))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 7);
        $this->get(route('dashboard', ['release_month' => '2026-10']))->assertOk()
            ->assertViewHas('totalUnits', 7)
            ->assertDontSee('Released This Month')
            ->assertDontSee('name="release_month"', false);
    }

    public function test_release_month_rejects_invalid_months(): void
    {
        foreach (['2026-13', 'October', '2026-10-01', '2026-1'] as $month) {
            $this->getJson(route('lto.index', ['release_month' => $month]))
                ->assertUnprocessable()->assertJsonValidationErrors('release_month');
        }
    }

    public static function dashboardRoles(): array
    {
        $roles = [...User::getRoles(), User::ROLE_DEALER_GM];

        return array_map(fn (string $role) => [$role], $roles);
    }

    #[DataProvider('dashboardRoles')]
    public function test_vehicle_records_hide_status_controls_for_every_role_and_keep_dashboard_links_working(string $role): void
    {
        $user = User::factory()->create([
            'role' => $role, 'status' => 'active', 'region' => 'NCR',
            'branch' => 'HONDA MAKATI', 'brand' => 'HONDA',
        ]);
        $this->actingAs($user);
        $dashboard = $this->xpath($this->get(route('dashboard'))->assertOk());
        $table = $this->get(route('lto.index'))->assertOk()
            ->assertDontSee('Completion Status')->assertDontSee('Transmittal Status');
        $this->assertSame(0, $this->xpath($table)->query('//select[@name="unit_status" or @name="transmittal_status"]')->length);

        foreach (LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS as $status => $label) {
            $url = route('lto.index', ['scope' => 'units', 'transmittal_status' => $status]);
            $link = $dashboard->query('//section[@aria-labelledby="dashboardCustomerTransmittalTitle"]//a[@href="'.$url.'"]/span[@class="dashboard-ongoing-status-label"]')->item(0);
            $this->assertNotNull($link);
            $this->assertSame($label, trim($link->textContent));
        }

        $filtered = $this->get(route('lto.index', ['scope' => 'units', 'transmittal_status' => 'pending_transit']))
            ->assertOk()->assertDontSee('Completion Status')->assertDontSee('Transmittal Status');
        $xpath = $this->xpath($filtered);
        $this->assertSame(0, $xpath->query('//select[@name="unit_status" or @name="transmittal_status"]')->length);
        $this->assertSame('pending_transit', $xpath->evaluate('string(//form[@data-processing-filters]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
    }

    public function test_ongoing_registration_filter_is_removed_from_the_table(): void
    {
        $ongoing = $this->record('ONGOING-STATUS', ['status' => 'On Going']);
        $registration = $this->record('ONGOING-REGISTRATION');
        $this->paymentRequest('ONGOING-RFP', LtoRequestWorkflow::REGISTRATION, 'Approved', [$registration]);
        $unrequested = $this->record('ONGOING-UNREQUESTED');
        $this->record('ONGOING-HIDDEN', ['status' => 'On Going', 'region' => 'CEBU']);

        $response = $this->get(route('lto.index', ['unit_status' => 'on_going']))->assertOk();
        $this->assertVehicleRows($response, [$ongoing->id, $registration->id, $unrequested->id]);
        $xpath = $this->xpath($response);
        $this->assertSame(0, $xpath->query('//form[@data-processing-filters]//*[@name="unit_status"]')->length);
    }

    public function test_registration_transfer_filter_only_shows_visible_units_awaiting_transfer(): void
    {
        $pending = $this->record('TRANSFER-PENDING', ['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL]);
        $this->record('TRANSFER-ACCEPTED', ['transfer_status' => 'Transferred']);
        $this->record('TRANSFER-REJECTED', ['transfer_status' => AreaTransferRequest::STATUS_REJECTED]);
        $this->record('TRANSFER-NONE');
        $this->record('TRANSFER-HIDDEN', ['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'region' => 'CEBU']);

        $response = $this->get(route('lto.index', ['unit_status' => 'registration_transfer']))->assertOk();
        $this->assertVehicleRows($response, [$pending->id]);
        $xpath = $this->xpath($response);
        $this->assertSame('registration_transfer', $xpath->evaluate('string(//form[@data-processing-filters]/input[@type="hidden" and @name="unit_status"]/@value)'));
    }

    public function test_request_back_and_cancel_links_have_a_table_destination(): void
    {
        $record = $this->record('BACK-AVAILABLE');
        $rfp = $this->paymentRequest('BACK-RFP', LtoRequestWorkflow::REGISTRATION, 'Processing', []);

        $pages = [
            [$this->get(route('rfp.show', $rfp))->assertOk(), 1],
            [$this->get(route('rfp.create', ['record_ids' => [$record->id]]))->assertOk(), 2],
            [$this->withSession(['_old_input' => [
                'items' => [['item_description' => 'Imported fee', 'amount' => '5000.00']],
            ]])->get(route('rfp.import'))->assertOk(), 2],
        ];

        foreach ($pages as [$response, $expectedLinks]) {
            $links = $this->xpath($response)->query('//a[@data-back-link or @data-rfp-table-back]');
            $this->assertCount($expectedLinks, $links);
            foreach ($links as $link) {
                $this->assertSame(route('lto.index'), $link->getAttribute('href'));
            }
        }
    }

    private function assertVehicleRows(TestResponse $response, array $expectedIds): void
    {
        $response->assertViewHas('rows', function ($rows) use ($expectedIds) {
            $this->assertTrue($rows->every(fn ($row) => $row['kind'] === 'unit'));
            $this->assertEqualsCanonicalizing($expectedIds, $rows->pluck('record.id')->all());
            $this->assertSame(count($expectedIds), $rows->total());

            return true;
        });
        $xpath = $this->xpath($response);
        $this->assertSame(0, $xpath->query('//table/tbody/tr[@data-row-kind="request"]')->length);
        $this->assertSame(count($expectedIds), $xpath->query('//table/tbody/tr[@data-row-kind="unit"]')->length);
    }

    public function test_lto_table_has_rfp_grouping_toggle_and_row_request_attributes(): void
    {
        $first = $this->record('GROUP-1');
        $second = $this->record('GROUP-2');
        $request = $this->paymentRequest('REQ-GROUP-TEST', LtoRequestWorkflow::REGISTRATION, 'Approved', [$first, $second]);

        $response = $this->get(route('lto.index'));
        $response->assertOk();

        $xpath = $this->xpath($response);
        // Verify group toggle button is beside unified-result-count and defaulted to individual (aria-pressed="false")
        $buttonNodes = $xpath->query('//span[contains(@class, "unified-result-count")]/following-sibling::button[@data-toggle-rfp-grouping]');
        $this->assertSame(1, $buttonNodes->length);
        $this->assertSame('false', $buttonNodes->item(0)->getAttribute('aria-pressed'));

        // Verify rows carry request linking attributes
        $firstRowNodes = $xpath->query('//tr[@id="lto-vehicle-row-'.$first->id.'"]');
        $this->assertSame(1, $firstRowNodes->length);
        $firstRow = $firstRowNodes->item(0);
        $this->assertSame((string) $request->id, $firstRow->getAttribute('data-primary-request-id'));
        $this->assertStringContainsString('REQ-GROUP-TEST', $firstRow->getAttribute('data-linked-requests'));

        // Verify group slot and group badge cell are present for in-row distinguishing
        $this->assertSame(1, $xpath->query('//tr[@id="lto-vehicle-row-'.$first->id.'"]//*[@data-group-slot]')->length);
        $this->assertSame(1, $xpath->query('//tr[@id="lto-vehicle-row-'.$first->id.'"]//*[@data-group-badge-cell]')->length);

        // Also test multi-select short payment request linking
        $third = $this->record('GROUP-3');
        $fourth = $this->record('GROUP-4');
        $spRequest = $this->paymentRequest('REQ-SP-GROUP', LtoRequestWorkflow::SHORT_PAYMENT, 'Approved', [$third, $fourth]);

        $spResponse = $this->get(route('lto.index'))->assertOk();
        $spXpath = $this->xpath($spResponse);
        $thirdRow = $spXpath->query('//tr[@id="lto-vehicle-row-'.$third->id.'"]')->item(0);
        $this->assertNotNull($thirdRow);
        $this->assertSame((string) $spRequest->id, $thirdRow->getAttribute('data-primary-request-id'));
        $this->assertSame('Short Payment', $thirdRow->getAttribute('data-primary-request-type'));
        $this->assertStringContainsString('REQ-SP-GROUP', $thirdRow->getAttribute('data-linked-requests'));
    }

    private function record(string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'cs_no' => $csNo, 'customer' => 'Customer '.$csNo, 'brand' => 'HONDA',
            'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ], $attributes));
    }

    private function paymentRequest(string $number, string $type, string $status, array $records, array $attributes = []): PaymentRequest
    {
        $request = PaymentRequest::create(array_replace([
            'rfp_number' => $number, 'request_series_code' => $number, 'request_type' => $type,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'payment_mode' => 'Check',
            'total_amount' => 5000, 'status' => $status, 'requested_by' => $this->staff->id,
        ], $attributes));
        foreach ($records as $record) {
            $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Vehicle fee', 'amount' => 5000]);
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
}
