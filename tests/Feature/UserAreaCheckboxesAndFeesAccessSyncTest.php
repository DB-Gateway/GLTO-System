<?php

namespace Tests\Feature;

use App\Models\AccountAreaAccess;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class UserAreaCheckboxesAndFeesAccessSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AccountAreaAccess::flush();
    }

    public function test_users_tab_removes_email_and_add_branch_and_renders_area_checkboxes_and_new_roles(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $response = $this->actingAs($admin)->get(route('users.index'))->assertOk();

        $response->assertSee('New User Account')
            ->assertSee('Dealer Admin')
            ->assertSee('CNC Staff')
            ->assertSee('name="accessible_areas[]"', false)
            ->assertSee('data-area-select-all', false)
            ->assertSee('All Areas')
            ->assertSee('Reset to Default')
            ->assertSee('data-default-password-preview', false)
            ->assertDontSee('id="addBranchModal"', false)
            ->assertDontSee('+ Add Branch')
            ->assertDontSee('Add Branch')
            ->assertDontSee('<th>Email Address</th>', false)
            ->assertDontSee('name="email"', false)
            ->assertDontSee('name="password"', false)
            ->assertDontSee('Temporary Password')
            ->assertDontSee('Reset to Custom')
            ->assertDontSee('Custom Temporary Password')
            ->assertDontSee('CNC regions');

        // Confirm LTO Staff is NOT in DEFAULT_ALL_AREAS_ROLES while LTO Admin IS
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/const DEFAULT_ALL_AREAS_ROLES = \[[\s\S]*?LTO Admin[\s\S]*?\];/', $html);
        $this->assertDoesNotMatchRegularExpression('/const DEFAULT_ALL_AREAS_ROLES = \[[^\]]*LTO Staff[^\]]*\];/', $html);
    }

    public function test_it_admin_can_create_and_edit_lto_staff_and_lto_admin_with_area_checkboxes_without_email(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        // 1. Create LTO Staff with selected areas, NO email, and NO password input (uses preset role default)
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'All Area Staff',
            'username' => 'staff.allareas',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas_submitted' => '1',
            'accessible_areas' => User::REGIONS,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff = User::where('username', 'staff.allareas')->sole();
        $this->assertNull($staff->email);
        $this->assertSame(User::REGIONS, $staff->accessibleAreas());
        $this->assertTrue($staff->hasAllAreaAccess());
        $this->assertSame('ALL', $staff->region);
        $this->assertSame('S1', $staff->staff_code);
        $this->assertSame('S1 - All Areas', $staff->staffLabel());
        $this->assertTrue($staff->canAccessArea('PALAWAN'));
        $this->assertTrue($staff->canAccessArea('CEBU'));
        $this->assertFalse($staff->must_change_password);
        $this->assertTrue(Hash::check('GatewayLTOStaff2026', $staff->password));

        // 2. Edit LTO Staff to specific subset of areas
        $this->actingAs($admin)->put(route('users.update', $staff), [
            'name' => 'All Area Staff',
            'username' => 'staff.allareas',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas_submitted' => '1',
            'accessible_areas' => ['NCR', 'CEBU'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff->refresh();
        $this->assertSame(['NCR', 'CEBU'], $staff->accessibleAreas());
        $this->assertTrue($staff->canAccessArea('NCR'));
        $this->assertTrue($staff->canAccessArea('CEBU'));
        $this->assertFalse($staff->canAccessArea('DAVAO'));

        // Multi-area LTO Staff sees records created in NCR and CEBU, but not DAVAO
        $ncrRec = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'A', 'cs_no' => 'STAFF-NCR-1',
            'branch' => 'Honda Makati', 'region' => 'NCR', 'status' => 'Encoded', 'created_by' => $staff->id,
        ]);
        $cebuRec = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'B', 'cs_no' => 'STAFF-CEBU-1',
            'branch' => 'Honda Cebu City', 'region' => 'CEBU', 'status' => 'Encoded', 'created_by' => $staff->id,
        ]);
        $davaoRec = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'C', 'cs_no' => 'STAFF-DVO-1',
            'branch' => 'Honda Davao', 'region' => 'DAVAO', 'status' => 'Encoded', 'created_by' => $staff->id,
        ]);
        $visibleIds = app(LtoRequestWorkflow::class)->visibleRecords($staff)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ncrRec->id, $cebuRec->id], $visibleIds);

        // 3. Create LTO Admin with All areas checked (default) and preset default password
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'New LTO Admin',
            'username' => 'ltoadmin.two',
            'role' => User::ROLE_LTO_ADMIN,
            'accessible_areas_submitted' => '1',
            'accessible_areas' => User::REGIONS,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $ltoAdmin = User::where('username', 'ltoadmin.two')->sole();
        $this->assertNull($ltoAdmin->email);
        $this->assertSame(User::REGIONS, $ltoAdmin->accessibleAreas());
        $this->assertTrue($ltoAdmin->hasAllAreaAccess());
        $this->assertFalse($ltoAdmin->must_change_password);
        $this->assertTrue(Hash::check('GatewayLTOAdmin2026', $ltoAdmin->password));

        // 4. Require username when email is omitted
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Missing Username',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas_submitted' => '1',
            'accessible_areas' => ['NCR'],
            'password' => 'temporary-password',
        ])->assertSessionHasErrors('username');
    }

    public function test_dealer_admin_requires_specific_area_branch_and_brand_without_email(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Makati Dealer Admin',
            'username' => 'dealeradmin.makati',
            'role' => User::ROLE_DEALERS,
            'region' => 'NCR',
            'brand' => 'HONDA',
            'branch' => 'Honda Makati',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $dealer = User::where('username', 'dealeradmin.makati')->sole();
        $this->assertSame('Dealer Admin', $dealer->role);
        $this->assertTrue($dealer->isDealers());
        $this->assertTrue($dealer->isDealerAdmin());
        $this->assertNull($dealer->email);
        $this->assertSame('NCR', $dealer->region);
        $this->assertSame('HONDA', $dealer->brand);
        $this->assertSame('Honda Makati', $dealer->branch);
        $this->assertSame(['NCR'], $dealer->accessibleAreas());
        $this->assertFalse($dealer->must_change_password);
        $this->assertTrue(Hash::check('GatewayDealerAdmin2026', $dealer->password));

        // Mismatched brand rejected
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Wrong Brand Dealer',
            'username' => 'dealeradmin.wrongbrand',
            'role' => User::ROLE_DEALERS,
            'region' => 'NCR',
            'brand' => 'SUZUKI',
            'branch' => 'Honda Makati',
            'password' => 'temporary-password',
        ])->assertSessionHasErrors('brand');
    }

    public function test_cnc_and_cnc_staff_use_per_region_checkboxes_and_have_identical_permissions(): void
    {
        Storage::fake('registration_documents');
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        foreach ([
            ['CNC Regional', 'cnc.custom', User::ROLE_CNC, ['NCR', 'PALAWAN']],
            ['CNC Staff Regional', 'cnc.staff1', User::ROLE_CNC_STAFF, ['NCR', 'PALAWAN']],
        ] as [$name, $username, $role, $areas]) {
            $this->actingAs($admin)->post(route('users.store'), [
                'name' => $name,
                'username' => $username,
                'role' => $role,
                'accessible_areas_submitted' => '1',
                'accessible_areas' => $areas,
                'password' => 'temporary-password',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $cnc = User::where('username', 'cnc.custom')->sole();
        $cncStaff = User::where('username', 'cnc.staff1')->sole();
        $cnc->update(['must_change_password' => false]);
        $cncStaff->update(['must_change_password' => false]);

        $this->assertSame(User::ROLE_CNC_STAFF, $cncStaff->role);
        $this->assertTrue($cncStaff->isCNC());
        $this->assertTrue($cncStaff->isCncStaff());
        $this->assertSame(['NCR', 'PALAWAN'], $cnc->cncAreas());
        $this->assertSame(['NCR', 'PALAWAN'], $cncStaff->cncAreas());
        $this->assertTrue(Gate::forUser($cncStaff)->allows('confirm-bank-transmittal'));
        $this->assertTrue(Gate::forUser($cncStaff)->allows('view-customer-transmittals'));
        $this->assertFalse(Gate::forUser($cncStaff)->allows('manage-user-accounts'));
        $this->assertFalse(Gate::forUser($cncStaff)->allows('edit-fee-amounts'));

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $palawanVehicle = LtoRecord::create([
            'brand' => 'SUZUKI', 'model' => 'S-PRESSO', 'customer' => 'PAL CUST', 'cs_no' => 'CNC-PAL-01',
            'branch' => 'Suzuki Palawan', 'region' => 'PALAWAN', 'status' => 'Registered', 'yana_status' => 'Registered',
            'outstanding_balance' => 200000, 'financing_company' => 'BDO', 'has_original_cr' => true,
        ]);
        $cebuVehicle = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'CEB CUST', 'cs_no' => 'CNC-CEB-01',
            'branch' => 'Honda Cebu City', 'region' => 'CEBU', 'status' => 'Registered', 'yana_status' => 'Registered',
            'outstanding_balance' => 200000, 'financing_company' => 'BPI', 'has_original_cr' => true,
        ]);

        // Both CNC and CNC Staff see PALAWAN vehicle, not CEBU vehicle
        $workflow = app(LtoRequestWorkflow::class);
        foreach ([$cnc, $cncStaff] as $account) {
            $this->assertSame([$palawanVehicle->id], $workflow->visibleRecords($account)->pluck('id')->all());
            $this->actingAs($account)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 1);
            $this->get(route('lto.show', $palawanVehicle))->assertOk();
            $this->get(route('lto.show', $cebuVehicle))->assertNotFound();
            $this->get(route('users.index'))->assertForbidden();
            $this->get(route('fees.index'))->assertForbidden();
            $this->get(route('profile.edit'))->assertOk()->assertSee('NCR, PALAWAN');
        }

        // CNC Staff can confirm bank transmittal in PALAWAN (same function as CNC)
        $path = 'palawan-signed.pdf';
        Storage::disk('registration_documents')->put($path, '%PDF-1.4 signed');
        $form = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_FINANCING, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [['id' => $palawanVehicle->id]], 'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => $path,
            'original_name' => $path, 'mime_type' => 'application/pdf', 'prepared_by_name' => 'LTO Staff',
        ]);
        $palawanVehicle->update(['customer_transmittal_id' => $form->id]);

        $this->assertTrue(app(CustomerTransmittalWorkflow::class)->canAccessBankTransmittal($cncStaff, $form));
        $this->actingAs($cncStaff)->post(route('customer-transmittals.bank-receipt.upload', $form), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 receipt'),
        ])->assertRedirect();
        $this->assertTrue($form->fresh()->hasBankReceipt());
    }

    public function test_new_users_added_by_it_admin_reflect_in_lto_admin_fees_export_and_import_updates_checkboxes(): void
    {
        $itAdmin = User::factory()->create([
            'name' => 'IT Admin', 'username' => 'itadmin', 'role' => User::ROLE_IT_ADMIN,
            'status' => 'active', 'accessible_areas' => User::REGIONS,
        ]);
        $ltoAdmin = User::factory()->create([
            'name' => 'Ms. Cora', 'username' => 'ltoadmin', 'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active', 'accessible_areas' => User::REGIONS,
        ]);

        // IT Admin creates new LTO Staff, CNC Staff, and Dealer Admin accounts
        $this->actingAs($itAdmin)->post(route('users.store'), [
            'name' => 'Staff Multi', 'username' => 'staff.multi', 'role' => User::ROLE_LTO_STAFF,
            'accessible_areas_submitted' => '1', 'accessible_areas' => User::REGIONS, 'password' => 'temporary-password',
        ])->assertSessionHasNoErrors();
        $this->actingAs($itAdmin)->post(route('users.store'), [
            'name' => 'CNC Staff One', 'username' => 'cnc.staff.one', 'role' => User::ROLE_CNC_STAFF,
            'accessible_areas_submitted' => '1', 'accessible_areas' => ['NCR', 'SOUTH LUZON'], 'password' => 'temporary-password',
        ])->assertSessionHasNoErrors();
        $this->actingAs($itAdmin)->post(route('users.store'), [
            'name' => 'Makati Dealer', 'username' => 'dealer.makati.new', 'role' => User::ROLE_DEALERS,
            'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati', 'password' => 'temporary-password',
        ])->assertSessionHasNoErrors();

        // LTO Admin exports the Fees workbook
        $service = app(FeeTemplateImportExportService::class);
        $spreadsheet = $service->exportWorkbook();

        // Verify ACCOUNTS ACCESS contains the newly added users with exact Yes/blank checkboxes
        $accountsSheet = $spreadsheet->getSheetByName(FeeTemplateImportExportService::ACCOUNTS_ACCESS_SHEET);
        $this->assertNotNull($accountsSheet);
        $this->assertSame('ACCOUNT NAME', $accountsSheet->getCell('B3')->getValue());
        $this->assertSame('USERNAME', $accountsSheet->getCell('C3')->getValue());
        $this->assertSame('ROLE', $accountsSheet->getCell('D3')->getValue());

        $areaColByName = [];
        for ($c = 5; $c <= 14; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $areaColByName[strtoupper(trim((string) $accountsSheet->getCell("{$col}3")->getValue()))] = $col;
        }
        $this->assertArrayHasKey('NCR', $areaColByName);
        $this->assertArrayHasKey('PALAWAN', $areaColByName);
        $this->assertArrayHasKey('CEBU', $areaColByName);

        $rowsByUsername = [];
        for ($r = 4; $r <= $accountsSheet->getHighestRow(); $r++) {
            $uname = trim((string) $accountsSheet->getCell("C{$r}")->getValue());
            if ($uname !== '') {
                $rowsByUsername[$uname] = $r;
            }
        }
        $this->assertArrayHasKey('staff.multi', $rowsByUsername);
        $this->assertArrayHasKey('cnc.staff.one', $rowsByUsername);
        $this->assertArrayHasKey('ltoadmin', $rowsByUsername);

        $cncRow = $rowsByUsername['cnc.staff.one'];
        $this->assertSame('CNC Staff', $accountsSheet->getCell("D{$cncRow}")->getValue());
        $this->assertSame('Yes', $accountsSheet->getCell($areaColByName['NCR'].$cncRow)->getValue());
        $this->assertSame('Yes', $accountsSheet->getCell($areaColByName['SOUTH LUZON'].$cncRow)->getValue());
        $this->assertSame('', (string) $accountsSheet->getCell($areaColByName['CEBU'].$cncRow)->getValue());

        $staffRow = $rowsByUsername['staff.multi'];
        foreach ($areaColByName as $col) {
            $this->assertSame('Yes', $accountsSheet->getCell($col.$staffRow)->getValue());
        }

        // Verify DEALERS ACCESS reflects the newly added Dealer Admin account
        $dealersSheet = $spreadsheet->getSheetByName(FeeTemplateImportExportService::DEALERS_ACCESS_SHEET);
        $this->assertNotNull($dealersSheet);
        $foundDealerAdmin = false;
        for ($r = 4; $r <= $dealersSheet->getHighestRow(); $r++) {
            if (str_contains((string) $dealersSheet->getCell("E{$r}")->getValue(), 'dealer.makati.new')) {
                $foundDealerAdmin = true;
                break;
            }
        }
        $this->assertTrue($foundDealerAdmin, 'Newly created Dealer Admin should appear in DEALERS ACCESS.');

        // Now LTO Admin edits ACCOUNTS ACCESS in the workbook:
        // - Grant CEBU and revoke SOUTH LUZON for cnc.staff.one
        // - Revoke PALAWAN for staff.multi
        $accountsSheet->setCellValue($areaColByName['CEBU'].$cncRow, 'Yes');
        $accountsSheet->setCellValue($areaColByName['SOUTH LUZON'].$cncRow, '');
        $accountsSheet->setCellValue($areaColByName['PALAWAN'].$staffRow, '');

        $tmpPath = tempnam(sys_get_temp_dir(), 'gls-fee-access-').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $uploaded = new UploadedFile($tmpPath, 'fees-access-edit.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $preview = $service->previewImport($uploaded, $ltoAdmin);
            $this->assertSame(3, count($preview['changes']));

            $service->applyImport($preview['token'], $ltoAdmin);

            $cncStaffFresh = User::where('username', 'cnc.staff.one')->sole();
            $this->assertSame(['NCR', 'CEBU'], $cncStaffFresh->accessibleAreas());
            $this->assertTrue($cncStaffFresh->canAccessArea('CEBU'));
            $this->assertFalse($cncStaffFresh->canAccessArea('SOUTH LUZON'));

            $staffFresh = User::where('username', 'staff.multi')->sole();
            $this->assertFalse($staffFresh->canAccessArea('PALAWAN'));
            $this->assertTrue($staffFresh->canAccessArea('NCR'));
            $this->assertCount(9, $staffFresh->accessibleAreas());
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_lto_admin_fees_import_creates_and_updates_users_in_accounts_access(): void
    {
        $ltoAdmin = User::factory()->create([
            'name' => 'Head Sales Support - Cora Ortega',
            'username' => 'ltoadmin',
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'accessible_areas' => User::REGIONS,
        ]);
        $existingCncStaff = User::create([
            'name' => 'CNC Staff - Existing User',
            'username' => 'cncstaff.existing',
            'email' => null,
            'role' => User::ROLE_CNC_STAFF,
            'accessible_areas' => ['NCR'],
            'status' => 'active',
            'password' => Hash::make(User::defaultPasswordForRole(User::ROLE_CNC_STAFF)),
            'must_change_password' => false,
        ]);

        $service = app(FeeTemplateImportExportService::class);
        $spreadsheet = $service->exportWorkbook();
        $sheet = $spreadsheet->getSheetByName(FeeTemplateImportExportService::ACCOUNTS_ACCESS_SHEET);
        $this->assertNotNull($sheet);

        $areaCols = [];
        for ($c = 5; $c <= 14; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $areaCols[strtoupper(trim((string) $sheet->getCell("{$col}3")->getValue()))] = $col;
        }

        // Locate existing CNC Staff row
        $existingRow = null;
        for ($r = 4; $r <= $sheet->getHighestRow(); $r++) {
            if (trim((string) $sheet->getCell("C{$r}")->getValue()) === 'cncstaff.existing') {
                $existingRow = $r;
                break;
            }
        }
        $this->assertNotNull($existingRow);

        // 1. Update existing user: rename, promote CNC Staff -> CNC, add CEBU area
        $sheet->setCellValue("B{$existingRow}", 'CNC Supervisor - Existing Promoted');
        $sheet->setCellValue("D{$existingRow}", 'CNC');
        $sheet->setCellValue($areaCols['CEBU'].$existingRow, 'Yes');

        // 2. Add two brand-new user rows below the table (LTO Staff + CNC Staff)
        $newRow1 = $sheet->getHighestRow() + 1;
        $sheet->setCellValue("B{$newRow1}", 'LTO Staff - Import Created');
        $sheet->setCellValue("C{$newRow1}", 'ltostaff.importcreated');
        $sheet->setCellValue("D{$newRow1}", 'LTO Staff');
        $sheet->setCellValue($areaCols['NCR'].$newRow1, 'Yes');
        $sheet->setCellValue($areaCols['CEBU'].$newRow1, 'Yes');

        $newRow2 = $newRow1 + 1;
        $sheet->setCellValue("B{$newRow2}", 'CNC Staff - Davao Import');
        $sheet->setCellValue("C{$newRow2}", 'cncstaff.davaoimport');
        $sheet->setCellValue("D{$newRow2}", 'CNC Staff');
        $sheet->setCellValue($areaCols['DAVAO'].$newRow2, 'Yes');

        $tmpPath = tempnam(sys_get_temp_dir(), 'gls-accounts-access-').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $uploaded = new UploadedFile($tmpPath, 'accounts-access-changes.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $previewResponse = $this->actingAs($ltoAdmin)
                ->postJson(route('fees.import.preview'), ['fee_file' => $uploaded])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('has_changes', true);

            $token = $previewResponse->json('token');
            $this->assertSame(2, $previewResponse->json('counts.adds'));
            $this->assertSame(3, $previewResponse->json('counts.edits'));

            $this->actingAs($ltoAdmin)
                ->postJson(route('fees.import.confirm'), ['token' => $token])
                ->assertOk()
                ->assertJsonPath('ok', true);

            // Verify existing user updated (name, role, areas, and password synced to new role default)
            $existingCncStaff->refresh();
            $this->assertSame('CNC Supervisor - Existing Promoted', $existingCncStaff->name);
            $this->assertSame(User::ROLE_CNC, $existingCncStaff->role);
            $this->assertSame(['NCR', 'CEBU'], $existingCncStaff->accessibleAreas());
            $this->assertTrue(Hash::check('GatewayCNC2026', $existingCncStaff->password));
            $this->assertFalse($existingCncStaff->must_change_password);

            // Verify new LTO Staff created
            $newStaff = User::where('username', 'ltostaff.importcreated')->sole();
            $this->assertSame('LTO Staff - Import Created', $newStaff->name);
            $this->assertSame(User::ROLE_LTO_STAFF, $newStaff->role);
            $this->assertSame(['NCR', 'CEBU'], $newStaff->accessibleAreas());
            $this->assertSame('LTO Multi-Area Department', $newStaff->branch);
            $this->assertNotNull($newStaff->staff_code);
            $this->assertNull($newStaff->email);
            $this->assertTrue(Hash::check('GatewayLTOStaff2026', $newStaff->password));
            $this->assertFalse($newStaff->must_change_password);

            // Verify new CNC Staff created
            $newCncStaff = User::where('username', 'cncstaff.davaoimport')->sole();
            $this->assertSame('CNC Staff - Davao Import', $newCncStaff->name);
            $this->assertSame(User::ROLE_CNC_STAFF, $newCncStaff->role);
            $this->assertSame(['DAVAO'], $newCncStaff->accessibleAreas());
            $this->assertNull($newCncStaff->branch);
            $this->assertNull($newCncStaff->email);
            $this->assertTrue(Hash::check('GatewayCNCStaff2026', $newCncStaff->password));

            // Re-export & re-import should now detect 0 changes
            $freshExport = $service->exportWorkbook();
            $roundTripPath = tempnam(sys_get_temp_dir(), 'gls-accounts-rt-').'.xlsx';
            (new Xlsx($freshExport))->save($roundTripPath);
            $freshExport->disconnectWorksheets();
            try {
                $rtUpload = new UploadedFile($roundTripPath, 'accounts-rt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
                $rtPreview = $this->actingAs($ltoAdmin)
                    ->postJson(route('fees.import.preview'), ['fee_file' => $rtUpload])
                    ->assertOk();
                $this->assertFalse($rtPreview->json('has_changes'));
            } finally {
                @unlink($roundTripPath);
            }
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_lto_admin_fees_import_creates_and_updates_dealer_admins_in_dealers_access(): void
    {
        $ltoAdmin = User::factory()->create([
            'name' => 'Head Sales Support - Cora Ortega',
            'username' => 'ltoadmin',
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'accessible_areas' => User::REGIONS,
        ]);

        $makatiDealer = User::create([
            'name' => 'Honda Makati',
            'username' => 'dealer.makati.one',
            'email' => null,
            'role' => User::ROLE_DEALERS,
            'brand' => 'HONDA',
            'branch' => 'Honda Makati',
            'region' => 'NCR',
            'accessible_areas' => ['NCR'],
            'status' => 'active',
            'password' => Hash::make(User::defaultPasswordForRole(User::ROLE_DEALERS)),
            'must_change_password' => false,
        ]);

        $cebuDealer = User::create([
            'name' => 'Honda Cebu City',
            'username' => 'dealer.cebu.old',
            'email' => null,
            'role' => User::ROLE_DEALERS,
            'brand' => 'HONDA',
            'branch' => 'Honda Cebu City',
            'region' => 'CEBU',
            'accessible_areas' => ['CEBU'],
            'status' => 'active',
            'password' => Hash::make(User::defaultPasswordForRole(User::ROLE_DEALERS)),
            'must_change_password' => false,
        ]);

        $service = app(FeeTemplateImportExportService::class);
        $spreadsheet = $service->exportWorkbook();
        $sheet = $spreadsheet->getSheetByName(FeeTemplateImportExportService::DEALERS_ACCESS_SHEET);
        $this->assertNotNull($sheet);

        $makatiRow = null;
        $cebuRow = null;
        $bacolodRow = null;
        for ($r = 4; $r <= $sheet->getHighestRow(); $r++) {
            $label = strtoupper(trim((string) $sheet->getCell("C{$r}")->getValue()));
            if ($label === 'HONDA MAKATI') {
                $makatiRow = $r;
            } elseif ($label === 'HONDA CEBU CITY' || $label === 'HONDA CEBU') {
                $cebuRow = $r;
            } elseif ($label === 'HONDA BACOLOD') {
                $bacolodRow = $r;
            }
        }
        $this->assertNotNull($makatiRow);
        $this->assertNotNull($cebuRow);
        $this->assertNotNull($bacolodRow);

        // 1. Add a new Dealer Admin on a branch that had none (Honda Bacolod)
        $sheet->setCellValue("E{$bacolodRow}", 'dealer-admin.hondabacolod.new');

        // 2. Append a second Dealer Admin on Honda Makati (comma-separated)
        $sheet->setCellValue("E{$makatiRow}", 'dealer.makati.one, dealer.makati.two');

        // 3. Rename existing Dealer Admin username AND move area on Honda Cebu
        $sheet->setCellValue("D{$cebuRow}", 'NEGROS');
        $sheet->setCellValue("E{$cebuRow}", 'dealer.cebu.renamed');

        // 4. Add a brand-new dealership branch + Dealer Admin row below the table
        $newBranchRow = $sheet->getHighestRow() + 1;
        $sheet->setCellValue("B{$newBranchRow}", 'H999');
        $sheet->setCellValue("C{$newBranchRow}", 'Honda New Gateway');
        $sheet->setCellValue("D{$newBranchRow}", 'DAVAO');
        $sheet->setCellValue("E{$newBranchRow}", 'dealer-admin.hondanewgateway');

        $tmpPath = tempnam(sys_get_temp_dir(), 'gls-dealers-access-').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $uploaded = new UploadedFile($tmpPath, 'dealers-access-changes.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $previewResponse = $this->actingAs($ltoAdmin)
                ->postJson(route('fees.import.preview'), ['fee_file' => $uploaded])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('has_changes', true);

            $token = $previewResponse->json('token');
            // 4 adds: bacolod dealer, makati #2 dealer, new branch, new branch dealer; 2 edits: cebu area move + cebu username rename
            $this->assertSame(4, $previewResponse->json('counts.adds'));
            $this->assertSame(2, $previewResponse->json('counts.edits'));

            $this->actingAs($ltoAdmin)
                ->postJson(route('fees.import.confirm'), ['token' => $token])
                ->assertOk()
                ->assertJsonPath('ok', true);

            // 1. New Dealer Admin for Honda Bacolod
            $bacolodUser = User::where('username', 'dealer-admin.hondabacolod.new')->sole();
            $this->assertSame(User::ROLE_DEALERS, $bacolodUser->role);
            $this->assertSame('HONDA', $bacolodUser->brand);
            $this->assertSame('NEGROS', $bacolodUser->region);
            $this->assertSame(['NEGROS'], $bacolodUser->accessibleAreas());
            $this->assertTrue(Hash::check('GatewayDealerAdmin2026', $bacolodUser->password));
            $this->assertFalse($bacolodUser->must_change_password);

            // 2. Second Dealer Admin for Honda Makati (original preserved)
            $this->assertDatabaseHas('users', ['id' => $makatiDealer->id, 'username' => 'dealer.makati.one']);
            $makatiSecond = User::where('username', 'dealer.makati.two')->sole();
            $this->assertSame(User::ROLE_DEALERS, $makatiSecond->role);
            $this->assertSame('NCR', $makatiSecond->region);
            $this->assertSame('HONDA', $makatiSecond->brand);

            // 3. Existing Cebu Dealer Admin updated in-place (same id) with new username & NEGROS area
            $cebuDealer->refresh();
            $this->assertSame('dealer.cebu.renamed', $cebuDealer->username);
            $this->assertSame('NEGROS', $cebuDealer->region);
            $this->assertSame(['NEGROS'], $cebuDealer->accessibleAreas());

            // 4. Brand-new dealership branch + Dealer Admin created
            $this->assertDatabaseHas('dealership_branches', [
                'branch' => 'Honda New Gateway',
                'brand' => 'HONDA',
                'region' => 'DAVAO',
            ]);
            $newBranchDealer = User::where('username', 'dealer-admin.hondanewgateway')->sole();
            $this->assertSame(User::ROLE_DEALERS, $newBranchDealer->role);
            $this->assertSame('Honda New Gateway', $newBranchDealer->branch);
            $this->assertSame('HONDA', $newBranchDealer->brand);
            $this->assertSame('DAVAO', $newBranchDealer->region);
            $this->assertTrue(Hash::check('GatewayDealerAdmin2026', $newBranchDealer->password));

            // Re-export & re-import should now detect 0 changes
            $freshExport = $service->exportWorkbook();
            $roundTripPath = tempnam(sys_get_temp_dir(), 'gls-dealers-rt-').'.xlsx';
            (new Xlsx($freshExport))->save($roundTripPath);
            $freshExport->disconnectWorksheets();
            try {
                $rtUpload = new UploadedFile($roundTripPath, 'dealers-rt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
                $rtPreview = $this->actingAs($ltoAdmin)
                    ->postJson(route('fees.import.preview'), ['fee_file' => $rtUpload])
                    ->assertOk();
                $this->assertFalse($rtPreview->json('has_changes'));
            } finally {
                @unlink($roundTripPath);
            }
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_lto_admin_fees_import_rejects_non_dealer_username_in_dealers_access(): void
    {
        $ltoAdmin = User::factory()->create([
            'name' => 'LTO Admin',
            'username' => 'ltoadmin',
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'accessible_areas' => User::REGIONS,
        ]);

        $service = app(FeeTemplateImportExportService::class);
        $spreadsheet = $service->exportWorkbook();
        $sheet = $spreadsheet->getSheetByName(FeeTemplateImportExportService::DEALERS_ACCESS_SHEET);
        $this->assertNotNull($sheet);
        $sheet->setCellValue('E4', 'ltoadmin');

        $tmpPath = tempnam(sys_get_temp_dir(), 'gls-dealers-bad-').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $uploaded = new UploadedFile($tmpPath, 'dealers-bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->actingAs($ltoAdmin)
                ->postJson(route('fees.import.preview'), ['fee_file' => $uploaded])
                ->assertStatus(422)
                ->assertJsonPath('ok', false);
        } finally {
            @unlink($tmpPath);
        }
    }
}
