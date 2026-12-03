<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OriginalCrAndBankTransmittalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'orig_cr_bank_test_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_dealer_keeps_region_branch_brand_filters_and_cannot_see_cnc_transmittals(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $cashRecord = $this->readyImportedRecord($staff, [
            'cs_no' => 'DEALER-CASH-01', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_physical_plate' => false,
        ]);
        $cncRecord = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-FIN-01', 'transmittal_type' => 'Financing', 'outstanding_balance' => 250000,
            'financing_company' => 'BDO', 'has_original_cr' => true,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $dealerForm = $workflow->create($staff, [$cashRecord->id], CustomerTransmittal::TYPE_CASH);
        $workflow->upload($dealerForm, $staff, UploadedFile::fake()->createWithContent('dealer.pdf', '%PDF-1.4 dealer'));
        $cncForm = $workflow->create($staff, [$cncRecord->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc.pdf', '%PDF-1.4 cnc'));

        // Dealer Vehicle Records keeps Region, Branch, Brand filters.
        $dealerLto = $this->actingAs($dealer)->get(route('lto.index'))->assertOk();
        $ltoXpath = $this->xpath($dealerLto);
        $this->assertSame(1, $ltoXpath->query('//select[@name="brand"]')->length);
        $this->assertSame(1, $ltoXpath->query('//select[@name="branch"]')->length);
        $this->assertSame(1, $ltoXpath->query('//select[@name="area"]')->length);

        // Dealer sees ONLY Dealer transmittals, NEVER CNC transmittals.
        $dealerTransmittals = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk();
        $dealerTransmittals->assertSee($dealerForm->reference())
            ->assertDontSee($cncForm->reference())
            ->assertDontSee('Financing · CNC');
        $this->get(route('customer-transmittals.show', $dealerForm))->assertOk()
            ->assertSeeText('CR Original Copy: No')->assertSeeText('Physical Plate Available: No');
        $this->get(route('customer-transmittals.show', $cncForm))->assertNotFound();
        $this->get(route('customer-transmittals.preview', $cncForm))->assertNotFound();

        // CNC sees ONLY CNC transmittals in Forms view, NEVER Dealer transmittals.
        $cncTransmittals = $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'forms']))->assertOk();
        $cncTransmittals->assertSee($cncForm->reference())
            ->assertDontSee($dealerForm->reference())
            ->assertDontSee('Cash · DEALER');
        $this->get(route('customer-transmittals.show', $cncForm))->assertOk()
            ->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only')
            ->assertDontSeeText('Physical Plate Available:');
        $this->get(route('customer-transmittals.show', $dealerForm))->assertNotFound();
        $this->get(route('customer-transmittals.preview', $dealerForm))->assertNotFound();

        $this->actingAs($staff)->patchJson(route('lto.original-cr.update', $cashRecord), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk();
        $this->patchJson(route('lto.physical-plate.update', $cashRecord), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();
        $this->get(route('customer-transmittals.show', $dealerForm))->assertOk()
            ->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only')->assertSeeText('Physical Plate Available: Yes');
        $this->actingAs($dealer)->get(route('customer-transmittals.show', $dealerForm))->assertOk()
            ->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only')->assertSeeText('Physical Plate Available: Yes');
        $this->actingAs($cnc)->get(route('customer-transmittals.show', $cncForm))->assertOk()
            ->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only');
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending']))->assertOk()
            ->assertSeeText($cashRecord->cs_no)->assertSeeText($cncRecord->cs_no);

        $this->actingAs($staff);
        $cncPaper = $this->get(route('customer-transmittals.print', $cncForm))->assertOk();
        $cncPaperXpath = $this->xpath($cncPaper);
        $this->assertSame(10, $cncPaperXpath->query('//table[@class="transmittal-vehicles"]/thead/tr/th')->length);
        $this->assertSame(['No', 'Yes', 'No', 'No'], array_map(
            fn ($idx) => $cncPaperXpath->evaluate('normalize-space(//table[@class="transmittal-vehicles"]/tbody/tr[1]/td['.$idx.'])'),
            [7, 8, 9, 10]
        ));
        $this->actingAs($cnc)->get(route('customer-transmittals.show', $cncForm))->assertOk()
            ->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only')
            ->assertDontSeeText('Physical Plate Available:');
    }

    public function test_lto_original_cr_confirmation_filters_and_top_transmittal_grouping(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $hondaMakati = $this->readyImportedRecord($staff, [
            'cs_no' => 'LTO-ORIGCR-01', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 150000, 'financing_company' => 'BPI',
        ]);
        $toyotaBgc = $this->readyImportedRecord($staff, [
            'cs_no' => 'LTO-ORIGCR-02', 'brand' => 'TOYOTA', 'branch' => 'TOYOTA BGC',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
        ]);

        // LTO Vehicle Records removes Completion & Transmittal Status filters, keeps Region/Branch/Brand, and exposes Original CR toggle.
        $ltoIndex = $this->actingAs($staff)->get(route('lto.index'))->assertOk();
        $indexXpath = $this->xpath($ltoIndex);
        $this->assertSame(1, $indexXpath->query('//select[@name="brand"]')->length);
        $this->assertSame(1, $indexXpath->query('//select[@name="branch"]')->length);
        $this->assertSame(1, $indexXpath->query('//select[@name="area"]')->length);
        $this->assertSame(0, $indexXpath->query('//select[@name="unit_status"]')->length);
        $this->assertSame(0, $indexXpath->query('//select[@name="transmittal_status"]')->length);
        $this->assertGreaterThanOrEqual(1, $indexXpath->query('//button[@data-original-cr-edit]')->length);

        // Non-LTO users cannot confirm Original CR copy.
        $this->actingAs($dealer)->patchJson(route('lto.original-cr.update', $hondaMakati), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertForbidden();
        $this->actingAs($cnc)->patchJson(route('lto.original-cr.update', $hondaMakati), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertForbidden();

        // LTO Staff confirms Original CR copy.
        $this->actingAs($staff)->patchJson(route('lto.original-cr.update', $hondaMakati), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_original_cr', true);

        $hondaMakati->refresh();
        $this->assertTrue($hondaMakati->has_original_cr);
        $this->assertNotNull($hondaMakati->original_cr_confirmed_at);
        $this->assertSame($staff->id, $hondaMakati->original_cr_confirmed_by);

        // LTO show page renders Original CR confirmation without Original CR badge.
        $this->get(route('lto.show', $hondaMakati))->assertOk()
            ->assertSee('data-saved-original-cr', false)
            ->assertDontSee('data-original-cr-badge', false);

        // Transmittal tab has top Dealer/CNC grouping dropdown (NOT in row) and Branch & Brand filters.
        $transmittalPage = $this->get(route('customer-transmittals.index'))->assertOk();
        $tXpath = $this->xpath($transmittalPage);
        $this->assertSame(1, $tXpath->query('//select[@data-transmittal-group-destination]')->length);
        $this->assertSame(['Dealer', 'CNC'], array_map(fn ($o) => trim($o->textContent), iterator_to_array($tXpath->query('//select[@data-transmittal-group-destination]/option'))));
        $this->assertSame(1, $tXpath->query('//a[@data-transmittal-group-prepare]')->length);
        $this->assertSame(0, $tXpath->query('//a[@data-transmittal-prepare-action]')->length);
        $this->assertSame(1, $tXpath->query('//select[@name="branch"]')->length);
        $this->assertSame(1, $tXpath->query('//select[@name="brand"]')->length);

        // Branch & Brand filters filter eligible vehicles properly.
        $this->get(route('customer-transmittals.index', ['branch' => 'HONDA MAKATI']))->assertOk()
            ->assertSee('LTO-ORIGCR-01')->assertDontSee('LTO-ORIGCR-02');
        $this->get(route('customer-transmittals.index', ['brand' => 'TOYOTA']))->assertOk()
            ->assertSee('LTO-ORIGCR-02')->assertDontSee('LTO-ORIGCR-01');

        // Bank Transmittal is locked until LTO prepares and uploads the signed CNC transmittal file.
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $hondaMakati), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $workflow->create($staff, [$hondaMakati->id], CustomerTransmittal::TYPE_FINANCING);
        // Still locked while the CNC transmittal has no signed file uploaded yet.
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $hondaMakati), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 cnc signed'));

        // Once LTO uploads the signed CNC transmittal and CNC completes Bank Transmittal, LTO cannot undo Original CR until CNC undoes Bank Transmittal.
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $hondaMakati), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true);

        $this->actingAs($staff)->patchJson(route('lto.original-cr.update', $hondaMakati), [
            'has_original_cr' => false, 'original_cr_confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('has_original_cr');

        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $hondaMakati), [
            'completed' => false, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', false);

        $this->actingAs($staff)->patchJson(route('lto.original-cr.update', $hondaMakati), [
            'has_original_cr' => false, 'original_cr_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_original_cr', false);
    }

    public function test_cnc_dashboard_counts_bank_filter_request_navigation_original_cr_and_bank_transmittal(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        // 1. Financing vehicle with NO OR and NO CR yet (linked to RFP) -> Pending OR Financing = 1, Pending CR Financing = 1
        [$finNoDocs, $rfpNoDocs] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-FIN-NODOCS', 'transmittal_type' => 'Financing', 'outstanding_balance' => 300000,
            'financing_company' => 'BDO', 'has_physical_plate' => false,
        ], uploadOr: false, uploadCr: false);

        // 2. Financing vehicle with OR + CR uploaded (NO physical plate), Original CR confirmed, NOT yet transmitted -> Completed Registration = 1, Original CR = 1, Bank Pending = 1, Pending CR Financing = 1
        [$finOrigCrPending, $rfpOrigCrPending] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-FIN-ORIGCR-PEND', 'transmittal_type' => 'Financing', 'outstanding_balance' => 450000,
            'financing_company' => 'BPI', 'has_physical_plate' => false,
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
        ], uploadOr: true, uploadCr: true);

        // 3. Financing vehicle with OR + CR uploaded, Original CR confirmed AND Bank Transmittal confirmed -> Completed Registration = 2, Original CR = 2, Bank Completed = 1, Pending CR Financing = 0 for this unit
        [$finCompleted, $rfpCompleted] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-FIN-DONE', 'transmittal_type' => 'Financing', 'outstanding_balance' => 500000,
            'financing_company' => 'BDO', 'has_physical_plate' => false,
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'bank_transmittal_completed_at' => now(), 'bank_transmittal_completed_by' => $cnc->id,
        ], uploadOr: true, uploadCr: true);

        // 4. Cash vehicle with NO OR/CR -> must NOT be counted in Pending OR Financing or Pending CR Financing
        [$cashNoDocs] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-CASH-NODOCS', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'financing_company' => null, 'has_physical_plate' => false,
        ], uploadOr: false, uploadCr: false);

        // Verify Dashboard cards & counts for CNC
        $dashboard = $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalUnits', 4)
            ->assertViewHas('completedRegistrationCount', 2)
            ->assertViewHas('originalCrAvailableCount', 2)
            ->assertViewHas('pendingOrFinancingCount', 1)
            ->assertViewHas('pendingCrFinancingCount', 2)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 1)
            ->assertSee('Completed Registration')
            ->assertSee('Original CR Available')
            ->assertDontSee('Original CR Copy Available')
            ->assertSee('Pending OR Financing')
            ->assertSee('Pending CR Financing')
            ->assertSee('Bank Transmittal')
            ->assertDontSee('data-original-cr-badge', false)
            ->assertDontSee('Physical Plate')
            ->assertDontSee('Request for Payment')
            ->assertDontSee('Registration Transfers')
            ->assertDontSee('Dealer Transmittal');

        // Dashboard Recent Vehicles links to Vehicle Details.
        $dashXpath = $this->xpath($dashboard);
        $recentRow = $dashXpath->query('//tr[@data-table-row-key="'.$finOrigCrPending->id.'"]')->item(0);
        $this->assertNotNull($recentRow);
        $this->assertSame(route('lto.show', [$finOrigCrPending, 'section' => 'vehicle']).'#section-vehicle', $recentRow->getAttribute('data-row-href'));

        // Verify each CNC dashboard drilldown filter matches its exact records
        $filterExpectations = [
            [['unit_status' => 'completed_registration'], [$finOrigCrPending->id, $finCompleted->id]],
            [['unit_status' => 'original_cr_available'], [$finOrigCrPending->id, $finCompleted->id]],
            [['unit_status' => 'pending_or_financing'], [$finNoDocs->id]],
            [['unit_status' => 'pending_cr_financing'], [$finNoDocs->id, $finOrigCrPending->id]],
            [['transmittal_status' => 'pending_transit'], [$finOrigCrPending->id]],
            [['transmittal_status' => 'transmitted'], [$finCompleted->id]],
        ];
        foreach ($filterExpectations as [$params, $expectedIds]) {
            $resp = $this->get(route('lto.index', ['scope' => 'units', ...$params]))->assertOk();
            $this->assertEqualsCanonicalizing(
                $expectedIds,
                $resp->viewData('rows')->getCollection()->pluck('record.id')->all(),
                'Filter mismatch for '.json_encode($params)
            );
        }

        // CNC vehicle records show read-only documents and link to Vehicle Details.
        $ltoBdo = $this->get(route('lto.index', ['bank' => 'BDO']))->assertOk()
            ->assertSee('CNC-FIN-NODOCS')->assertSee('CNC-FIN-DONE')
            ->assertDontSee('CNC-FIN-ORIGCR-PEND')->assertDontSee('CNC-CASH-NODOCS')
            ->assertDontSee('data-confirm-bank-transmittal', false)
            ->assertDontSee('data-undo-bank-transmittal', false);
        $ltoXpath = $this->xpath($ltoBdo);
        $this->assertSame(1, $ltoXpath->query('//select[@name="bank"]')->length);
        $this->assertSame(1, $ltoXpath->query('//th[@data-vehicle-documents and normalize-space(.)="Documents"]')->length);
        $documents = '//tr[@data-record-id="'.$finCompleted->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame('OR CR Copy CR Original', $ltoXpath->evaluate('normalize-space('.$documents.')'));
        $this->assertSame(0, $ltoXpath->query($documents.'//input[@data-physical-plate]')->length);
        $this->assertSame(1, $ltoXpath->query($documents.'//button[@data-document-notice and @data-document-available="true" and normalize-space(.)="CR Original"]//input[@type="checkbox" and @data-original-cr and @checked]')->length);
        $viewRow = $ltoXpath->query('//tr[@id="lto-vehicle-row-'.$finCompleted->id.'"]')->item(0);
        $this->assertNotNull($viewRow);
        $this->assertSame(route('lto.show', [$finCompleted, 'section' => 'vehicle']).'#section-vehicle', $viewRow->getAttribute('data-row-href'));

        // LTO show page for CNC also must NOT display the Bank Transmittal confirm button.
        $this->get(route('lto.show', $finOrigCrPending))->assertOk()
            ->assertDontSee('data-confirm-bank-transmittal', false)
            ->assertDontSee('data-undo-bank-transmittal', false);

        // CNC vehicle search results also open Vehicle Details.
        $this->getJson(route('lto.search', ['search' => 'CNC-FIN-ORIGCR-PEND']))->assertOk()
            ->assertJsonPath('vehicles.0.url', route('lto.show', $finOrigCrPending));

        // Verify CNC cannot confirm Bank Transmittal on vehicle without Original CR
        $this->patchJson(route('lto.bank-transmittal.update', $finNoDocs), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        // Default All Transmittal view shows both pending and completed Bank Transmittals
        $this->get(route('customer-transmittals.index'))->assertOk()
            ->assertSee('CNC-FIN-ORIGCR-PEND')
            ->assertSee('CNC-FIN-DONE');

        // Before LTO transmits the Original CR to CNC, Confirm button is NOT shown and Transmitted Documents shows '-'
        $bankPendingBeforeTransmit = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk()
            ->assertSee('CNC-FIN-ORIGCR-PEND')
            ->assertDontSee('CNC-FIN-DONE')
            ->assertDontSee('data-confirm-bank-transmittal', false)
            ->assertDontSee('data-bank-transmittal-unit-box', false)
            ->assertDontSee('data-original-cr-badge', false);
        $beforeXpath = $this->xpath($bankPendingBeforeTransmit);
        $this->assertSame(1, $beforeXpath->query('//select[@name="bank"]')->length);
        $this->assertSame(1, $beforeXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);
        $beforeDocs = '//tr[@data-record-id="'.$finOrigCrPending->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame(1, $beforeXpath->query($beforeDocs.'//*[@data-no-transmitted-documents]')->length);
        $this->assertSame(0, $beforeXpath->query($beforeDocs.'//*[contains(@class,"unified-document-link")]')->length);

        // Once LTO transmits a signed CNC (Financing) transmittal for $finOrigCrPending, Confirm icon appears beside View icon and Transmitted Documents shows ONLY CR Original
        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncTransmittal = $workflow->create($staff, [$finOrigCrPending->id], CustomerTransmittal::TYPE_FINANCING);
        // Still pending signed scan -> Confirm button and CR Original must NOT appear yet
        $bankPendingUnsigned = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk()
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $this->assertSame(1, $this->xpath($bankPendingUnsigned)->query($beforeDocs.'//*[@data-no-transmitted-documents]')->length);

        $workflow->upload($cncTransmittal, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 signed cnc'));

        $bankPending = $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk()
            ->assertSee('CNC-FIN-ORIGCR-PEND')
            ->assertDontSee('CNC-FIN-DONE')
            ->assertSee('data-confirm-bank-transmittal', false)
            ->assertDontSee('data-original-cr-badge', false);
        $bankXpath = $this->xpath($bankPending);
        $this->assertSame(1, $bankXpath->query('//select[@name="bank"]')->length);
        $this->assertSame(1, $bankXpath->query('//tr[@data-record-id="'.$finOrigCrPending->id.'"]//div[contains(@class,"unified-row-actions")]/a[contains(@class,"unified-icon-action")]/following-sibling::span[@data-bank-transmittal-control]/button[contains(@class,"unified-icon-action") and @data-confirm-bank-transmittal and not(@hidden)]')->length);
        $this->assertSame(1, $bankXpath->query('//input[@data-bank-transmittal-unit-box and @value="'.$finOrigCrPending->id.'"]')->length);
        $bankDocs = '//tr[@data-record-id="'.$finOrigCrPending->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame('CR Original', $bankXpath->evaluate('normalize-space('.$bankDocs.')'));
        $this->assertSame(1, $bankXpath->query($bankDocs.'//button[@data-document-notice and @data-document-available="true" and normalize-space(.)="CR Original"]//input[@type="checkbox" and @data-original-cr and @checked]')->length);
        $this->assertSame(0, $bankXpath->query($bankDocs.'//*[normalize-space(.)="OR" or normalize-space(.)="CR Copy" or normalize-space(.)="Physical Plate"]')->length);

        $this->get(route('customer-transmittals.index', ['bank' => 'BDO']))->assertOk()
            ->assertDontSee('CNC-FIN-ORIGCR-PEND');

        // CNC confirms Bank Transmittal on $finOrigCrPending -> moves from Pending to Completed, and Pending CR Financing drops from 2 to 1!
        $this->patchJson(route('lto.bank-transmittal.update', $finOrigCrPending), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true)->assertJsonPath('display_status', 'Transmitted');

        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 2)
            ->assertViewHas('pendingCrFinancingCount', 1);

        $bankCompleted = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertSee('CNC-FIN-ORIGCR-PEND')
            ->assertSee('CNC-FIN-DONE')
            ->assertSee('Undo Bank Transmittal')
            ->assertDontSee('data-undo-bank-transmittal', false);
        $completedXpath = $this->xpath($bankCompleted);
        $this->assertSame(2, $completedXpath->query('//span[@data-bank-transmittal-control and @data-completed="true"]/button[@data-confirm-bank-transmittal and @aria-checked="true" and not(@disabled) and not(@hidden)]')->length);
        $this->assertSame(2, $completedXpath->query('//input[@data-bank-transmittal-unit-box]')->length);

        // RFP show page for CNC shows Bank Transmittal confirm/undo without Original CR badge or Physical Plate!
        $this->get(route('rfp.show', $rfpOrigCrPending))->assertOk()
            ->assertDontSee('data-original-cr-badge', false)
            ->assertSee('data-bank-transmittal-panel', false)
            ->assertDontSee('Physical Plate Available');

        // LTO Staff cannot call CNC's Bank Transmittal endpoint
        $this->actingAs($staff)->patchJson(route('lto.bank-transmittal.update', $finOrigCrPending), [
            'completed' => false, 'confirmed' => true,
        ])->assertForbidden();
    }

    public function test_cnc_can_confirm_and_undo_selected_bank_transmittals_as_a_batch(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $vehicle = ['transmittal_type' => 'Financing', 'has_original_cr' => true, 'outstanding_balance' => 300000];
        $first = $this->readyImportedRecord($staff, $vehicle);
        $second = $this->readyImportedRecord($staff, $vehicle);
        $unsigned = $this->readyImportedRecord($staff, $vehicle);
        $ids = [$first->id, $second->id];

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, $ids, CustomerTransmittal::TYPE_FINANCING);
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 2)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);

        $workflow->upload($form, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 signed cnc'));
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 2)
            ->assertViewHas('transmittedCount', 0);
        $ltoCompleted = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))->assertOk();
        $ltoCompletedXpath = $this->xpath($ltoCompleted);
        $this->assertSame(1, $ltoCompletedXpath->query('//button[@data-bank-transmittal-batch-url and @data-bank-transmittal-completed="true"]')->length);
        $this->assertSame(2, $ltoCompletedXpath->query('//input[@data-bank-transmittal-unit-box]')->length);

        $url = route('customer-transmittals.bank-transmittal.batch');
        $payload = ['record_ids' => $ids, 'completed' => true, 'confirmed' => true];
        $this->actingAs($staff)->patchJson($url, $payload)->assertForbidden();
        $this->actingAs($cnc)->patchJson($url, [...$payload, 'record_ids' => [...$ids, $unsigned->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('record_ids');
        $this->assertNull($first->fresh()->bank_transmittal_completed_at);
        $this->assertNull($second->fresh()->bank_transmittal_completed_at);

        $this->patchJson($url, $payload)->assertOk()->assertJsonPath('completed', true);
        foreach ([$first, $second] as $record) {
            $this->assertTrue($record->fresh()->hasBankTransmittalCompleted());
            $this->assertEquals($cnc->id, $record->fresh()->bank_transmittal_completed_by);
        }

        $this->patchJson($url, [...$payload, 'completed' => false])->assertOk()->assertJsonPath('completed', false);
        foreach ([$first, $second] as $record) {
            $this->assertNull($record->fresh()->bank_transmittal_completed_at);
            $this->assertNull($record->fresh()->bank_transmittal_completed_by);
        }

        $this->patchJson(route('lto.bank-transmittal.update', $first), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true);

        $allTransmittalsXpath = $this->xpath($this->get(route('customer-transmittals.index'))->assertOk());
        $confirmedRow = '//tr[@data-record-id="'.$first->id.'"]';
        $this->assertSame(1, $allTransmittalsXpath->query($confirmedRow.'//*[@data-bank-transmittal-control and @data-completed="true"]/button[@data-confirm-bank-transmittal and @aria-checked="true" and not(@disabled)]')->length);
        $this->assertSame(0, $allTransmittalsXpath->query($confirmedRow.'//input[@data-bank-transmittal-unit-box]')->length);
        $this->assertSame(1, $allTransmittalsXpath->query('//input[@data-bank-transmittal-unit-box and @value="'.$second->id.'"]')->length);

        $transmitted = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk();
        $undoXpath = $this->xpath($transmitted);
        $this->assertSame(1, $undoXpath->query('//button[@data-bank-transmittal-batch-url and @data-bank-transmittal-completed="false"]')->length);
        $this->assertSame(1, $undoXpath->query($confirmedRow.'//input[@data-bank-transmittal-unit-box]')->length);

        $this->patchJson(route('lto.bank-transmittal.update', $first), [
            'completed' => false, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', false);
        $pendingXpath = $this->xpath($this->get(route('customer-transmittals.index'))->assertOk());
        $bankButtons = $confirmedRow.'//*[@data-bank-transmittal-control]/button';
        $this->assertSame(1, $pendingXpath->query($bankButtons)->length);
        $this->assertSame(1, $pendingXpath->query($bankButtons.'[@data-confirm-bank-transmittal and @aria-checked="false" and not(@disabled)]')->length);
    }

    public function test_cnc_transmittal_only_transmits_original_cr_and_unlocks_step_2_physical_plate_and_or_cr_after_bank_confirmation(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);

        // Vehicle has OR, CR Copy, Original CR confirmed, but Physical Plate NOT yet confirmed.
        [$record] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-CRONLY-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 320000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'has_physical_plate' => false,
        ], uploadOr: true, uploadCr: true);

        // 0. Vehicle WITHOUT confirmed CR Original Copy cannot proceed to CNC transmittal.
        [$noOrigCrRecord] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-NO-ORIGCR-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 320000,
            'financing_company' => 'BDO',
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ], uploadOr: true, uploadCr: true);
        $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$noOrigCrRecord->id],
            'type' => 'financing',
        ]))->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertSessionHas('error', fn ($msg) => str_contains($msg, 'CR Original'));
        $this->actingAs($staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$noOrigCrRecord->id],
            'type' => 'financing',
        ])->assertUnprocessable()->assertJsonValidationErrors('type');

        // 1. Creation preview for type=financing displays all 4 document columns with OR, CR Photocopy, and Physical Plate = "No" and CR Original Copy = "Yes".
        $createPage = $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id],
            'type' => 'financing',
        ]))->assertOk();
        $createXpath = $this->xpath($createPage);
        $this->assertSame(
            ['#', 'Customer / Branch', 'Vehicle / CS No.', 'Engine No.', 'Chassis No.', 'Plate / MV File No.', 'OR Available', 'CR Original Copy', 'CR Photocopy', 'Physical Plate'],
            array_map(fn ($th) => trim($th->textContent), iterator_to_array($createXpath->query('//article[contains(@class,"transmittal-paper")]//table[@class="transmittal-vehicles"]/thead/tr/th')))
        );
        $this->assertSame(['No', 'Yes', 'No', 'No'], array_map(
            fn ($idx) => $createXpath->evaluate('normalize-space(//article[contains(@class,"transmittal-paper")]//table[@class="transmittal-vehicles"]/tbody/tr[1]/td['.$idx.'])'),
            [7, 8, 9, 10]
        ));

        // Choosing Dealer (type=cash) for this same vehicle with Outstanding Balance displays all 4 document columns with CR Original Copy = "No".
        $dealerCreatePage = $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id],
            'type' => 'cash',
        ]))->assertOk();
        $dealerCreateXpath = $this->xpath($dealerCreatePage);
        $this->assertSame(['Yes', 'No', 'Yes', 'No'], array_map(
            fn ($idx) => $dealerCreateXpath->evaluate('normalize-space(//article[contains(@class,"transmittal-paper")]//table[@class="transmittal-vehicles"]/tbody/tr[1]/td['.$idx.'])'),
            [7, 8, 9, 10]
        ));

        // Checklist helper for financing transmittal sets OR/CR Photocopy/Physical Plate to false; Dealer with balance sets CR Original to false.
        $this->assertSame([
            'received_or' => false,
            'received_cr_photocopy' => false,
            'received_cr' => true,
            'received_plate' => false,
        ], CustomerTransmittal::formChecklist([
            'official_receipt' => true,
            'certificate_of_registration' => true,
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ], CustomerTransmittal::TYPE_FINANCING));
        $this->assertSame([
            'received_or' => true,
            'received_cr_photocopy' => true,
            'received_cr' => false,
            'received_plate' => false,
        ], CustomerTransmittal::formChecklist([
            'official_receipt' => true,
            'certificate_of_registration' => true,
            'has_original_cr' => true,
            'has_physical_plate' => false,
            'outstanding_balance' => 320000,
        ], CustomerTransmittal::TYPE_CASH));

        // 2. Submit CNC Step 1 transmittal and upload signed scan.
        $cncForm = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_FINANCING);
        $this->assertFalse((bool) $record->fresh()->customer_transmittal_includes_plate);

        // Print & PDF views for CNC transmittal display all 10 columns with OR, CR Photocopy, and Physical Plate = "No".
        $printXpath = $this->xpath($this->get(route('customer-transmittals.print', $cncForm))->assertOk());
        $this->assertSame(
            ['#', 'Customer / Branch', 'Vehicle / CS No.', 'Engine No.', 'Chassis No.', 'Plate / MV File No.', 'OR Available', 'CR Original Copy', 'CR Photocopy', 'Physical Plate'],
            array_map(fn ($th) => trim($th->textContent), iterator_to_array($printXpath->query('//table[@class="transmittal-vehicles"]/thead/tr/th')))
        );
        $this->assertSame(['No', 'Yes', 'No', 'No'], array_map(
            fn ($idx) => $printXpath->evaluate('normalize-space(//table[@class="transmittal-vehicles"]/tbody/tr[1]/td['.$idx.'])'),
            [7, 8, 9, 10]
        ));
        $this->get(route('customer-transmittals.export', $cncForm))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Upload signed CNC Step 1 scan.
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-step1.pdf', '%PDF-1.4 cnc step1'));

        // Both CNC (Transmitted Documents) and LTO Forms (Documents) show ONLY CR Original for the CNC transmittal.
        $cncUnitsXpath = $this->xpath($this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk());
        $this->assertSame('CR Original', $cncUnitsXpath->evaluate('normalize-space(//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-documents])'));
        $staffFormsXpath = $this->xpath($this->actingAs($staff)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk());
        $this->assertSame('CR Original', $staffFormsXpath->evaluate('normalize-space(//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-documents])'));

        // 3. Before CNC confirms Bank Transmittal, Step 2 is locked even if LTO tries to prepare it.
        $this->assertFalse($workflow->eligible($record->fresh(), $staff));

        // 4. CNC confirms Bank Transmittal -> CNC is done, vehicle returns to Pending Transmittal (LTO) awaiting Physical Plate.
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true)->assertJsonPath('display_status', 'Transmitted');

        $this->assertSame(LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, $record->fresh()->customerTransmittalStatus($staff));
        $this->assertFalse($record->fresh()->isReadyForPhysicalPlateTransmittal());
        $this->assertFalse($workflow->eligible($record->fresh(), $staff));

        // 5. LTO confirms Physical Plate -> vehicle immediately unlocks for Step 2 (OR, CR Copy, Physical Plate) WITHOUT needing dealer_receipt_saved_at!
        $this->actingAs($staff)->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('ready_for_plate_transmittal', true);

        $this->assertNull($record->fresh()->dealer_receipt_saved_at);
        $this->assertTrue($record->fresh()->isReadyForPhysicalPlateTransmittal());
        $this->assertTrue($workflow->eligible($record->fresh(), $staff));

        // 6. LTO opens Step 2 creation preview -> transmittal-paper includes OR Available, CR Original Copy, CR Photocopy, and Physical Plate (all Yes).
        $step2Create = $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id],
        ]))->assertOk();
        $step2Xpath = $this->xpath($step2Create);
        $this->assertSame(
            ['#', 'Customer / Branch', 'Vehicle / CS No.', 'Engine No.', 'Chassis No.', 'Plate / MV File No.', 'OR Available', 'CR Original Copy', 'CR Photocopy', 'Physical Plate'],
            array_map(fn ($th) => trim($th->textContent), iterator_to_array($step2Xpath->query('//article[contains(@class,"transmittal-paper")]//table[@class="transmittal-vehicles"]/thead/tr/th')))
        );
        $this->assertSame(['Yes', 'No', 'Yes', 'Yes'], array_map(
            fn ($idx) => $step2Xpath->evaluate('normalize-space(//article[contains(@class,"transmittal-paper")]//table[@class="transmittal-vehicles"]/tbody/tr[1]/td['.$idx.'])'),
            [7, 8, 9, 10]
        ));

        // Submit Step 2 form -> CNC cannot undo Bank Transmittal while Step 2 exists.
        $step2Form = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_PHYSICAL_PLATE);
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => false, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        // Upload signed Step 2 scan -> vehicle reaches Completed Transmittal (Transmitted).
        $workflow->upload($step2Form, $staff, UploadedFile::fake()->createWithContent('cnc-step2-plate.pdf', '%PDF-1.4 cnc step2'));
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $this->assertSame('Transmitted', $record->fresh()->customerTransmittalStatus($staff));
        $this->assertSame('Transmitted', $step2Form->fresh()->displayStatus($staff));
    }

    public function test_cnc_sees_completed_transmittal_for_dealer_completed_units_and_only_counts_outstanding_balance_original_cr(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $requestWorkflow = app(LtoRequestWorkflow::class);
        $transmittalWorkflow = app(CustomerTransmittalWorkflow::class);

        // Cash vehicle (outstanding_balance = 0) with Original CR confirmed and Completed Transmittal for LTO & Dealer.
        [$cashCompleted, $cashRfp] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-CASH-COMPLETE-01',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'financing_company' => null,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
        ], uploadOr: true, uploadCr: true);

        $cashForm = $transmittalWorkflow->create($staff, [$cashCompleted->id], CustomerTransmittal::TYPE_CASH);
        $transmittalWorkflow->upload($cashForm, $staff, UploadedFile::fake()->createWithContent('cash-signed.pdf', '%PDF-1.4 cash signed'));
        $cashCompleted->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
            'dealer_receipt_updated_by' => $dealer->id,
        ]);

        // Financing vehicle (outstanding_balance > 0) with Original CR confirmed.
        [$finWithBalance] = $this->vehicleWithRfp($staff, [
            'cs_no' => 'CNC-FIN-BAL-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 250000,
            'financing_company' => 'BDO',
            'has_physical_plate' => false,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
        ], uploadOr: true, uploadCr: true);

        // Confirm LTO and Dealer see Completed Transmittal (Transmitted).
        $freshCash = $cashCompleted->fresh();
        $freshCashRfp = $cashRfp->fresh();
        $this->assertTrue($freshCash->hasCompletedTransmittal());
        $this->assertSame('Transmitted', $requestWorkflow->vehicleDisplayStatus($freshCash, $staff));
        $this->assertSame('Transmitted', $requestWorkflow->vehicleDisplayStatus($freshCash, $dealer));

        // CNC must ALSO see Completed Transmittal (Transmitted), NOT Pending Transmittal (LTO).
        $this->assertSame('Transmitted', $requestWorkflow->vehicleDisplayStatus($freshCash, $cnc));
        $this->assertSame('Transmitted', $requestWorkflow->requestDisplayStatus($freshCashRfp, $cnc));
        $this->actingAs($cnc)->get(route('rfp.show', $freshCashRfp))
            ->assertOk()
            ->assertSee('Completed Transmittal')
            ->assertDontSee('Pending Transmittal (LTO)');

        // Original CR Available must ONLY count vehicles with Outstanding Balance > 0.
        $this->actingAs($cnc)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Original CR Available')
            ->assertDontSee('Original CR Copy Available')
            ->assertViewHas('originalCrAvailableCount', 1);

        $origCrRows = $this->actingAs($cnc)
            ->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'original_cr_available']))
            ->assertOk()
            ->viewData('rows');
        $this->assertEqualsCanonicalizing([$finWithBalance->id], $origCrRows->getCollection()->pluck('record.id')->all());
    }

    private function readyImportedRecord(User $staff, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'CS-'.Str::upper(Str::random(8)),
            'engine_no' => 'ENG-'.Str::random(6), 'chassis_no' => 'CHS-'.Str::random(6),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'created_by' => $staff->id, 'imported_closed_at' => now(), 'imported_closed_by' => $staff->id,
        ], $overrides));

        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $path = 'imported/'.$record->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
                'uploaded_by' => $staff->id,
            ]);
        }

        return $record;
    }

    private function vehicleWithRfp(User $staff, array $overrides, bool $uploadOr, bool $uploadCr): array
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CIVIC',
            'customer' => 'FINANCING CUSTOMER', 'cs_no' => 'CS-'.Str::upper(Str::random(8)),
            'engine_no' => 'ENG-'.Str::random(6), 'chassis_no' => 'CHS-'.Str::random(6),
            'status' => 'Processing', 'yana_status' => 'Processing',
            'has_physical_plate' => false, 'created_by' => $staff->id,
        ], $overrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::upper(Str::random(8)),
            'request_series_code' => 'Hon NCR 11 '.random_int(100, 999).' 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => $record->brand, 'from_region' => $record->region,
            'payment_mode' => 'Check', 'total_amount' => 1000, 'status' => 'Processing',
            'requested_by' => $staff->id, 'requested_date' => now()->toDateString(),
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'amount' => 1000,
            'item_description' => 'Registration fees',
            'has_physical_plate' => (bool) $record->has_physical_plate,
            'has_original_cr' => (bool) $record->has_original_cr,
        ]);

        $types = [];
        if ($uploadOr) {
            $types[] = VehicleRegistrationDocument::OFFICIAL_RECEIPT;
        }
        if ($uploadCr) {
            $types[] = VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION;
        }
        foreach ($types as $type) {
            $path = 'rfp/'.$rfp->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
                'uploaded_by' => $staff->id,
            ]);
        }

        return [$record, $rfp, $item];
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
