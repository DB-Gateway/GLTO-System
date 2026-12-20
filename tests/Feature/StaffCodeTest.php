<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creation_assigns_codes_per_area_and_ignores_submitted_codes(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $this->actingAs($admin);
        foreach (['NCR', 'NCR', 'CEBU', 'NCR'] as $index => $region) {
            $this->post(route('users.store'), [
                'name' => 'Staff '.$index, 'email' => "staff{$index}@example.test",
                'role' => User::ROLE_LTO_STAFF, 'region' => $region,
                'password' => 'temporary-password', 'staff_code' => 'S999',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        foreach (['S1', 'S2', 'S1', 'S3'] as $index => $code) {
            $this->assertDatabaseHas('users', ['email' => "staff{$index}@example.test", 'staff_code' => $code]);
        }
        $this->get(route('users.index'))->assertOk()
            ->assertSee('S1 - NCR')->assertSee('S2 - NCR')->assertSee('S3 - NCR')
            ->assertSee('S1 - CEBU')->assertSee('data-staff-code-preview', false);
        $this->get(route('users.index', ['search' => 'S3']))->assertOk()
            ->assertSee('Staff 3')->assertDontSee('Staff 0');
        $this->assertNull($admin->fresh()->staff_code);
    }

    public function test_codes_survive_edits_and_are_not_reused_after_deletion_or_area_changes(): void
    {
        $staff = User::factory()->create(['region' => 'NCR']);
        $other = User::factory()->create(['region' => 'NCR']);
        $staff->update(['name' => 'Renamed Staff']);
        $this->assertSame('S1', $staff->fresh()->staff_code);
        $other->delete();
        $this->assertSame('S3', User::factory()->create(['region' => 'NCR'])->staff_code);
        $staff->update(['region' => 'CEBU']);
        $this->assertSame('S1 - CEBU', $staff->fresh()->staffLabel());
        $staff->update(['region' => 'NCR']);
        $this->assertSame('S4 - NCR', $staff->fresh()->staffLabel());
        $staff->update(['role' => User::ROLE_LTO_SUPERVISOR]);
        $this->assertNull($staff->fresh()->staff_code);
        $staff->update(['role' => User::ROLE_LTO_STAFF]);
        $this->assertSame('S5 - NCR', $staff->fresh()->staffLabel());
    }

    public function test_migration_backfills_existing_staff_in_id_order_per_area(): void
    {
        $migration = require database_path('migrations/2026_11_13_030000_add_staff_codes_to_users.php');
        $migration->down();
        foreach (['NCR', 'CEBU', 'NCR'] as $index => $region) {
            DB::table('users')->insert([
                'name' => 'Existing '.$index, 'email' => "existing{$index}@example.test",
                'password' => 'unused', 'role' => User::ROLE_LTO_STAFF, 'region' => $region,
            ]);
        }
        $migration->up();
        foreach (['S1', 'S1', 'S2'] as $index => $code) {
            $this->assertDatabaseHas('users', ['email' => "existing{$index}@example.test", 'staff_code' => $code]);
        }
        $this->assertSame('S3', User::factory()->create(['region' => 'NCR'])->staff_code);
    }

    public function test_responsible_staff_is_hidden_from_lto_tables_and_vehicle_details(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'NCR']);
        $staff = User::factory()->create(['region' => 'NCR', 'name' => 'Private Staff Name']);
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'customer' => 'Customer', 'cs_no' => 'STAFF-CODE-001', 'created_by' => $staff->id,
            'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $this->actingAs($supervisor);
        $this->get(route('lto.index'))
            ->assertOk()
            ->assertDontSee('data-responsible-staff', false)
            ->assertDontSee('Responsible:', false);
        $this->get(route('lto.show', $record))
            ->assertOk()
            ->assertDontSee('data-responsible-staff', false)
            ->assertDontSee('Responsible:', false);
    }
}
