<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LtoTablePreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_layout_is_saved_only_to_the_signed_in_account_and_restored_on_a_later_visit(): void
    {
        $user = $this->user();
        $other = $this->user();
        $preferences = ['column_widths' => ['customer' => 360, 'cs_no' => 220], 'row_height' => 72];

        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            ...$preferences, 'user_id' => $other->id,
        ])->assertOk()->assertJsonPath('preferences', $preferences);

        $this->assertSame($preferences, $user->fresh()->lto_table_preferences);
        $this->assertNull($other->fresh()->lto_table_preferences);

        $this->flushSession();
        $this->assertSame($preferences, $this->renderedPreferences($user->fresh()));
        $this->assertSame(['column_widths' => [], 'row_height' => null, 'row_heights' => []], $this->renderedPreferences($other));
    }

    public function test_every_viewer_role_can_save_its_own_layout(): void
    {
        foreach (User::getRoles() as $role) {
            $user = $this->user($role);
            $preferences = ['column_widths' => ['address' => 480], 'row_height' => 120];
            $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), $preferences)->assertOk();
            $this->assertSame($preferences, $user->fresh()->lto_table_preferences);
        }
    }

    public function test_resetting_layout_persists_defaults_without_affecting_another_account(): void
    {
        $user = $this->user();
        $other = $this->user();
        $preferences = ['column_widths' => ['model' => 400], 'row_height' => 150, 'row_heights' => [12 => 80, 24 => 200]];
        $user->forceFill(['lto_table_preferences' => $preferences])->save();
        $other->forceFill(['lto_table_preferences' => $preferences])->save();

        $defaults = ['column_widths' => [], 'row_height' => null, 'row_heights' => []];
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), $defaults)->assertOk();
        $this->assertSame($defaults, $user->fresh()->lto_table_preferences);
        $this->assertSame($preferences, $other->fresh()->lto_table_preferences);
    }

    public function test_invalid_dimensions_and_unknown_columns_cannot_replace_saved_preferences(): void
    {
        $user = $this->user();
        $preferences = ['column_widths' => ['customer' => 300], 'row_height' => 80];
        $user->forceFill(['lto_table_preferences' => $preferences])->save();
        $this->actingAs($user);

        foreach ([
            [['column_widths' => ['customer' => 99], 'row_height' => 80], 'column_widths.customer'],
            [['column_widths' => ['customer' => 3001], 'row_height' => 80], 'column_widths.customer'],
            [['column_widths' => ['customer' => 200.5], 'row_height' => 80], 'column_widths.customer'],
            [['column_widths' => ['unknown' => 200], 'row_height' => 80], 'column_widths'],
            [['column_widths' => [], 'row_height' => 29], 'row_height'],
            [['column_widths' => [], 'row_height' => 401], 'row_height'],
            [['column_widths' => [], 'row_height' => 60.5], 'row_height'],
            [['column_widths' => []], 'row_height'],
        ] as [$payload, $field]) {
            $this->patchJson(route('profile.lto-table-preferences.update'), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertSame($preferences, $user->fresh()->lto_table_preferences);
        }
    }

    public function test_numeric_input_values_are_stored_as_numbers(): void
    {
        $user = $this->user();
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => ['color' => '250'], 'row_height' => '70',
        ])->assertOk();
        $this->assertSame(['column_widths' => ['color' => 250], 'row_height' => 70], $user->fresh()->lto_table_preferences);
    }

    public function test_guests_cannot_save_preferences(): void
    {
        $this->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => [], 'row_height' => 100,
        ])->assertUnauthorized();
    }

    public function test_independent_row_heights_are_saved_by_vehicle_and_follow_sorting_and_pagination(): void
    {
        $user = $this->user();
        $records = collect(['ROW-ONE', 'ROW-TWO'])->map(fn ($csNo) => LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'CUSTOMER '.$csNo, 'cs_no' => $csNo, 'status' => 'Encoded',
            'yana_status' => 'For Request', 'created_by' => $user->id,
        ]));
        $preferences = [
            'column_widths' => ['customer' => 360], 'row_height' => null,
            'row_heights' => [$records[0]->id => 72, $records[1]->id => 180],
        ];
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), $preferences)->assertOk();
        $this->assertSame($preferences, $this->renderedPreferences($user->fresh()));

        foreach ($records as $index => $record) {
            $response = $this->get(route('lto.index', [
                'sort_by' => 'cs_no', 'sort_order' => 'asc', 'per_page' => 1, 'page' => $index + 1,
            ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->sole()['record']->is($record));
            $document = new DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $xpath = new DOMXPath($document);
            $handle = $xpath->query('//tr[@data-record-id="'.$record->id.'"]/td[1]/span[@data-row-resizer]')->item(0);
            $this->assertNotNull($handle);
            $this->assertSame((string) $preferences['row_heights'][$record->id], $handle->getAttribute('aria-valuenow'));
            $this->assertSame('horizontal', $handle->getAttribute('aria-orientation'));
        }
    }

    public function test_resetting_one_row_preserves_other_rows_and_column_widths(): void
    {
        $user = $this->user();
        $user->forceFill(['lto_table_preferences' => [
            'column_widths' => ['model' => 360], 'row_height' => null,
            'row_heights' => [12 => 72, 24 => 180],
        ]])->save();
        $updated = [
            'column_widths' => ['model' => 360], 'row_height' => null, 'row_heights' => [24 => 180],
        ];
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), $updated)->assertOk();
        $this->assertSame($updated, $user->fresh()->lto_table_preferences);
    }

    public function test_invalid_row_ids_and_heights_are_rejected(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        foreach ([
            [['not-a-vehicle' => 80], 'row_heights'],
            [[0 => 80], 'row_heights'],
            [[12 => 29], 'row_heights.12'],
            [[12 => 401], 'row_heights.12'],
            [[12 => 80.5], 'row_heights.12'],
        ] as [$heights, $error]) {
            $this->patchJson(route('profile.lto-table-preferences.update'), [
                'column_widths' => [], 'row_height' => null, 'row_heights' => $heights,
            ])->assertUnprocessable()->assertJsonValidationErrors($error);
            $this->assertNull($user->fresh()->lto_table_preferences);
        }
    }

    public function test_older_tabs_do_not_erase_saved_independent_heights(): void
    {
        $user = $this->user();
        $user->forceFill(['lto_table_preferences' => [
            'column_widths' => [], 'row_height' => 80, 'row_heights' => [12 => 120],
        ]])->save();
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => ['model' => 350], 'row_height' => 80,
        ])->assertOk();
        $this->assertSame([12 => 120], $user->fresh()->lto_table_preferences['row_heights']);
    }

    public function test_column_order_is_personal_and_keeps_headers_and_vehicle_cells_aligned_after_navigation(): void
    {
        $user = $this->user();
        $other = $this->user();
        $order = array_reverse(array_keys(VehicleFields::tableDefinitions()));
        $preferences = [
            'column_order' => $order, 'column_widths' => ['customer' => 360],
            'row_height' => 80, 'row_heights' => [],
        ];
        foreach (['ORDER-A', 'ORDER-B'] as $csNo) {
            LtoRecord::create([
                'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
                'customer' => 'CUSTOMER '.$csNo, 'cs_no' => $csNo, 'status' => 'Encoded',
                'yana_status' => 'For Request', 'created_by' => $user->id,
            ]);
        }
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            ...$preferences, 'user_id' => $other->id,
        ])->assertOk()->assertJsonPath('preferences.column_order', $order);
        $this->assertEquals($preferences, $user->fresh()->lto_table_preferences);
        $this->assertNull($other->fresh()->lto_table_preferences);

        $this->flushSession();
        foreach ([1, 2] as $page) {
            $response = $this->actingAs($user->fresh())->get(route('lto.index', [
                'sort_by' => 'cs_no', 'sort_order' => 'asc', 'per_page' => 1,
                'page' => $page, 'brand' => 'HONDA', 'search' => 'ORDER-',
            ]))->assertOk();
            $document = new DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $xpath = new DOMXPath($document);
            $this->assertSame($order, array_map(
                fn ($node) => $node->getAttribute('data-sort-field'),
                iterator_to_array($xpath->query('//table[@id="unifiedProcessingTable"]/thead/tr/th[@data-sort-field]'))
            ));
            $this->assertSame($order, array_map(
                fn ($node) => $node->getAttribute('data-vehicle-field'),
                iterator_to_array($xpath->query('//tr[@data-row-kind="unit"]/td[@data-vehicle-field]'))
            ));
            $this->assertSame(1, $xpath->query('//tr[@data-row-kind="unit"]/td[1][@data-unit-selection-cell]')->length);
            $this->assertSame(1, $xpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents]')->length);
            $this->assertSame(1, $xpath->query('//tr[@data-row-kind="unit"]/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents]')->length);
            $this->assertSame(array_keys(VehicleFields::tableDefinitions()), json_decode(
                $xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-default-column-order)'), true
            ));
        }
    }

    public function test_partial_and_older_saved_orders_append_new_columns_without_losing_or_duplicating_fields(): void
    {
        $user = $this->user();
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            'column_order' => ['plate_assignment', 'branch'], 'column_widths' => [], 'row_height' => null,
        ])->assertOk();
        $order = array_keys(VehicleFields::orderedTableDefinitions(['plate_assignment', 'branch']));
        $this->assertSame($order, $user->fresh()->lto_table_preferences['column_order']);
        $this->assertSame(count(VehicleFields::tableDefinitions()), count($order));
        $this->assertSame(['plate_assignment', 'branch'], array_slice($order, 0, 2));
        $this->assertSame($order, array_keys(VehicleFields::orderedTableDefinitions([
            'plate_assignment', 'unknown', 'branch', 'plate_assignment', null, ['invalid'],
        ])));
    }

    public function test_invalid_column_orders_do_not_replace_saved_preferences(): void
    {
        $user = $this->user();
        $preferences = ['column_widths' => ['model' => 350], 'row_height' => 80];
        $user->forceFill(['lto_table_preferences' => $preferences])->save();
        foreach ([
            'customer', null, ['customer', 'unknown'], ['customer', 'customer'],
            ['field' => 'customer'], [['customer']], array_fill(0, 14, 'customer'),
        ] as $order) {
            $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
                ...$preferences, 'column_order' => $order,
            ])->assertUnprocessable();
            $this->assertSame($preferences, $user->fresh()->lto_table_preferences);
        }
    }

    public function test_older_tabs_preserve_column_order_and_reset_can_restore_the_default_order(): void
    {
        $user = $this->user();
        $order = array_reverse(array_keys(VehicleFields::tableDefinitions()));
        $user->forceFill(['lto_table_preferences' => [
            'column_order' => $order, 'column_widths' => [], 'row_height' => 80, 'row_heights' => [12 => 120],
        ]])->save();
        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => ['model' => 350], 'row_height' => 80,
        ])->assertOk()->assertJsonPath('preferences.column_order', $order);
        $this->assertSame([12 => 120], $user->fresh()->lto_table_preferences['row_heights']);

        $this->patchJson(route('profile.lto-table-preferences.update'), [
            'column_order' => [], 'column_widths' => [], 'row_height' => null, 'row_heights' => [],
        ])->assertOk()->assertJsonPath('preferences.column_order', array_keys(VehicleFields::tableDefinitions()));
        $this->assertSame([], $user->fresh()->lto_table_preferences['column_widths']);
        $this->assertSame([], $user->fresh()->lto_table_preferences['row_heights']);
        $this->assertNull($user->fresh()->lto_table_preferences['row_height']);
    }

    public function test_table_dimensions_are_saved_per_account_restored_in_lto_and_customer_transmittals_and_reset(): void
    {
        $user = $this->user();
        $other = $this->user();
        $preferences = [
            'column_widths' => ['customer' => 360],
            'row_height' => 90,
            'row_heights' => [],
            'table_width' => 980,
            'table_height' => 720,
        ];

        $this->actingAs($user)->patchJson(route('profile.lto-table-preferences.update'), [
            ...$preferences,
            'table_width' => '980',
            'table_height' => '720',
            'user_id' => $other->id,
        ])->assertOk()->assertJsonPath('preferences', $preferences);

        $this->assertSame($preferences, $user->fresh()->lto_table_preferences);
        $this->assertNull($other->fresh()->lto_table_preferences);

        foreach ([
            route('lto.index'),
            route('customer-transmittals.index'),
            route('customer-transmittals.index', ['view' => 'forms']),
        ] as $url) {
            $html = $this->actingAs($user->fresh())->get($url)->assertOk()->getContent();
            $xpath = $this->pageXpath($html);
            $table = $xpath->query('//table[@id="unifiedProcessingTable" and @data-resizable-table]')->item(0);
            $this->assertNotNull($table, $url);
            $this->assertSame(980, json_decode($table->getAttribute('data-table-preferences'), true, flags: JSON_THROW_ON_ERROR)['table_width']);
            $this->assertSame(720, json_decode($table->getAttribute('data-table-preferences'), true, flags: JSON_THROW_ON_ERROR)['table_height']);
            $this->assertSame(1, $xpath->query('//div[contains(@class,"is-table-width-resized") and contains(@style,"--lto-table-width: 980px")]')->length, $url);
            $this->assertSame(1, $xpath->query('//div[contains(@class,"table-responsive") and contains(@class,"is-table-height-resized") and contains(@style,"--lto-table-height: 720px")]')->length, $url);

            $otherHtml = $this->actingAs($other->fresh())->get($url)->assertOk()->getContent();
            $otherXpath = $this->pageXpath($otherHtml);
            $this->assertSame(0, $otherXpath->query('//div[contains(@class,"is-table-width-resized")]')->length, $url);
            $this->assertSame(0, $otherXpath->query('//div[contains(@class,"is-table-height-resized")]')->length, $url);
        }

        // Older tabs omitting table_width/table_height preserve saved table dimensions.
        $this->actingAs($user->fresh())->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => ['customer' => 400],
            'row_height' => 90,
        ])->assertOk()
            ->assertJsonPath('preferences.table_width', 980)
            ->assertJsonPath('preferences.table_height', 720);

        // Resetting clears table dimensions without affecting other accounts.
        $this->actingAs($user->fresh())->patchJson(route('profile.lto-table-preferences.update'), [
            'column_widths' => [],
            'row_height' => null,
            'row_heights' => [],
            'table_width' => null,
            'table_height' => null,
        ])->assertOk()
            ->assertJsonPath('preferences.table_width', null)
            ->assertJsonPath('preferences.table_height', null);
        $this->assertNull($user->fresh()->lto_table_preferences['table_width']);
        $this->assertNull($user->fresh()->lto_table_preferences['table_height']);
    }

    public function test_invalid_table_dimensions_are_rejected_without_overwriting_saved_preferences(): void
    {
        $user = $this->user();
        $saved = ['column_widths' => [], 'row_height' => null, 'table_width' => 960, 'table_height' => 540];
        $user->forceFill(['lto_table_preferences' => $saved])->save();
        $this->actingAs($user);

        foreach ([
            [['table_width' => 359], 'table_width'],
            [['table_width' => 3001], 'table_width'],
            [['table_width' => 800.5], 'table_width'],
            [['table_width' => 'wide'], 'table_width'],
            [['table_height' => 179], 'table_height'],
            [['table_height' => 2001], 'table_height'],
            [['table_height' => 450.5], 'table_height'],
            [['table_height' => 'tall'], 'table_height'],
        ] as [$override, $field]) {
            $this->patchJson(route('profile.lto-table-preferences.update'), [
                'column_widths' => [],
                'row_height' => null,
                ...$override,
            ])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertSame($saved, $user->fresh()->lto_table_preferences);
        }
    }

    private function pageXpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    private function user(string $role = User::ROLE_LTO_SUPERVISOR): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
    }

    private function renderedPreferences(User $user): array
    {
        $html = $this->actingAs($user)->get(route('lto.index'))->assertOk()->getContent();
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//input[@data-row-height-control]')->length);

        return json_decode($xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-table-preferences)'), true, flags: JSON_THROW_ON_ERROR);
    }
}
