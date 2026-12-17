<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class UserUpdatesVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rfp_print_and_export_landscape_render_page_one_portrait_and_schedule_pages_landscape(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'LANDSCAPE CUSTOMER', 'cs_no' => 'CS-LAND-001',
            'engine_no' => 'ENG-LAND-1', 'chassis_no' => 'CHS-LAND-1',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'Processing', 'created_by' => $staff->id,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LAND-REG',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 101 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'requested_date' => '2026-12-09',
            'total_amount' => 5000,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id,
            'lto_record_id' => $record->id,
            'amount' => 5000,
            'unit_snapshot' => [
                'branch' => 'HONDA CARS MAKATI', 'customer' => 'LANDSCAPE CUSTOMER', 'cs_no' => 'CS-LAND-001',
                'engine_no' => 'ENG-LAND-1', 'chassis_no' => 'CHS-LAND-1', 'model' => 'CITY',
            ],
        ]);

        $spRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LAND-SP',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 102 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'requested_date' => '2026-12-09',
            'total_amount' => 800,
            'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id,
            'lto_record_id' => $record->id,
            'short_type' => 'Penalty',
            'item_description' => 'Penalty',
            'amount' => 800,
            'unit_snapshot' => [
                'branch' => 'HONDA CARS MAKATI', 'customer' => 'LANDSCAPE CUSTOMER', 'cs_no' => 'CS-LAND-001',
                'engine_no' => 'ENG-LAND-1', 'chassis_no' => 'CHS-LAND-1', 'model' => 'CITY',
            ],
        ]);

        foreach ([$regRfp, $spRfp] as $rfp) {
            foreach (['rfp.print', 'rfp.export'] as $routeName) {
                $response = $this->actingAs($staff)->get(route($routeName, [$rfp, 'orientation' => 'landscape']))->assertOk();
                $bytes = $response->getContent();
                $this->assertStringStartsWith('%PDF-', $bytes);

                $parsed = (new Parser)->parseContent($bytes);
                $pages = $parsed->getPages();
                $this->assertGreaterThanOrEqual(2, count($pages), "Expected >=2 pages for {$routeName}");

                $page1Box = $pages[0]->getDetails()['MediaBox'] ?? null;
                $page2Box = $pages[1]->getDetails()['MediaBox'] ?? null;
                $this->assertNotNull($page1Box);
                $this->assertNotNull($page2Box);
                // Page 1 must remain Portrait (height > width)
                $this->assertGreaterThan((float) $page1Box[2], (float) $page1Box[3], "Page 1 must be portrait for {$routeName}");
                // Page 2 must be Landscape (width > height)
                $this->assertGreaterThan((float) $page2Box[3], (float) $page2Box[2], "Page 2 must be landscape for {$routeName}");
            }

            // Round-trip metadata parsing still works on the merged landscape PDF
            $tmp = tempnam(sys_get_temp_dir(), 'rfp_land_');
            file_put_contents($tmp, app(RfpPdf::class)->render($rfp, 'landscape'));
            try {
                $parsedPayload = app(RfpPdf::class)->parse($tmp);
                $this->assertSame($rfp->request_series_code, $parsedPayload['source_reference'] ?? null);
            } finally {
                @unlink($tmp);
            }
        }
    }

    public function test_cnc_only_sees_outstanding_vehicles_and_dashboard_shows_outstanding_balance(): void
    {
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $outstanding = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'OUTSTANDING CUSTOMER', 'cs_no' => 'CNC-OUT-1',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'For Request',
            'lto_fee' => 12345.00, 'outstanding_balance' => 450000.00, 'financing_company' => 'BDO',
            'created_by' => $staff->id,
        ]);
        $zeroBalance = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'CASH CUSTOMER', 'cs_no' => 'CNC-CASH-0',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'For Request',
            'total_fee' => 9876.00, 'outstanding_balance' => 0, 'financing_company' => 'CASH',
            'created_by' => $staff->id,
        ]);

        // CNC Dashboard: only outstanding vehicle, Outstanding Balance header & amount (NOT Total Initial Fee)
        $this->actingAs($cnc)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('totalUnits', 1)
            ->assertSee('CNC-OUT-1')
            ->assertDontSee('CNC-CASH-0')
            ->assertSee('Outstanding Balance')
            ->assertSee('450,000.00')
            ->assertDontSee('Total Initial Fee');

        // CNC Vehicle Records tab & Search: only outstanding vehicle
        $this->actingAs($cnc)->get(route('lto.index'))
            ->assertOk()
            ->assertSee('CNC-OUT-1')
            ->assertDontSee('CNC-CASH-0');
        $this->actingAs($cnc)->getJson(route('lto.search', ['search' => 'CNC-']))
            ->assertOk()
            ->assertJsonCount(1, 'vehicles')
            ->assertJsonPath('vehicles.0.title', 'CNC-OUT-1');

        // Non-CNC Dashboard still displays Total Initial Fee
        $this->actingAs($staff)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Total Initial Fee')
            ->assertSee('12,345.00');
    }

    public function test_dashboard_recently_encoded_paginates_all_records_without_hard_eight_limit(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        for ($i = 1; $i <= 15; $i++) {
            LtoRecord::create([
                'brand' => 'HONDA', 'model' => 'CITY', 'customer' => "CUSTOMER {$i}",
                'cs_no' => sprintf('PAG-%03d', $i), 'branch' => 'HONDA CARS MAKATI',
                'region' => 'NCR', 'status' => 'For Request', 'created_by' => $staff->id,
            ]);
        }

        // Default page 1 shows 12 rows (not capped at 8) and includes pagination footer with per_page selector
        $page1 = $this->actingAs($staff)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="dashboardRecentPageSize"', false)
            ->assertSee('name="per_page"', false);
        $this->assertSame(15, $page1->viewData('recentRecords')->total());
        $this->assertSame(12, $page1->viewData('recentRecords')->count());

        // Page 2 shows remaining 3 rows
        $page2 = $this->actingAs($staff)->get(route('dashboard', ['page' => 2]))->assertOk();
        $this->assertSame(3, $page2->viewData('recentRecords')->count());

        // per_page=25 shows all 15 rows on page 1
        $all = $this->actingAs($staff)->get(route('dashboard', ['per_page' => 25]))->assertOk();
        $this->assertSame(15, $all->viewData('recentRecords')->count());
    }

    public function test_transmitted_documents_reworded_to_transmittal_status_for_all_users_and_vehicles_table_auto_widths(): void
    {
        Storage::fake('registration_documents');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA CARS MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        foreach ([$staff, $dealer, $cnc] as $viewer) {
            foreach (['units', 'forms'] as $viewMode) {
                $this->actingAs($viewer)->get(route('customer-transmittals.index', ['view' => $viewMode]))
                    ->assertOk()
                    ->assertSee('Transmittal Status')
                    ->assertDontSee('Transmitted Documents');
            }
        }

        // Check Vehicles in Group of Transmittal has auto-width enabled (group with 2 vehicles)
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'TABLE TEST CUSTOMER', 'cs_no' => 'TBL-001',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'Registered',
            'has_physical_plate' => true, 'has_original_cr' => true, 'created_by' => $staff->id,
        ]);
        $record2 = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'SECOND TEST CUSTOMER', 'cs_no' => 'TBL-002',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'Registered',
            'has_physical_plate' => true, 'has_original_cr' => true, 'created_by' => $staff->id,
        ]);
        $form = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH, 'status' => 'Prepared', 'records_count' => 2,
            'vehicles' => [
                ['id' => $record->id, 'cs_no' => 'TBL-001', 'customer' => 'TABLE TEST CUSTOMER'],
                ['id' => $record2->id, 'cs_no' => 'TBL-002', 'customer' => 'SECOND TEST CUSTOMER'],
            ],
            'prepared_by_name' => $staff->name, 'prepared_by' => $staff->id,
        ]);
        $record->update(['customer_transmittal_id' => $form->id]);
        $record2->update(['customer_transmittal_id' => $form->id]);

        // Embedded transmittal view removes the Vehicles in Group of Transmittal table
        $this->actingAs($staff)->get(route('lto.show', ['record' => $record, 'section' => 'transmittal', 'transmittal_id' => $form->id]))
            ->assertOk()
            ->assertDontSee('data-transmittal-included-vehicles', false);
    }

    public function test_strict_prerequisite_completion_across_lto_dealer_and_cnc_cards(): void
    {
        Storage::fake('registration_documents');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA CARS MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'STRICT FLOW CUSTOMER', 'cs_no' => 'STRICT-001',
            'branch' => 'HONDA CARS MAKATI', 'region' => 'NCR', 'status' => 'Processing',
            'outstanding_balance' => 150000, 'financing_company' => 'BDO',
            'has_physical_plate' => false, 'has_original_cr' => false,
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-STRICT-1', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'request_series_code' => 'HON NCR 12 200 26',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'total_amount' => 5000,
            'status' => 'Processing', 'requested_by' => $staff->id,
        ]);
        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id, 'lto_record_id' => $record->id, 'amount' => 5000,
        ]);
        // Upload OR + CR Copy only (lacks Physical Plate & Original CR)
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id, 'document_type' => $docType,
                'disk' => 'registration_documents', 'path' => "strict/{$docType}.pdf",
                'original_name' => "{$docType}.pdf", 'mime_type' => 'application/pdf', 'size' => 100,
                'uploaded_by' => $staff->id,
            ]);
        }

        // Step A: LTO transmits OR + CR Copy first, while Physical Plate & Original CR are NOT confirmed
        $orCrForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_OR_CR, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'STRICT-001', 'transmitted_documents' => ['or', 'cr_copy']]],
            'document_plan' => ['destination' => 'dealer', 'documents' => ['or', 'cr_copy'], 'step' => 1],
            'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => 'strict/orcr.pdf',
            'original_name' => 'orcr.pdf', 'mime_type' => 'application/pdf', 'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $record->update(['customer_transmittal_id' => $orCrForm->id]);

        // LTO side: BOTH Registration Status AND Transmittals MUST remain Pending!
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('registrationCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);

        // Dealer side: Registration Pending=1, Transmittal from LTO MUST remain Pending=1 (Completed=0!), Customer Transmittals Pending=1 (Completed=0)
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('registrationCompletedCount', 0)
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);

        // CNC side: Registration Pending=1, Transmittal from LTO Pending=1 (Completed=0)
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('registrationCompletedCount', 0)
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 0);

        // Step B: Dealer saves OR+CR receipt, while Physical Plate & Original CR are still missing -> ALL stay Pending!
        $record->update(['dealer_received_or_at' => now(), 'dealer_receipt_saved_at' => now()]);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);

        // Step C: LTO confirms Physical Plate + transmits Plate to Dealer, STILL lacks Original CR -> ALL stay Pending!
        $record->update(['has_physical_plate' => true, 'physical_plate_confirmed_at' => now()]);
        $plateForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'STRICT-001', 'transmitted_documents' => ['physical_plate']]],
            'document_plan' => ['destination' => 'dealer', 'documents' => ['physical_plate'], 'step' => 2],
            'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => 'strict/plate.pdf',
            'original_name' => 'plate.pdf', 'mime_type' => 'application/pdf', 'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $record->update(['physical_plate_transmittal_id' => $plateForm->id]);

        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('registrationCompletedCount', 0)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);

        // Step D: LTO confirms Original CR (all docs confirmed!), NOT yet transmitted -> Card 1 Completed, Card 2 STILL Pending!
        $record->update(['has_original_cr' => true, 'original_cr_confirmed_at' => now()]);
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 0)
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 0)
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 0)
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('ltoTransmittalCompletedCount', 0);

        // Step E: LTO transmits Original CR to CNC (ALL 4 docs confirmed & transmitted!) -> Card 2 Completed for ALL users!
        $origCrForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_ORIGINAL_CR, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'STRICT-001', 'transmitted_documents' => ['original_cr']]],
            'document_plan' => ['destination' => 'cnc', 'documents' => ['original_cr'], 'step' => 3],
            'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => 'strict/origcr.pdf',
            'original_name' => 'origcr.pdf', 'mime_type' => 'application/pdf', 'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $record->update(['original_cr_transmittal_id' => $origCrForm->id]);

        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 1);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', 0)
            ->assertViewHas('ltoTransmittalCompletedCount', 1)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);

        // Step F: Dealer confirms Plate receipt & CNC confirms Bank Transmittal -> Card 3 Completed for BOTH!
        $record->update([
            'dealer_received_plate_at' => now(),
            'dealer_receipt_completed_at' => now(),
            'bank_transmittal_completed_at' => now(),
            'bank_transmittal_completed_by' => $cnc->id,
        ]);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 1);
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('transmittedCount', 1);
    }

    public function test_rfp_buttons_side_by_side_and_transmittals_unified_with_labeled_buttons_and_clean_lifecycle(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'name' => 'Uploader Staff Name']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CIVIC',
            'cs_no' => 'UNIFIED-TX-01', 'customer' => 'UNIFIED CUSTOMER', 'status' => 'Registered',
            'yana_status' => 'Registered', 'outstanding_balance' => 150000, 'transmittal_type' => 'Financing',
            'has_physical_plate' => true, 'has_original_cr' => true, 'original_cr_confirmed_at' => now(),
            'created_by' => $staff->id,
        ]);

        // 1. Registration RFP + Short Payment RFP on same vehicle
        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REG-U1', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'request_series_code' => 'HON NCR 12 200 26',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'total_amount' => 5000,
            'status' => 'Registered', 'requested_by' => $staff->id,
        ]);
        $regItem = PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id, 'lto_record_id' => $record->id, 'amount' => 5000,
        ]);
        VehicleRegistrationDocument::create([
            'payment_request_item_id' => $regItem->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents', 'path' => 'lifecycle/or-file.pdf',
            'original_name' => 'unique-or-upload.pdf', 'mime_type' => 'application/pdf', 'size' => 2048,
            'uploaded_by' => $staff->id,
        ]);
        VehicleRegistrationDocument::create([
            'payment_request_item_id' => $regItem->id,
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => 'registration_documents', 'path' => 'lifecycle/cr-file.pdf',
            'original_name' => 'unique-cr-upload.pdf', 'mime_type' => 'application/pdf', 'size' => 3072,
            'uploaded_by' => $staff->id,
        ]);

        $spRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-SP-U1', 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id, 'from_region' => 'NCR', 'brand' => 'HONDA',
            'request_series_code' => 'HON NCR 12 201 26', 'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR', 'total_amount' => 750, 'status' => 'Processing',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id, 'lto_record_id' => $record->id, 'amount' => 750,
            'short_type' => 'Penalty',
        ]);

        // 2. Three linked document-scoped transmittals on the same vehicle
        $dealerOrCrForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'UNIFIED-TX-01', 'customer' => 'UNIFIED CUSTOMER', 'transmitted_documents' => ['or', 'cr_copy']]],
            'document_plan' => ['destination' => 'dealer', 'documents' => ['or', 'cr_copy'], 'step' => 1],
            'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => 'tx/orcr.pdf',
            'original_name' => 'orcr.pdf', 'mime_type' => 'application/pdf',
            'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $cncOrigCrForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_ORIGINAL_CR, 'status' => 'Pending', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'UNIFIED-TX-01', 'customer' => 'UNIFIED CUSTOMER', 'transmitted_documents' => ['original_cr']]],
            'document_plan' => ['destination' => 'cnc', 'documents' => ['original_cr'], 'step' => 2],
            'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $dealerPlateForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE, 'status' => 'Pending', 'records_count' => 1,
            'vehicles' => [['id' => $record->id, 'cs_no' => 'UNIFIED-TX-01', 'customer' => 'UNIFIED CUSTOMER', 'transmitted_documents' => ['physical_plate']]],
            'document_plan' => ['destination' => 'dealer', 'documents' => ['physical_plate'], 'step' => 3],
            'prepared_by' => $staff->id, 'prepared_by_name' => $staff->name,
        ]);
        $record->update([
            'customer_transmittal_id' => $dealerOrCrForm->id,
            'original_cr_transmittal_id' => $cncOrigCrForm->id,
            'physical_plate_transmittal_id' => $dealerPlateForm->id,
        ]);

        // LTO Staff unified view verification
        $staffHtml = $this->actingAs($staff)
            ->get(route('lto.show', ['record' => $record, 'section' => 'transmittal']))
            ->assertOk()
            ->assertDontSee('unified-show-section-switcher no-print', false)
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($staffHtml);
        $xpath = new \DOMXPath($dom);

        // 0. Vehicle show actions only contain Back and Edit Vehicle (no Open Transmittal or other action buttons)
        $vehicleActionControls = $xpath->query('//section[@id="section-vehicle"]//div[contains(@class,"vehicle-show-actions")]//a | //section[@id="section-vehicle"]//div[contains(@class,"vehicle-show-actions")]//button');
        $vehicleActionTexts = [];
        foreach ($vehicleActionControls as $control) {
            $vehicleActionTexts[] = trim(preg_replace('/\s+/', ' ', $control->textContent));
        }
        $this->assertCount(2, $vehicleActionTexts);
        $this->assertStringContainsString('Back', $vehicleActionTexts[0]);
        $this->assertSame('Edit Vehicle', $vehicleActionTexts[1]);

        // 0b. rfp-registration-message is rendered above Vehicle Information's table-card without clickable action links, and not inside #section-request
        $this->assertSame(0, $xpath->query('//section[@id="section-request"]//div[contains(@class,"rfp-registration-message")]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="section-vehicle"]//div[contains(@class,"rfp-registration-message")][following-sibling::div[contains(@class,"table-card")][.//span[normalize-space(.)="Vehicle Information"]]]')->length);
        $this->assertSame(0, $xpath->query('//div[contains(@class,"rfp-registration-message")]//a')->length);
        $this->assertSame(0, $xpath->query('//aside[@data-processing-lifecycle]//a[@data-transmittal-prepare-link]')->length);

        // 0c. Transmittal section omits the Vehicles in Group of Transmittal table
        $this->assertSame(0, $xpath->query('//section[@id="section-transmittal"]//*[@data-transmittal-included-vehicles]')->length);

        // A. RFP action bar has View RFP Registration & View RFP Short Payment side by side in the same .rfp-actions container
        $rfpActionButtons = $xpath->query('//section[@id="section-request"]//div[contains(@class,"rfp-page-heading")]//div[contains(@class,"rfp-actions")]//button[@data-rfp-document-open]');
        $this->assertSame(2, $rfpActionButtons->length);
        $this->assertSame('View RFP Registration', trim($rfpActionButtons->item(0)->textContent));
        $this->assertSame('View RFP Short Payment', trim($rfpActionButtons->item(1)->textContent));
        $this->assertSame('rfp-document-modal', $rfpActionButtons->item(0)->getAttribute('data-rfp-document-open'));
        $this->assertSame('rfp-document-modal-'.$spRfp->id, $rfpActionButtons->item(1)->getAttribute('data-rfp-document-open'));
        $this->assertSame(1, $xpath->query('//div[@id="rfp-document-modal"]//a[@href="'.route('rfp.export', $regRfp).'"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="rfp-document-modal-'.$spRfp->id.'"]//a[@href="'.route('rfp.export', $spRfp).'"]')->length);

        // B. Transmittals section is unified with 3 distinct labeled buttons inside .rfp-actions, each linked to a real modal
        $txActionButtons = $xpath->query('//section[@id="section-transmittal"]//div[contains(@class,"rfp-page-heading")]//div[contains(@class,"rfp-actions")]//button[@data-transmittal-document-open]');
        $this->assertSame(3, $txActionButtons->length);
        $expectedTx = [
            ['label' => 'View Dealer Form (OR + CR Copy)', 'form' => $dealerOrCrForm, 'modalId' => 'transmittal-document-modal'],
            ['label' => 'View CNC Form (Original CR)', 'form' => $cncOrigCrForm, 'modalId' => 'transmittal-document-modal-'.$cncOrigCrForm->id],
            ['label' => 'View Dealer Form (Physical Plate)', 'form' => $dealerPlateForm, 'modalId' => 'transmittal-document-modal-'.$dealerPlateForm->id],
        ];
        foreach ($expectedTx as $index => $spec) {
            $btn = $txActionButtons->item($index);
            $this->assertSame($spec['label'], trim($btn->textContent));
            $this->assertSame($spec['modalId'], $btn->getAttribute('data-transmittal-document-open'));
            $this->assertSame(1, $xpath->query('//div[@id="'.$spec['modalId'].'"]//article[contains(@class,"transmittal-paper")]')->length);
            $this->assertSame(1, $xpath->query('//div[@id="'.$spec['modalId'].'"]//a[@href="'.route('customer-transmittals.export', $spec['form']).'"]')->length);
            $this->assertSame(1, $xpath->query('//div[@id="'.$spec['modalId'].'"]//a[@href="'.route('customer-transmittals.print', $spec['form']).'"]')->length);
        }
        // All 3 upload/status step cards appear together in #signedTransmittal
        $this->assertSame(3, $xpath->query('//section[@id="section-transmittal"]//section[@data-transmittal-document-step]')->length);

        // C. Processing Lifecycle removes Uploaded Verification Documents, filenames, and uploader names,
        //    while keeping OR/CR/Original CR requirements, Completed badge, and step date/time.
        $lifecycleNodes = $xpath->query('//aside[@data-processing-lifecycle]');
        $this->assertSame(1, $lifecycleNodes->length);
        $lifecycleText = $lifecycleNodes->item(0)->textContent;
        $this->assertStringNotContainsString('Uploaded Verification Documents', $lifecycleText);
        $this->assertStringNotContainsString('unique-or-upload.pdf', $lifecycleText);
        $this->assertStringNotContainsString('unique-cr-upload.pdf', $lifecycleText);
        $this->assertStringNotContainsString('by Uploader Staff Name', $lifecycleText);
        $this->assertSame(0, $xpath->query('//aside[@data-processing-lifecycle]//div[contains(@class,"step-subitems-wrap")]')->length);
        $this->assertStringContainsString('Official Receipt (OR)', $lifecycleText);
        $this->assertStringContainsString('Uploaded', $lifecycleText);
        $this->assertStringContainsString('Certificate of Registration (CR)', $lifecycleText);
        $this->assertStringContainsString('Original CR Copy', $lifecycleText);
        $this->assertStringContainsString('Confirmed', $lifecycleText);
        $this->assertStringContainsString('Completed', $lifecycleText);
        $this->assertGreaterThan(0, $xpath->query('//aside[@data-processing-lifecycle]//div[contains(@class,"step-datetime")]')->length);

        // D. Dealer viewer sees both Dealer transmittals together in one view (no CNC, no switcher)
        $dealerHtml = $this->actingAs($dealer)
            ->get(route('lto.show', ['record' => $record, 'section' => 'transmittal']))
            ->assertOk()
            ->assertDontSee('unified-show-section-switcher no-print', false)
            ->assertSee($dealerOrCrForm->reference())
            ->assertSee($dealerPlateForm->reference())
            ->assertDontSee($cncOrigCrForm->reference())
            ->getContent();
        $dealerDom = new \DOMDocument;
        @$dealerDom->loadHTML($dealerHtml);
        $dealerXpath = new \DOMXPath($dealerDom);
        $this->assertSame(2, $dealerXpath->query('//section[@id="section-transmittal"]//section[@data-transmittal-document-step]')->length);

        // E. Admin sees distinct per-transmittal delete/undo buttons inside .rfp-actions
        $this->actingAs($admin)
            ->get(route('lto.show', ['record' => $record, 'section' => 'transmittal']))
            ->assertOk()
            ->assertDontSee('unified-show-section-switcher no-print', false)
            ->assertSee('Undo Signed Scan ('.$dealerOrCrForm->reference().')')
            ->assertSee('Delete Transmittal ('.$dealerOrCrForm->reference().')')
            ->assertSee('Delete Transmittal ('.$cncOrigCrForm->reference().')')
            ->assertSee('Delete Transmittal ('.$dealerPlateForm->reference().')');
    }
}
