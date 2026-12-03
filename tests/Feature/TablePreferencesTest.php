<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TablePreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_layouts_are_scoped_to_the_signed_in_account_and_the_individual_table(): void
    {
        $user = $this->user();
        $other = $this->user();
        $preferences = $this->preferences();
        $this->actingAs($user)->patchJson($this->url('transfers'), [
            ...$preferences, 'user_id' => $other->id, 'role' => User::ROLE_IT_ADMIN,
        ])->assertOk()->assertJsonPath('table', 'transfers')->assertJsonPath('preferences', $preferences);
        $this->assertSame(['transfers' => $preferences], $user->fresh()->table_preferences);
        $this->assertNull($other->fresh()->table_preferences);
        $this->assertSame(User::ROLE_LTO_STAFF, $user->fresh()->role);

        // A stale authenticated model must not overwrite another table's saved layout.
        $userStaleBeforeAnotherSave = $user->fresh();
        $usersPreferences = $this->preferences(['column_order' => ['name', 'email']]);
        $this->patchJson($this->url('users'), $usersPreferences)->assertOk();
        $updated = $this->preferences(['row_height' => 96]);
        $this->actingAs($userStaleBeforeAnotherSave)->patchJson($this->url('transfers'), $updated)->assertOk();
        $this->assertSame(['transfers' => $updated, 'users' => $usersPreferences], $user->fresh()->table_preferences);
    }

    public function test_all_viewer_roles_can_save_their_own_table_layouts(): void
    {
        foreach (User::getRoles() as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->patchJson($this->url('dashboard'), $this->preferences())->assertOk();
            $this->assertSame(['dashboard' => $this->preferences()], $user->fresh()->table_preferences);
        }
    }

    public function test_pages_bootstrap_only_the_current_users_saved_layouts_as_valid_json(): void
    {
        $user = $this->user();
        $other = $this->user();
        $user->forceFill(['table_preferences' => ['dashboard-recent-vehicles' => $this->preferences()]])->save();
        $other->forceFill(['table_preferences' => ['other-users-table' => $this->preferences()]])->save();

        $response = $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
        $xpath = $this->pageXpath($response->getContent());
        $config = json_decode($xpath->evaluate('string(//script[@id="table-layout-config"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($user->id, $config['userId']);
        $this->assertSame(['dashboard-recent-vehicles' => $this->preferences()], $config['preferences']);
        $this->assertSame(route('profile.table-preferences.update', ['table' => '__table__']), $config['saveUrl']);
    }

    public function test_data_screens_share_the_lto_table_editor_once_and_keep_the_original_reference(): void
    {
        $vehiclePreferences = ['column_widths' => ['customer' => 360], 'row_height' => 84, 'row_heights' => []];
        $staff = $this->user();
        $staff->forceFill(['lto_table_preferences' => $vehiclePreferences])->save();
        $admin = $this->user(User::ROLE_IT_ADMIN);
        $feeAdmin = $this->user(User::ROLE_LTO_ADMIN);

        foreach ([
            [$staff->fresh(), 'dashboard', 'dashboard-recent-vehicles'],
            [$staff->fresh(), 'lto.index', null],
            [$staff->fresh(), 'transfers.index', 'area-transfers'],
            [$admin, 'users.index', 'user-accounts'],
            [$feeAdmin, 'fees.index', 'model-fee-references'],
            [$staff->fresh(), 'rfp.timeline', 'rfp-processing-timeline'],
        ] as [$viewer, $route, $tableKey]) {
            $response = $this->actingAs($viewer)->get(route($route))->assertOk();
            $xpath = $this->pageXpath($response->getContent());
            $this->assertSame(1, $xpath->query('//script[contains(@src,"/js/lto-table-columns.js") and @defer]')->length, $route);
            $this->assertSame(0, $xpath->query('//script[contains(@src,"/js/table-system.js")]')->length, $route);
            $this->assertSame(1, $xpath->query('//script[@id="table-layout-config"]')->length, $route);
            $this->assertSame(1, $xpath->query('//link[contains(@href,"/css/table-system.css")]')->length, $route);

            foreach ($xpath->query('//table[@data-table-key]') as $table) {
                $this->assertTrue($table->hasAttribute('data-resizable-columns'), $route.' '.$table->getAttribute('data-table-key'));
                $this->assertStringContainsString('lto-style-table', $table->getAttribute('class'), $route);
            }
            if ($tableKey !== null) {
                $this->assertSame(1, $xpath->query('//table[@data-table-key="'.$tableKey.'"]')->length, $route);

                continue;
            }

            $reference = $xpath->query('//table[@data-table-reference="true"]')->item(0);
            $this->assertNotNull($reference);
            $this->assertSame('gls-table unified-table', trim($reference->getAttribute('class')));
            $this->assertSame(route('profile.lto-table-preferences.update'), $reference->getAttribute('data-preferences-url'));
            $this->assertSame($vehiclePreferences, json_decode($reference->getAttribute('data-table-preferences'), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function test_table_reset_preserves_other_tables_and_vehicle_preferences(): void
    {
        $user = $this->user();
        $vehiclePreferences = ['column_widths' => ['model' => 220], 'row_height' => 100];
        $user->forceFill([
            'lto_table_preferences' => $vehiclePreferences,
            'table_preferences' => ['transfers' => $this->preferences(), 'users' => $this->preferences()],
        ])->save();
        $defaults = ['column_order' => [], 'column_widths' => [], 'row_height' => null, 'row_heights' => []];
        $this->actingAs($user)->patchJson($this->url('transfers'), $defaults)->assertOk();
        $this->assertSame(['transfers' => $defaults, 'users' => $this->preferences()], $user->fresh()->table_preferences);
        $this->assertSame($vehiclePreferences, $user->fresh()->lto_table_preferences);

        $this->patchJson(route('profile.lto-table-preferences.update'), ['column_widths' => [], 'row_height' => null])->assertOk();
        $this->assertSame(['transfers' => $defaults, 'users' => $this->preferences()], $user->fresh()->table_preferences);
    }

    public function test_layout_validation_rejects_unsafe_keys_and_dimensions_without_overwriting_settings(): void
    {
        $user = $this->user();
        $user->forceFill(['table_preferences' => ['transfers' => $this->preferences()]])->save();
        $this->actingAs($user);
        foreach ([
            [['column_order' => ['customer', 'customer']], 'column_order.0'],
            [['column_order' => ['bad.key']], 'column_order.0'],
            [['column_order' => ['key' => 'customer']], 'column_order'],
            [['column_order' => array_map(fn ($index) => 'column_'.$index, range(0, 100))], 'column_order'],
            [['column_widths' => ['customer' => 39]], 'column_widths.customer'],
            [['column_widths' => ['customer' => 3001]], 'column_widths.customer'],
            [['column_widths' => ['customer' => 123.5]], 'column_widths.customer'],
            [['column_widths' => ['bad.key' => 200]], 'column_widths'],
            [['column_widths' => ['__proto__' => 200]], 'column_widths'],
            [['row_height' => 29], 'row_height'],
            [['row_height' => 401], 'row_height'],
            [['row_heights' => ['unit:1' => 29]], 'row_heights.unit:1'],
            [['row_heights' => ['bad.key' => 90]], 'row_heights'],
            [['row_heights' => array_fill_keys(range(0, 1000), 64)], 'row_heights'],
        ] as [$invalid, $field]) {
            $this->patchJson($this->url('transfers'), $this->preferences($invalid))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertSame(['transfers' => $this->preferences()], $user->fresh()->table_preferences);
        }
    }

    public function test_numeric_values_are_normalized_and_only_safe_table_identifiers_are_accepted(): void
    {
        $user = $this->user();
        $this->actingAs($user)->patchJson($this->url('rfp-timeline'), $this->preferences([
            'column_widths' => ['customer' => '240'], 'row_height' => '64', 'row_heights' => ['rfp:1' => '88'],
        ]))->assertOk();
        $this->assertSame($this->preferences([
            'column_widths' => ['customer' => 240], 'row_height' => 64, 'row_heights' => ['rfp:1' => 88],
        ]), $user->fresh()->table_preferences['rfp-timeline']);
        foreach (['BadTable', '__proto__', 'bad.key', str_repeat('a', 81)] as $table) {
            $this->patchJson($this->url($table), $this->preferences())->assertNotFound();
        }
    }

    public function test_guests_cannot_store_account_table_layouts(): void
    {
        $this->patchJson($this->url('transfers'), $this->preferences())->assertUnauthorized();
    }

    public function test_save_returns_a_recoverable_response_before_the_database_migration_is_applied(): void
    {
        $user = $this->user();
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('table_preferences'));
        $this->actingAs($user)->patchJson($this->url('transfers'), $this->preferences())
            ->assertStatus(503)->assertJsonStructure(['message']);
    }

    public function test_table_dimensions_are_saved_per_account_restored_in_transfers_and_validated(): void
    {
        $user = $this->user();
        $other = $this->user();
        $saved = $this->preferences(['table_width' => 1040, 'table_height' => 680]);

        $this->actingAs($user)->patchJson($this->url('area-transfers'), [
            ...$saved,
            'table_width' => '1040',
            'table_height' => '680',
            'user_id' => $other->id,
        ])->assertOk()->assertJsonPath('preferences', $saved);

        $this->assertSame(['area-transfers' => $saved], $user->fresh()->table_preferences);
        $this->assertNull($other->fresh()->table_preferences);

        $html = $this->actingAs($user->fresh())->get(route('transfers.index'))->assertOk()->getContent();
        $xpath = $this->pageXpath($html);
        $this->assertSame(1, $xpath->query('//table[@data-table-key="area-transfers" and @data-resizable-table]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="transferHistoryTableCard" and contains(@class,"is-table-width-resized") and contains(@style,"--lto-table-width: 1040px")]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="transferHistoryTableCard"]//div[contains(@class,"table-responsive") and contains(@class,"is-table-height-resized") and contains(@style,"--lto-table-height: 680px")]')->length);

        $otherXpath = $this->pageXpath($this->actingAs($other->fresh())->get(route('transfers.index'))->assertOk()->getContent());
        $this->assertSame(0, $otherXpath->query('//div[@id="transferHistoryTableCard" and contains(@class,"is-table-width-resized")]')->length);
        $this->assertSame(0, $otherXpath->query('//div[@id="transferHistoryTableCard"]//div[contains(@class,"is-table-height-resized")]')->length);

        // Older tabs omitting table_width/table_height preserve saved table dimensions.
        $this->actingAs($user->fresh())->patchJson($this->url('area-transfers'), $this->preferences(['row_height' => 92]))
            ->assertOk()
            ->assertJsonPath('preferences.table_width', 1040)
            ->assertJsonPath('preferences.table_height', 680);

        // Invalid dimensions are rejected without modifying stored settings.
        foreach ([
            [['table_width' => 359], 'table_width'],
            [['table_width' => 3001], 'table_width'],
            [['table_width' => 900.5], 'table_width'],
            [['table_height' => 179], 'table_height'],
            [['table_height' => 2001], 'table_height'],
            [['table_height' => 500.2], 'table_height'],
        ] as [$invalid, $field]) {
            $this->actingAs($user->fresh())->patchJson($this->url('area-transfers'), $this->preferences($invalid))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertSame(1040, $user->fresh()->table_preferences['area-transfers']['table_width']);
            $this->assertSame(680, $user->fresh()->table_preferences['area-transfers']['table_height']);
        }

        // Reset clears table dimensions back to null.
        $this->actingAs($user->fresh())->patchJson($this->url('area-transfers'), $this->preferences([
            'table_width' => null,
            'table_height' => null,
        ]))->assertOk()
            ->assertJsonPath('preferences.table_width', null)
            ->assertJsonPath('preferences.table_height', null);
    }

    public function test_main_page_tables_enable_resize_handles_restore_saved_dimensions_and_render_centered_empty_states(): void
    {
        $admin = $this->user(User::ROLE_IT_ADMIN);
        $admin->forceFill([
            'table_preferences' => [
                'dashboard-recent-vehicles' => ['table_width' => 920, 'table_height' => 460],
                'model-fee-references' => ['table_width' => 980, 'table_height' => 520],
                'user-accounts' => ['table_width' => 960, 'table_height' => 500],
                'role-permissions' => ['table_width' => 940, 'table_height' => 420],
                'rfp-processing-timeline' => ['table_width' => 1020, 'table_height' => 540],
            ],
        ])->save();

        // Dashboard (empty recent vehicles table)
        $dashboardXpath = $this->pageXpath($this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent());
        $this->assertSame(1, $dashboardXpath->query('//table[@data-table-key="dashboard-recent-vehicles" and @data-resizable-table and @data-table-fill-width="true"]')->length);
        $this->assertSame(1, $dashboardXpath->query('//div[@id="dashboardRecentVehicles" and contains(@class,"is-table-width-resized") and contains(@style,"--lto-table-width: 920px")]')->length);
        $this->assertSame(1, $dashboardXpath->query('//div[@id="dashboardRecentVehicles"]//div[contains(@class,"is-table-height-resized") and contains(@style,"--lto-table-height: 460px")]')->length);
        $this->assertSame(1, $dashboardXpath->query('//div[@id="dashboardRecentVehicles"]//div[contains(@class,"lto-table-empty-state")]')->length);

        // Fees (empty search result)
        $ltoAdmin = $this->user(User::ROLE_LTO_ADMIN);
        $ltoAdmin->forceFill([
            'table_preferences' => [
                'model-fee-references' => ['table_width' => 980, 'table_height' => 520],
            ],
        ])->save();
        $feesXpath = $this->pageXpath($this->actingAs($ltoAdmin)->get(route('fees.index', ['search' => 'NONEXISTENT-MODEL-XYZ']))->assertOk()->getContent());
        $this->assertSame(1, $feesXpath->query('//table[@data-table-key="model-fee-references" and @data-resizable-table and (@data-table-fill-width="true" or @data-table-fit-width="true")]')->length);
        $this->assertSame(1, $feesXpath->query('//div[contains(@class,"table-card") and contains(@class,"is-table-width-resized") and contains(@style,"--lto-table-width: 980px")]')->length);
        $this->assertSame(1, $feesXpath->query('//div[contains(@class,"table-responsive") and contains(@class,"is-table-height-resized") and contains(@style,"--lto-table-height: 520px")]')->length);
        $this->assertSame(1, $feesXpath->query('//table[@data-table-key="model-fee-references"]//div[contains(@class,"lto-table-empty-state")]')->length);

        // Users & Role permissions
        $usersXpath = $this->pageXpath($this->actingAs($admin)->get(route('users.index', ['search' => 'NONEXISTENT-USER-XYZ']))->assertOk()->getContent());
        $this->assertSame(1, $usersXpath->query('//table[@data-table-key="user-accounts" and @data-resizable-table and @data-table-fill-width="true"]')->length);
        $this->assertSame(1, $usersXpath->query('//table[@data-table-key="role-permissions" and @data-resizable-table and @data-table-fill-width="true"]')->length);
        $this->assertSame(1, $usersXpath->query('//table[@data-table-key="user-accounts"]//div[contains(@class,"lto-table-empty-state")]')->length);

        // Processing timeline (empty)
        $timelineXpath = $this->pageXpath($this->actingAs($admin)->get(route('rfp.timeline'))->assertOk()->getContent());
        $this->assertSame(1, $timelineXpath->query('//table[@data-table-key="rfp-processing-timeline" and @data-resizable-table and @data-table-fill-width="true"]')->length);
        $this->assertSame(1, $timelineXpath->query('//section[contains(@class,"timeline-table-card") and contains(@class,"is-table-width-resized") and contains(@style,"--lto-table-width: 1020px")]')->length);
        $this->assertSame(1, $timelineXpath->query('//div[contains(@class,"timeline-table-scroll") and contains(@class,"is-table-height-resized") and contains(@style,"--lto-table-height: 540px")]')->length);
        $this->assertSame(1, $timelineXpath->query('//table[@data-table-key="rfp-processing-timeline"]//div[contains(@class,"lto-table-empty-state")]')->length);

        // LTO Vehicles, Transfers, and Customer Transmittals empty states
        foreach ([
            route('lto.index'),
            route('transfers.index'),
            route('customer-transmittals.index'),
            route('customer-transmittals.index', ['view' => 'forms']),
        ] as $url) {
            $xpath = $this->pageXpath($this->actingAs($admin)->get($url)->assertOk()->getContent());
            $this->assertSame(1, $xpath->query('//table[@data-resizable-table]')->length, "Expected resizable table at {$url}");
            $this->assertSame(1, $xpath->query('//table[@data-resizable-table]//div[contains(@class,"lto-table-empty-state")]')->length, "Expected centered empty state at {$url}");
        }
    }

    private function preferences(array $replace = []): array
    {
        return array_replace([
            'column_order' => ['customer', 'cs_no'],
            'column_widths' => ['customer' => 240, 'cs_no' => 160],
            'row_height' => 64,
            'row_heights' => ['unit:1' => 80],
        ], $replace);
    }

    private function pageXpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new \DOMXPath($document);
    }

    private function user(string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
    }

    private function url(string $table): string
    {
        return route('profile.table-preferences.update', ['table' => $table]);
    }
}
