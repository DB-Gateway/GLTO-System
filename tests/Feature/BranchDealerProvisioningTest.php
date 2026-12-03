<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Support\VehicleBranches;
use Database\Seeders\RegionalDealerAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchDealerProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_requested_branches_resolve_to_their_service_area(): void
    {
        // These are GLS service areas: they deliberately retain the existing
        // more specific areas for Cebu, Negros, Palawan, Isabela and CamSur.
        $branches = [
            'BRP ALABANG (HONDA)' => 'NCR', 'CHANGAN BACOOR' => 'SOUTH LUZON',
            'GEELY CAINTA' => 'SOUTH LUZON', 'GEELY MANDALUYONG' => 'NCR',
            'HONDA CARS CAINTA' => 'SOUTH LUZON', 'HONDA CARS ALABANG' => 'NCR',
            'HONDA CARS MAKATI' => 'NCR', 'HONDA FAIRVIEW' => 'NCR',
            'HONDA CARS LAS PIÑAS' => 'NCR', 'HONDA CARS MANILA BAY' => 'NCR',
            'HONDA CARS MARCOS HIGHWAY' => 'NCR', 'HYUNDAI MAKATI' => 'NCR',
            'JETOUR - BAIC BGC' => 'NCR', 'JETOUR - BAIC MANILA BAY' => 'NCR',
            'KIA OTIS' => 'NCR', 'MG LAS PIÑAS' => 'NCR', 'MG OTIS' => 'NCR',
            'MITSUBISHI FAIRVIEW' => 'NCR', 'MITSUBISHI GREENHILLS' => 'NCR',
            'MITSUBISHI PASIG' => 'NCR', 'MITSUBISHI QUEZON AVE' => 'NCR',
            'MITSUBISHI SUCAT' => 'NCR', 'OMODA JAECOO MAKATI' => 'NCR',
            'OMODA JAECOO ABAD SANTOS' => 'NCR', 'OMODA JAECOO BACOOR' => 'SOUTH LUZON',
            'OMODA JAECOO GREENHILLS' => 'NCR', 'SUZUKI PASONG TAMO' => 'NCR',
            'VINFAST OTIS' => 'NCR', 'MITSUBISHI VALENCIA' => 'CAGAYAN DE ORO',
            'CHANGAN ANGELES' => 'NORTH LUZON', 'GEELY ANGELES' => 'NORTH LUZON',
            'GEELY BALIUAG' => 'NORTH LUZON', 'GEELY TARLAC' => 'NORTH LUZON',
            'HONDA CARS ISABELA' => 'ISABELA', 'MG ANGELES' => 'NORTH LUZON',
            'MG MARILAO' => 'NORTH LUZON', 'CHANGAN BATANGAS' => 'SOUTH LUZON',
            'GEELY - FUSO LIPA' => 'SOUTH LUZON', 'GEELY DASMARIÑAS' => 'SOUTH LUZON',
            'GEELY NAGA' => 'CAMARINES SUR', 'KIA DASMARIÑAS' => 'SOUTH LUZON',
            'KIA SAN PABLO' => 'SOUTH LUZON', 'MG BATANGAS' => 'SOUTH LUZON',
            'MG SAN PABLO' => 'SOUTH LUZON', 'MITSUBISHI LEGASPI' => 'CAMARINES SUR',
            'MITSUBISHI PILI (CAMSUR)' => 'CAMARINES SUR', 'OMODA | JAECOO CARMONA' => 'SOUTH LUZON',
            'OMODA JAECOO LIPA' => 'SOUTH LUZON', 'SUZUKI PALAWAN' => 'PALAWAN',
            'SUZUKI SAN PABLO' => 'SOUTH LUZON', 'SUZUKI STA ROSA' => 'SOUTH LUZON',
            'GEELY GORORDO' => 'CEBU', 'GEELY TALISAY CEBU' => 'CEBU',
            'HONDA CARS BACOLOD - TALISAY (NEGROS)' => 'NEGROS', 'HONDA CARS CEBU' => 'CEBU',
            'HONDA CARS TALISAY CEBU' => 'CEBU', 'HYUNDAI MANDAUE' => 'CEBU',
            'JETOUR GORORDO' => 'CEBU', 'KIA GORORDO' => 'CEBU', 'KIA MANDAUE' => 'CEBU',
            'KIA TALISAY CEBU' => 'CEBU', 'MERCEDES-BENZ NRA' => 'CEBU', 'MG BOHOL' => 'CEBU',
            'MG CEBU SOUTH' => 'CEBU', 'MG DUMAGUETE' => 'NEGROS', 'MG/VINFAST GORORDO' => 'CEBU',
            'MITSUBISHI GORORDO' => 'CEBU', 'MITSUBISHI TALISAY' => 'NEGROS',
            'MITSUBISHI TALISAY CEBU' => 'CEBU', 'OMODA JAECOO V.RAMA' => 'CEBU',
        ];

        foreach ($branches as $name => $area) {
            $entry = VehicleBranches::find($name);
            $this->assertNotNull($entry, $name.' must be selectable');
            $this->assertSame($area, $entry['region'], $name);
            $this->assertSame([], VehicleBranches::locationErrors($entry['branch'], $area, $entry['brand']), $name);
        }
    }

    public function test_branch_dealer_seed_is_repeatable_and_preserves_credentials(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $this->seed(RegionalDealerAccountsSeeder::class);
        $entry = VehicleBranches::find('KIA OTIS');
        $username = 'dealer-admin.'.Str::slug($entry['branch'], '');
        $dealer = User::where('username', $username)->sole();
        $dealer->update(['password' => 'custom-password']);
        $password = $dealer->fresh()->password;
        $this->seed(RegionalDealerAccountsSeeder::class);

        $this->assertSame(count(VehicleBranches::dealerEntries()), User::where('role', User::ROLE_DEALERS)->count());
        $this->assertTrue(Hash::check('custom-password', $dealer->fresh()->password));
        $this->assertSame($password, $dealer->fresh()->password);
        $this->assertDatabaseHas('users', ['id' => $dealer->id, 'branch' => 'Kia Otis', 'region' => 'NCR']);
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => User::ROLE_IT_ADMIN]);
    }

    public function test_branch_dealer_is_limited_to_its_own_branch(): void
    {
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'KIA OTIS']);
        $own = $this->record('KIA OTIS', 'NCR', 'OWN');
        $other = $this->record('MG OTIS', 'NCR', 'OTHER');
        $outside = $this->record('KIA OTIS', 'CEBU', 'OUTSIDE');
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertSame([$own->id], $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->actingAs($dealer)->get(route('lto.show', $own))->assertOk();
        $this->get(route('lto.show', $other))->assertNotFound();
        $this->get(route('lto.show', $outside))->assertNotFound();
    }

    public function test_migration_retires_regional_accounts_without_deleting_history_or_unrelated_users(): void
    {
        $legacy = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active',
            'email' => 'dealer.ncr@glps.gateway.com', 'username' => 'dealer.ncr', 'region' => 'NCR']);
        $unrelated = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active',
            'email' => 'independent@example.test', 'branch' => 'KIA OTIS', 'region' => 'NCR']);
        $record = $this->record('KIA OTIS', 'NCR', 'HISTORY');
        $record->update(['created_by' => $legacy->id]);
        DB::table('sessions')->insert(['id' => 'legacy-session', 'user_id' => $legacy->id,
            'payload' => '', 'last_activity' => time()]);

        $migration = require database_path('migrations/2026_11_03_000002_replace_area_dealer_accounts.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('users', ['id' => $legacy->id, 'status' => 'inactive']);
        $this->assertDatabaseMissing('sessions', ['id' => 'legacy-session']);
        $this->assertDatabaseHas('lto_records', ['id' => $record->id, 'created_by' => $legacy->id]);
        $this->assertDatabaseHas('users', ['id' => $unrelated->id, 'status' => 'active']);
        $this->assertDatabaseHas('users', ['username' => 'dealer-admin.hondamakati', 'branch' => 'Honda Makati', 'region' => 'NCR']);
    }

    public function test_supervisor_can_view_multiple_branches_in_their_area(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $first = $this->record('KIA OTIS', 'NCR', 'FIRST');
        $second = $this->record('HONDA MAKATI', 'NCR', 'SECOND');
        $foreign = $this->record('KIA DASMARINAS', 'SOUTH LUZON', 'FOREIGN');
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $workflow->visibleRecords($supervisor)->pluck('id')->all());
        $this->actingAs($supervisor)->get(route('lto.show', $foreign))->assertNotFound();
    }

    public function test_staff_can_choose_branches_in_their_assigned_area(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff)->get(route('lto.create'))->assertOk()
            ->assertSee('Kia Otis')->assertSee('Honda Makati')->assertDontSee('Kia Dasmarinas');
    }

    private function record(string $branch, string $area, string $cs): LtoRecord
    {
        return LtoRecord::create(['brand' => 'KIA', 'branch' => $branch, 'region' => $area,
            'model' => 'SONET', 'customer' => 'Test Customer', 'cs_no' => $cs,
            'status' => 'Encoded', 'yana_status' => 'For Request']);
    }
}
