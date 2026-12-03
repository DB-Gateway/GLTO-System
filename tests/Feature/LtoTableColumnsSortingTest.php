<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LtoTableColumnsSortingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => null,
        ]));
    }

    public function test_lto_table_includes_registration_identity_columns_and_keeps_requested_vehicles_visible(): void
    {
        $free = $this->record('FREE-UNIT');
        $linked = $this->record('LINKED-UNIT', ['branch' => 'HYUNDAI MAKATI', 'brand' => 'HYUNDAI']);
        $rfp = $this->paymentRequest('LINKED-RFP', $linked);

        $response = $this->get(route('lto.index'))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2 && $rows->every(fn ($row) => $row['kind'] === 'unit'));
        $xpath = $this->xpath($response);
        $headers = $xpath->query('//table/thead/tr/th[@data-sort-field]');
        $this->assertSame([
            'customer', 'cs_no', 'model', 'color', 'branch', 'plate_assignment', 'region',
            'release_date', 'engine_no', 'chassis_no', 'mv_file_no', 'address', 'yana_status',
        ], array_map(fn ($node) => $node->getAttribute('data-sort-field'), iterator_to_array($headers)));
        $this->assertSame(15, $xpath->query('//table/thead/tr/th')->length);
        $this->assertSame(15, $xpath->query('//table/tbody/tr[1]/td')->length);
        $this->assertSame('AREA', $xpath->evaluate('string(//th[@data-sort-field="region"]/a/span[1])'));
        $this->assertStringNotContainsString('RFP / Series code', $xpath->evaluate('string(//table/thead)'));
        $this->assertStringContainsString($free->cs_no, $xpath->evaluate('string(//table/tbody)'));
        $this->assertStringContainsString('HYUNDAI MAKATI', $xpath->evaluate('string(//table/tbody)'));
        $this->assertSame(1, $xpath->query('//table/tbody//a[@href="'.route('rfp.show', $rfp).'"]')->length);
        $this->assertSame(1, $xpath->query('//input[@data-unit-select and @value="'.$linked->id.'" and @disabled]')->length);
    }

    public function test_each_template_header_sorts_all_matching_vehicles_before_pagination_in_both_directions(): void
    {
        $first = $this->record('001', [
            'customer' => 'Alpha', 'model' => 'A Model', 'color' => 'Black', 'branch' => 'HONDA ALABANG',
            'region' => 'NCR', 'release_date' => '2026-01-01', 'engine_no' => '001', 'chassis_no' => '001', 'yana_status' => 'Closed',
            'mv_file_no' => '001', 'plate_assignment' => 'AAA001', 'address' => '1 Alpha Street',
        ]);
        $last = $this->record('999', [
            'customer' => 'Zulu', 'model' => 'Z Model', 'color' => 'White', 'branch' => 'HONDA MAKATI',
            'region' => 'SOUTH LUZON', 'release_date' => '2026-10-01', 'engine_no' => '999', 'chassis_no' => '999', 'yana_status' => 'For Request',
            'mv_file_no' => '999', 'plate_assignment' => 'ZZZ999', 'address' => '9 Zulu Street',
        ]);

        foreach (array_keys(VehicleFields::tableDefinitions()) as $field) {
            foreach (['asc' => $first, 'desc' => $last] as $direction => $expected) {
                $this->get(route('lto.index', ['sort_by' => $field, 'sort_order' => $direction, 'per_page' => 1]))
                    ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 2 && $rows->first()['record']->is($expected));
            }
        }
    }

    public function test_header_links_toggle_direction_preserve_filters_and_restart_pagination(): void
    {
        $this->record('SORT-1');
        $this->record('SORT-2');
        $filters = [
            'scope' => 'units', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'area' => 'NCR',
            'search' => 'Customer', 'sort_by' => 'customer', 'sort_order' => 'asc', 'page' => 2, 'per_page' => 1,
        ];
        $xpath = $this->xpath($this->get(route('lto.index', $filters))->assertOk());
        $this->assertSame('ascending', $xpath->evaluate('string(//th[@data-sort-field="customer"]/@aria-sort)'));
        parse_str(parse_url($xpath->evaluate('string(//th[@data-sort-field="customer"]/a/@href)'), PHP_URL_QUERY), $toggle);
        $this->assertSame('desc', $toggle['sort_order']);
        $this->assertArrayNotHasKey('page', $toggle);
        foreach (['scope', 'brand', 'branch', 'area', 'search', 'per_page'] as $filter) {
            $this->assertSame((string) $filters[$filter], $toggle[$filter]);
        }
        parse_str(parse_url($xpath->evaluate('string(//th[@data-sort-field="branch"]/a/@href)'), PHP_URL_QUERY), $otherHeader);
        $this->assertSame('branch', $otherHeader['sort_by']);
        $this->assertSame('asc', $otherHeader['sort_order']);
        $this->assertSame(1, $xpath->query('//form[@data-processing-filters]/input[@name="sort_by" and @value="customer"]')->length);
    }

    public function test_an_explicit_sort_column_defaults_to_ascending_in_the_query_and_header(): void
    {
        $first = $this->record('DEFAULT-A', ['customer' => 'Alpha']);
        $this->record('DEFAULT-Z', ['customer' => 'Zulu']);
        $response = $this->get(route('lto.index', ['sort_by' => 'customer']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->first()['record']->is($first));
        $xpath = $this->xpath($response);
        $this->assertSame('ascending', $xpath->evaluate('string(//th[@data-sort-field="customer"]/@aria-sort)'));
    }

    public function test_request_scope_sorts_vehicle_rows_and_keeps_snapshot_requests_available_in_details(): void
    {
        $linked = $this->record('REQUEST-Z', ['customer' => 'Zulu']);
        $this->paymentRequest('REQUEST-Z', $linked);
        $first = $this->record('REQUEST-A', ['customer' => 'Alpha']);
        $this->paymentRequest('REQUEST-A', $first);
        $preserved = $this->paymentRequest('REQUEST-PRESERVED');
        $preserved->items()->create([
            'item_description' => 'Preserved unit', 'amount' => 5000,
            'unit_snapshot' => ['customer' => 'Alpha', 'cs_no' => 'DELETED-A'],
        ]);
        $this->get(route('lto.index', ['scope' => 'requests', 'sort_by' => 'customer', 'sort_order' => 'asc']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->pluck('record.id')->all() === [$first->id, $linked->id]);
        $this->get(route('lto.index', ['scope' => 'requests', 'sort_by' => 'customer', 'sort_order' => 'desc']))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->pluck('record.id')->all() === [$linked->id, $first->id]);
        $this->get(route('rfp.show', $preserved))->assertOk()->assertSee('DELETED-A');
    }

    public function test_unrecognized_sort_columns_and_directions_are_rejected(): void
    {
        $this->getJson(route('lto.index', ['sort_by' => 'customer desc; drop table lto_records']))
            ->assertUnprocessable()->assertJsonValidationErrors('sort_by');
        $this->getJson(route('lto.index', ['sort_by' => 'customer', 'sort_order' => 'invalid']))
            ->assertUnprocessable()->assertJsonValidationErrors('sort_order');
    }

    private function record(string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Customer '.$csNo, 'cs_no' => $csNo, 'status' => 'Encoded', 'yana_status' => 'For Request',
        ], $overrides));
    }

    private function paymentRequest(string $number, ?LtoRecord $record = null): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => $number, 'request_series_code' => $number, 'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA', 'from_region' => 'NCR', 'total_amount' => 5000, 'status' => 'Approved',
        ]);
        if ($record) {
            $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fee', 'amount' => 5000]);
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
