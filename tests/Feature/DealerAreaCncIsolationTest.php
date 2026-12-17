<?php

namespace Tests\Feature;

use App\Models\CancelledRegistrationUploadRecord;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\ProcessingNotifications;
use App\Support\VehicleBranches;
use Database\Seeders\BranchGmAccountsSeeder;
use Database\Seeders\CentralAdminAccountsSeeder;
use Database\Seeders\RegionalDealerAccountsSeeder;
use Database\Seeders\RegionalLtoAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DealerAreaCncIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED_95_DEALERS = [
        'Mitsubishi Talisay Cebu', 'Mitsubishi Sucat', 'Mitsubishi Quezon Ave.', 'Mitsubishi Fairview',
        'Mitsubishi Gorordo Cebu', 'MG Gorordo Cebu', 'MG Bohol', 'MG Cebu South', 'Mitsubishi Pasig',
        'Mitsubishi Greenhills', 'Mitsubishi Talisay Negros', 'Mitsubishi Matina Davao',
        'Mitsubishi Buhangin Davao', 'Mitsubishi Valencia', 'MG Butuan', 'MG Dumaguete', 'FUSO Lipa',
        'GEELY Cainta', 'GEELY Dasmarinas', 'GEELY Gorordo', 'GEELY Lanang', 'GEELY Lipa',
        'GEELY Mandaluyong', 'GEELY Mandaue', 'GEELY Pampanga', 'GEELY Tagum', 'GEELY Talisay Cebu',
        'GEELY Tarlac', 'GEELY Baliwag', 'Geely Naga', 'OJ Abad Santos', 'OJ Bacoor', 'OJ Butuan',
        'OJ Carmona', 'OJ CDO', 'OJ Greenhills', 'OJ Kauswagan Sales', 'OJ Lipa', 'OJ Matina',
        'OJ Pasong Tamo', 'OJ V. Rama', 'OJ Makati', 'OJ Talisay Cebu', 'Suzuki Palawan',
        'Hyundai Makati', 'Hyundai Matina', 'Hyundai Mandaue Cebu', 'Kia San Pablo', 'MG Las Pinas',
        'Vinfast CDO', 'Vinfast Bacolod', 'Vinfast Otis', 'Vinfast V. Rama', 'MG Marilao', 'MG San Pablo',
        'Suzuki San Pablo', 'Suzuki Sta. Rosa', 'Suzuki Makati', 'Changan Bacoor', 'Changan Batangas',
        'Changan Angeles', 'Kia Dasmarinas', 'Kia CDO', 'Kia Mandaue', 'Kia Talisay', 'Kia Otis',
        'Kia Matina', 'MG Angeles', 'MG Batangas', 'Mercedes Benz Cebu', 'Mitsubishi CamSur',
        'Mitsubishi Legazpi', 'Honda Fairview', 'Honda Marcos Highway', 'Honda Cainta', 'Honda Talisay',
        'Honda Cauayan', 'Honda Alabang', 'Honda Makati', 'Honda Manila Bay', 'Honda Cebu City',
        'Honda Bacolod', 'Honda Cagayan', 'Jetour GAIA - BGC', 'Jetour Manila Bay', 'Jetour Cebu',
        'Baic Manila Bay', 'Baic BGC', 'Lynk & Co Makati', 'Lynk & Co Cebu', 'Lynk & Co Davao',
        'ICAUR Makati', 'ICAUR Cebu', 'ICAUR Davao', 'Xpeng Cebu',
    ];

    public function test_exact_95_dealers_resolve_without_collisions_and_route_to_designated_area_cnc_and_lto(): void
    {
        // Pre-seed old area-wide dealers and legacy brand-wide Central Admins that must be removed by the seeders.
        foreach (['PALAWAN', 'NEGROS', 'NCR', 'CEBU'] as $oldArea) {
            User::factory()->create([
                'role' => User::ROLE_DEALERS,
                'status' => 'active',
                'username' => 'dealer-admin.'.strtolower($oldArea),
                'email' => 'dealer.'.strtolower($oldArea).'@glps.gateway.com',
                'branch' => 'Dealers '.$oldArea,
                'region' => $oldArea,
            ]);
        }
        User::factory()->create([
            'role' => User::ROLE_CENTRAL_ADMIN,
            'status' => 'active',
            'username' => 'CentralAdmin.honda',
            'email' => 'centraladmin.honda@glps.gateway.com',
            'brand' => 'HONDA',
            'branch' => null,
            'region' => null,
        ]);

        $this->seed(RegionalLtoAccountsSeeder::class);
        $this->seed(BranchGmAccountsSeeder::class);
        $this->seed(CentralAdminAccountsSeeder::class);

        $dealers = User::where('role', User::ROLE_DEALERS)->get();
        $gms = User::where('role', User::ROLE_GM)->where('status', 'active')->get();
        $centralAdmins = User::where('role', User::ROLE_CENTRAL_ADMIN)->get();
        $this->assertCount(95, $dealers);
        $this->assertCount(95, $gms);
        $this->assertCount(1, $centralAdmins);
        $this->assertEqualsCanonicalizing(self::EXPECTED_95_DEALERS, $dealers->pluck('branch')->all());
        $this->assertSame('centraladmin', $centralAdmins->sole()->username);
        $this->assertNull($centralAdmins->sole()->branch);
        $this->assertNull($centralAdmins->sole()->brand);
        $this->assertNull($centralAdmins->sole()->region);
        $this->assertSame(0, $dealers->where('status', '!=', 'active')->count());
        $this->assertSame(0, $centralAdmins->where('status', '!=', 'active')->count());

        // Zero regional dealers and zero legacy brand-wide Central Admins remain.
        foreach (['dealer-admin.palawan', 'dealer-admin.negros', 'dealer-admin.ncr', 'dealer-admin.cebu', 'CentralAdmin.honda'] as $removed) {
            $this->assertDatabaseMissing('users', ['username' => $removed]);
        }

        $luzonCount = 0;
        $visminCount = 0;
        $upperNameSets = [];

        foreach ($dealers as $dealer) {
            $entry = VehicleBranches::find($dealer->branch);
            $this->assertNotNull($entry, "Branch {$dealer->branch} must resolve cleanly");
            $this->assertSame($entry['region'], $dealer->region, "Area mismatch for {$dealer->branch}");
            $this->assertSame($entry['brand'], $dealer->brand, "Brand mismatch for {$dealer->branch}");

            $cnc = $dealer->assignedCncGroup();
            $this->assertContains($cnc, [User::CNC_LUZON, User::CNC_VISMIN], "CNC missing for {$dealer->branch}");
            $cnc === User::CNC_LUZON ? $luzonCount++ : $visminCount++;

            // Every dealer's area has both an active LTO Supervisor and LTO Staff.
            $this->assertTrue(
                User::where('role', User::ROLE_LTO_SUPERVISOR)->where('region', $dealer->region)->exists(),
                "Missing LTO Supervisor for {$dealer->region}"
            );
            $this->assertTrue(
                User::where('role', User::ROLE_LTO_STAFF)->where('region', $dealer->region)->exists(),
                "Missing LTO Staff for {$dealer->region}"
            );

            $upperNameSets[$dealer->branch] = array_values(array_unique(array_map(
                fn (string $name) => mb_strtoupper(str_replace('ñ', 'Ñ', trim($name)), 'UTF-8'),
                VehicleBranches::namesFor($entry['branch'])
            )));
        }

        // Exact geographic CNC split: 53 Luzon (6 areas) + 42 VisMin (4 areas).
        $this->assertSame(53, $luzonCount);
        $this->assertSame(42, $visminCount);

        // Specific confirmed routing assignments across the full branch circle (Dealer, GM, Central Admin).
        $this->assertSame('CAMARINES SUR', User::where('role', User::ROLE_DEALERS)->where('branch', 'Mitsubishi Legazpi')->sole()->region);
        $this->assertSame(User::CNC_LUZON, User::where('role', User::ROLE_DEALERS)->where('branch', 'Mitsubishi Legazpi')->sole()->assignedCncGroup());
        $this->assertSame('ISABELA', User::where('role', User::ROLE_DEALERS)->where('branch', 'Honda Cauayan')->sole()->region);
        $this->assertSame(User::CNC_LUZON, User::where('role', User::ROLE_DEALERS)->where('branch', 'Honda Cauayan')->sole()->assignedCncGroup());
        $this->assertSame('CAMARINES SUR', User::where('role', User::ROLE_GM)->where('branch', 'Mitsubishi Legazpi')->sole()->region);

        // Zero pairwise branch-matching overlap between any two dealers.
        $keys = array_keys($upperNameSets);
        for ($i = 0; $i < count($keys); $i++) {
            for ($j = $i + 1; $j < count($keys); $j++) {
                $this->assertFalse(VehicleBranches::same($keys[$i], $keys[$j]), "{$keys[$i]} collided with {$keys[$j]}");
                $this->assertSame([], array_values(array_intersect($upperNameSets[$keys[$i]], $upperNameSets[$keys[$j]])), "{$keys[$i]} names overlapped {$keys[$j]}");
            }
        }
    }

    public function test_previously_broken_six_dealers_have_full_isolated_visibility(): void
    {
        $this->seed(RegionalDealerAccountsSeeder::class);
        $workflow = app(LtoRequestWorkflow::class);

        $targets = [
            'ICAUR Makati' => ['brand' => 'ICAR', 'region' => 'NCR', 'stored_branch' => 'ICAUR MAKATI'],
            'ICAUR Cebu' => ['brand' => 'ICAR', 'region' => 'CEBU', 'stored_branch' => 'ICAR CEBU'],
            'ICAUR Davao' => ['brand' => 'ICAR', 'region' => 'DAVAO', 'stored_branch' => 'ICAUR Davao'],
            'FUSO Lipa' => ['brand' => 'FUSO', 'region' => 'SOUTH LUZON', 'stored_branch' => 'FUSO LIPA'],
            'Vinfast V. Rama' => ['brand' => 'VINFAST', 'region' => 'CEBU', 'stored_branch' => 'VINFAST V. RAMA'],
            'Mercedes Benz Cebu' => ['brand' => 'MERCEDES-BENZ', 'region' => 'CEBU', 'stored_branch' => 'MERCEDES-BENZ CEBU'],
        ];

        $recordsByBranch = [];
        foreach ($targets as $branchName => $spec) {
            $recordsByBranch[$branchName] = LtoRecord::create([
                'brand' => $spec['brand'],
                'branch' => $spec['stored_branch'],
                'region' => $spec['region'],
                'model' => 'TEST MODEL',
                'customer' => 'CUSTOMER '.$branchName,
                'cs_no' => 'CS'.substr(md5($branchName), 0, 8),
                'status' => 'Encoded',
                'yana_status' => 'For Request',
            ]);
        }

        foreach ($targets as $branchName => $spec) {
            $dealer = User::where('role', User::ROLE_DEALERS)->where('branch', $branchName)->sole();
            $ownRecord = $recordsByBranch[$branchName];

            $this->assertSame([$ownRecord->id], $workflow->visibleRecords($dealer)->pluck('id')->all(), $branchName);
            $this->actingAs($dealer)->get(route('lto.show', $ownRecord))->assertOk();

            foreach ($recordsByBranch as $otherBranch => $otherRecord) {
                if ($otherBranch === $branchName) {
                    continue;
                }
                $this->actingAs($dealer)->get(route('lto.show', $otherRecord))->assertNotFound();
            }
        }
    }

    public function test_cnc_luzon_and_vismin_receive_only_their_areas_records_and_notifications(): void
    {
        Storage::fake('registration_documents');
        config(['registration-documents.disk' => 'registration_documents']);

        $cncLuzon = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON, 'must_change_password' => false]);
        $cncVismin = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_VISMIN, 'must_change_password' => false]);
        $staffIsabela = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'ISABELA', 'must_change_password' => false]);
        $staffCamsur = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'CAMARINES SUR', 'must_change_password' => false]);
        $staffCebu = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'CEBU', 'must_change_password' => false]);
        $supIsabela = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'ISABELA', 'must_change_password' => false]);
        $supCamsur = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'CAMARINES SUR', 'must_change_password' => false]);
        $supCebu = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'CEBU', 'must_change_password' => false]);

        $cauayan = $this->financingRegisteredRecord('HONDA', 'Honda Cauayan', 'ISABELA', 'CSCAUAYAN1', $staffIsabela);
        $legazpi = $this->financingRegisteredRecord('MITSUBISHI', 'Mitsubishi Legazpi', 'CAMARINES SUR', 'CSLEGAZPI1', $staffCamsur);
        $cebu = $this->financingRegisteredRecord('VINFAST', 'Vinfast V. Rama', 'CEBU', 'CSCEBU1', $staffCebu);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing([$cauayan->id, $legazpi->id], $workflow->visibleRecords($cncLuzon)->pluck('id')->all());
        $this->assertSame([$cebu->id], $workflow->visibleRecords($cncVismin)->pluck('id')->all());

        // Confirm Original CR on Honda Cauayan (ISABELA) -> notifies ONLY CNC Luzon, NOT CNC VisMin.
        $this->actingAs($staffIsabela)->patchJson(route('lto.original-cr.update', $cauayan), [
            'has_original_cr' => true,
            'original_cr_confirmed' => true,
        ])->assertOk();

        $notifs = app(ProcessingNotifications::class);
        $this->assertSame(1, $notifs->inbox($cncLuzon)->where('kind', 'original_cr_confirmed')->where('lto_record_id', $cauayan->id)->count());
        $this->assertSame(0, $notifs->inbox($cncVismin)->where('lto_record_id', $cauayan->id)->count());

        // Signed CNC transmittal for Mitsubishi Legazpi (CAMARINES SUR) -> notifies ONLY CNC Luzon + CamSur LTO.
        $legazpi->update(['has_original_cr' => true]);
        $this->actingAs($staffCamsur)->post(route('customer-transmittals.store'), [
            'record_ids' => [$legazpi->id],
            'transmittal_type' => CustomerTransmittal::TYPE_FINANCING,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $transmittal = $legazpi->fresh()->customerTransmittal;
        $this->actingAs($staffCamsur)->post(route('customer-transmittals.upload', $transmittal), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned"),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $notifs->inbox($cncLuzon)->where('kind', 'transmitted')->where('customer_transmittal_id', $transmittal->id)->count());
        $this->assertSame(0, $notifs->inbox($cncVismin)->where('customer_transmittal_id', $transmittal->id)->count());
        $this->assertSame(1, $notifs->inbox($supCamsur)->where('kind', 'transmitted')->where('customer_transmittal_id', $transmittal->id)->count());
        $this->assertSame(0, $notifs->inbox($supCebu)->where('customer_transmittal_id', $transmittal->id)->count());
        $this->assertSame(0, $notifs->inbox($supIsabela)->where('customer_transmittal_id', $transmittal->id)->count());

        // CNC Luzon confirms Bank Transmittal on Legazpi -> notifies ONLY CamSur LTO, NOT Cebu or Isabela LTO.
        $this->actingAs($cncLuzon)->patchJson(route('lto.bank-transmittal.update', $legazpi), [
            'completed' => true,
            'confirmed' => true,
        ])->assertOk();

        $this->assertSame(1, $notifs->inbox($supCamsur)->where('kind', 'bank_transmittal_changed')->where('lto_record_id', $legazpi->id)->count());
        $this->assertSame(1, $notifs->inbox($staffCamsur)->where('kind', 'bank_transmittal_changed')->where('lto_record_id', $legazpi->id)->count());
        $this->assertSame(0, $notifs->inbox($supCebu)->where('kind', 'bank_transmittal_changed')->count());
        $this->assertSame(0, $notifs->inbox($supIsabela)->where('kind', 'bank_transmittal_changed')->count());
    }

    public function test_cancelled_upload_history_fee_lookup_series_and_import_activity_enforce_strict_isolation(): void
    {
        $ncrSup = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR', 'must_change_password' => false]);
        $cebuSup = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'CEBU', 'must_change_password' => false]);
        $ncrStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'must_change_password' => false]);
        $ncrDealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'must_change_password' => false]);
        $ncrGm = User::factory()->create(['role' => User::ROLE_GM, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'must_change_password' => false]);
        $hondaCentral = User::factory()->create(['role' => User::ROLE_CENTRAL_ADMIN, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'must_change_password' => false]);

        $ncrUpload = CancelledRegistrationUploadRecord::create([
            'item_id' => '901', 'vehicle_label' => 'NCR Unit', 'doc_type' => 'official_receipt',
            'filename' => 'ncr.pdf', 'user_id' => $ncrStaff->id, 'occurred_at' => now(),
        ]);
        $cebuUpload = CancelledRegistrationUploadRecord::create([
            'item_id' => '902', 'vehicle_label' => 'CEBU Unit', 'doc_type' => 'official_receipt',
            'filename' => 'cebu.pdf', 'user_id' => $cebuSup->id, 'occurred_at' => now(),
        ]);

        // Dealers, GM, Central Admin cannot read cancelled upload history.
        $this->actingAs($ncrDealer)->getJson(route('registration.cancelled-history.index'))->assertForbidden();
        $this->actingAs($ncrGm)->getJson(route('registration.cancelled-history.index'))->assertForbidden();
        $this->actingAs($hondaCentral)->getJson(route('registration.cancelled-history.index'))->assertForbidden();

        // NCR Supervisor sees only NCR upload; Cebu Supervisor sees only Cebu upload.
        $this->actingAs($ncrSup)->getJson(route('registration.cancelled-history.index'))
            ->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.id', (string) $ncrUpload->id);
        $this->actingAs($cebuSup)->getJson(route('registration.cancelled-history.index'))
            ->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.id', (string) $cebuUpload->id);

        // Dealers cannot inspect area import activity locks.
        $this->actingAs($ncrDealer)->getJson(route('lto.import.activity'))->assertForbidden();

        // LTO Staff/Supervisor cannot request series codes for another area.
        $this->actingAs($ncrStaff)->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'CEBU']))->assertForbidden();
        $this->actingAs($ncrStaff)->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR']))->assertOk();

        // Fee lookup isolation across GM, LTO Staff, and Dealers.
        ModelFeeReference::create(['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'CITY', 'lto_fee' => 1000, 'use_model_fees' => true]);
        ModelFeeReference::create(['brand' => 'HONDA', 'region' => 'CEBU', 'model' => 'CITY', 'lto_fee' => 2000, 'use_model_fees' => true]);
        ScopedFeeRate::create(['area' => 'NCR', 'brand' => 'HONDA', 'branch' => '', 'pnp_fee' => 11, 'misc_fee' => 11]);
        ScopedFeeRate::create(['area' => 'CEBU', 'brand' => 'HONDA', 'branch' => '', 'pnp_fee' => 99, 'misc_fee' => 99]);

        // GM locked to own branch & area.
        $this->actingAs($ncrGm)->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'CEBU']))
            ->assertOk()->assertJson(['area' => 'NCR', 'pnp_fee' => 11]);
        $this->actingAs($ncrGm)->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'branch' => 'Honda Alabang']))
            ->assertForbidden();

        // LTO Staff locked to own area.
        $this->actingAs($ncrStaff)->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'CEBU']))
            ->assertForbidden();
        $this->actingAs($ncrStaff)->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR']))
            ->assertOk()->assertJson(['area' => 'NCR', 'pnp_fee' => 11]);

        // Notification region lock for Dealers and GM; Central Admin is global (not region-locked).
        $this->actingAs($ncrDealer)->getJson(route('notifications.index'))
            ->assertOk()->assertJsonPath('region_locked', true)->assertJsonPath('regions', ['NCR']);
        $this->actingAs($ncrGm)->getJson(route('notifications.index'))
            ->assertOk()->assertJsonPath('region_locked', true)->assertJsonPath('regions', ['NCR']);
        $this->actingAs($hondaCentral)->getJson(route('notifications.index'))
            ->assertOk()->assertJsonPath('region_locked', false);
    }

    public function test_single_central_admin_has_view_only_access_across_all_branches_and_areas(): void
    {
        $centralAdmin = User::factory()->create([
            'role' => User::ROLE_CENTRAL_ADMIN, 'status' => 'active',
            'region' => null, 'brand' => null, 'branch' => null, 'must_change_password' => false,
        ]);

        $makatiRecord = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'MAKATI CLIENT', 'cs_no' => 'CSCA001', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $alabangRecord = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA ALABANG', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'ALABANG CLIENT', 'cs_no' => 'CSCA002', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $cebuRecord = LtoRecord::create([
            'brand' => 'ICAR', 'branch' => 'ICAUR CEBU', 'region' => 'CEBU', 'model' => '03',
            'customer' => 'CEBU CLIENT', 'cs_no' => 'CSCA003', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing(
            [$makatiRecord->id, $alabangRecord->id, $cebuRecord->id],
            $workflow->visibleRecords($centralAdmin)->pluck('id')->all()
        );

        $this->actingAs($centralAdmin)->get(route('lto.show', $makatiRecord))->assertOk();
        $this->actingAs($centralAdmin)->get(route('lto.show', $alabangRecord))->assertOk();
        $this->actingAs($centralAdmin)->get(route('lto.show', $cebuRecord))->assertOk();
    }

    public function test_it_admin_can_only_maintain_one_all_branches_central_admin_account(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Central Admin',
            'username' => 'centraladmin',
            'email' => 'centraladmin@example.test',
            'role' => User::ROLE_CENTRAL_ADMIN,
            'password' => 'password123',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created = User::where('username', 'centraladmin')->sole();
        $this->assertNull($created->brand);
        $this->assertNull($created->branch);
        $this->assertNull($created->region);

        // Reject creating a second Central Admin account.
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Duplicate Central Admin',
            'username' => 'central.dup',
            'email' => 'central.dup@example.test',
            'role' => User::ROLE_CENTRAL_ADMIN,
            'password' => 'password123',
        ])->assertSessionHasErrors('role');
    }

    public function test_table_filters_expose_all_available_brands_branches_and_regions_strictly_within_each_users_scope(): void
    {
        $itAdmin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'must_change_password' => false]);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'must_change_password' => false]);
        $cncLuzon = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON, 'must_change_password' => false]);
        $cncVismin = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_VISMIN, 'must_change_password' => false]);
        $supCamsur = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'CAMARINES SUR', 'must_change_password' => false]);
        $staffPalawan = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'PALAWAN', 'must_change_password' => false]);
        $staffIsabela = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'ISABELA', 'must_change_password' => false]);
        $gmMakati = User::factory()->create(['role' => User::ROLE_GM, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'must_change_password' => false]);
        $centralMakati = User::factory()->create(['role' => User::ROLE_CENTRAL_ADMIN, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'must_change_password' => false]);

        // Even with zero uploaded vehicle records, every user gets the full available catalog strictly within their scope.
        foreach ([$itAdmin, $ltoAdmin] as $globalUser) {
            $this->actingAs($globalUser)->get(route('lto.index'))->assertOk()
                ->assertViewHas('brands', fn ($brands) => $brands->count() === 17 && $brands->contains('ICAR') && $brands->contains('FUSO'))
                ->assertViewHas('branches', fn ($branches) => $branches->count() === 95 && $branches->contains('Honda Makati') && $branches->contains('Xpeng Cebu'))
                ->assertViewHas('regions', fn ($regions) => count($regions) === 10);

            $this->actingAs($globalUser)->get(route('customer-transmittals.index'))->assertOk()
                ->assertViewHas('brands', fn ($brands) => count($brands) === 17)
                ->assertViewHas('branches', fn ($branches) => count($branches) === 95)
                ->assertViewHas('areas', fn ($areas) => count($areas) === 10);
        }

        // LTO Admin on Fee Management sees all 17 dealership brands + 10 regions.
        $this->actingAs($ltoAdmin)->get(route('fees.index'))->assertOk()
            ->assertViewHas('brands', fn ($brands) => $brands->contains('ICAR') && $brands->contains('FUSO') && $brands->contains('HONDA'))
            ->assertViewHas('regions', fn ($regions) => count($regions) === 10);

        // CNC Luzon: 6 areas, 53 Luzon branches only, never Cebu/Davao/CDO/Negros branches.
        $this->actingAs($cncLuzon)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', User::CNC_AREAS[User::CNC_LUZON])
            ->assertViewHas('branches', fn ($branches) => $branches->count() === 53
                && $branches->contains('Honda Cauayan')
                && $branches->contains('Mitsubishi Legazpi')
                && ! $branches->contains('Honda Cebu City')
                && ! $branches->contains('ICAUR Davao'))
            ->assertViewHas('brands', fn ($brands) => ! $brands->contains('XPENG') && ! $brands->contains('MERCEDES-BENZ'));

        $this->actingAs($cncLuzon)->get(route('customer-transmittals.index'))->assertOk()
            ->assertViewHas('areas', User::CNC_AREAS[User::CNC_LUZON])
            ->assertViewHas('branches', fn ($branches) => count($branches) === 53 && ! in_array('Xpeng Cebu', $branches, true));

        // CNC VisMin: 4 areas, 42 VisMin branches only, never Luzon branches.
        $this->actingAs($cncVismin)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', User::CNC_AREAS[User::CNC_VISMIN])
            ->assertViewHas('branches', fn ($branches) => $branches->count() === 42
                && $branches->contains('Xpeng Cebu')
                && $branches->contains('Vinfast V. Rama')
                && ! $branches->contains('Honda Makati')
                && ! $branches->contains('Honda Cauayan')
                && ! $branches->contains('Mitsubishi Legazpi'))
            ->assertViewHas('brands', fn ($brands) => $brands->contains('XPENG') && ! $brands->contains('FUSO') && ! $brands->contains('BAIC'));

        // Area-locked LTO Supervisor (CAMARINES SUR): strictly 2 brands, 3 branches, 1 region.
        $this->actingAs($supCamsur)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', ['CAMARINES SUR'])
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['GEELY', 'MITSUBISHI'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Geely Naga', 'Mitsubishi CamSur', 'Mitsubishi Legazpi']);

        $this->actingAs($supCamsur)->get(route('customer-transmittals.index'))->assertOk()
            ->assertViewHas('areas', [])
            ->assertViewHas('brands', ['GEELY', 'MITSUBISHI'])
            ->assertViewHas('branches', ['Geely Naga', 'Mitsubishi CamSur', 'Mitsubishi Legazpi']);

        // Area-locked LTO Staff in single-dealer areas (PALAWAN & ISABELA).
        $this->actingAs($staffPalawan)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', ['PALAWAN'])
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['SUZUKI'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Suzuki Palawan']);

        $this->actingAs($staffIsabela)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', ['ISABELA'])
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['HONDA'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Honda Cauayan']);

        // Branch-scoped GM: strictly their own single brand, single branch, single area.
        $this->actingAs($gmMakati)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', ['NCR'])
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['HONDA'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Honda Makati']);

        $this->actingAs($gmMakati)->get(route('customer-transmittals.index'))->assertOk()
            ->assertViewHas('areas', [])
            ->assertViewHas('brands', ['HONDA'])
            ->assertViewHas('branches', ['Honda Makati']);

        // Central Admin: all 10 areas, all 17 brands, all 95 branches.
        $this->actingAs($centralMakati)->get(route('lto.index'))->assertOk()
            ->assertViewHas('regions', fn ($regions) => count($regions) === 10)
            ->assertViewHas('brands', fn ($brands) => $brands->count() === 17)
            ->assertViewHas('branches', fn ($branches) => $branches->count() === 95);

        $this->actingAs($centralMakati)->get(route('customer-transmittals.index'))->assertOk()
            ->assertViewHas('areas', fn ($areas) => count($areas) === 10)
            ->assertViewHas('brands', fn ($brands) => count($brands) === 17)
            ->assertViewHas('branches', fn ($branches) => count($branches) === 95);

        // Alias-aware SQL filtering: selecting canonical roster branch names matches alias/uppercase stored records.
        $makatiRec = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'FILTER MAKATI', 'cs_no' => 'CSFLT001', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $pampangaRec = LtoRecord::create([
            'brand' => 'GEELY', 'branch' => 'GEELY ANGELES', 'region' => 'NORTH LUZON', 'model' => 'COOLRAY',
            'customer' => 'FILTER PAMPANGA', 'cs_no' => 'CSFLT002', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);

        $this->actingAs($itAdmin)->get(route('lto.index', ['branch' => 'Honda Makati']))->assertOk()
            ->assertSee($makatiRec->cs_no)->assertDontSee($pampangaRec->cs_no);
        $this->actingAs($itAdmin)->get(route('lto.index', ['branch' => 'GEELY Pampanga']))->assertOk()
            ->assertSee($pampangaRec->cs_no)->assertDontSee($makatiRec->cs_no);
    }

    private function financingRegisteredRecord(string $brand, string $branch, string $region, string $csNo, User $staff): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => $brand,
            'branch' => $branch,
            'region' => $region,
            'model' => 'TEST UNIT',
            'customer' => 'CUSTOMER '.$csNo,
            'cs_no' => $csNo,
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'imported_closed_at' => now(),
            'has_physical_plate' => true,
            'has_original_cr' => false,
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 500000,
            'financing_company' => 'BDO',
            'created_by' => $staff->id,
        ]);

        Storage::disk('registration_documents')->put("proof-{$csNo}.pdf", '%PDF-1.4 proof');
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => 'registration_documents',
                'path' => "proof-{$csNo}.pdf",
                'original_name' => "{$type}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 14,
            ]);
        }

        return $record;
    }
}
