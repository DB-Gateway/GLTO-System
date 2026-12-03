<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\RequestTimelineService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('registration_documents');
    }

    public function test_all_user_roles_can_access_the_processing_timeline_tab(): void
    {
        $roles = [
            User::ROLE_IT_ADMIN,
            User::ROLE_LTO_SUPERVISOR,
            User::ROLE_LTO_STAFF,
            User::ROLE_DEALERS,
        ];

        foreach ($roles as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'status' => 'active',
                'region' => 'NCR',
                'branch' => 'NCR Department',
                'brand' => 'MITSUBISHI',
            ]);

            $response = $this->actingAs($user)->followingRedirects()->get(route('rfp.index', ['tab' => 'timeline']));
            $response->assertOk();
            $response->assertSee('Processing Timeline');
            $response->assertSee('Processing &amp; Processed Requests', false);
            $response->assertSee('timelineRequestsTable');
            $response->assertSee('Request batch');
            $response->assertSee('Expand a batch to view its complete processing history.');
        }
    }

    public function test_regional_users_are_restricted_to_their_specific_area_processing_requests(): void
    {
        $staffNcr = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $staffSouthLuzon = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'SOUTH LUZON',
            'status' => 'active',
        ]);

        // Create an NCR processing request
        $rfpNcr = $this->createRequest([
            'from_region' => 'NCR',
            'request_series_code' => 'Mit NCR 10 001 26',
            'status' => 'Processing',
        ]);

        // Create a South Luzon processed request
        $rfpSouthLuzon = $this->createRequest([
            'from_region' => 'SOUTH LUZON',
            'request_series_code' => 'Mit SLZ 10 002 26',
            'status' => 'Finished',
        ]);

        // NCR Staff visits timeline: only NCR request should be visible
        $responseNcr = $this->actingAs($staffNcr)->followingRedirects()->get(route('rfp.index', ['tab' => 'timeline']));
        $responseNcr->assertOk();
        $responseNcr->assertSee('Mit NCR 10 001 26');
        $responseNcr->assertDontSee('Mit SLZ 10 002 26');
        $responseNcr->assertSee('🔒 Area: NCR');

        // NCR Staff cannot bypass restriction by query parameter
        $responseForged = $this->actingAs($staffNcr)->followingRedirects()->get(route('rfp.index', [
            'tab' => 'timeline',
            'timeline_area' => 'SOUTH LUZON',
        ]));
        $responseForged->assertOk();
        $responseForged->assertSee('Mit NCR 10 001 26');
        $responseForged->assertDontSee('Mit SLZ 10 002 26');

        // South Luzon Staff visits timeline: only South Luzon request should be visible
        $responseSlz = $this->actingAs($staffSouthLuzon)->followingRedirects()->get(route('rfp.index', ['tab' => 'timeline']));
        $responseSlz->assertOk();
        $responseSlz->assertSee('Mit SLZ 10 002 26');
        $responseSlz->assertDontSee('Mit NCR 10 001 26');
        $responseSlz->assertSee('🔒 Area: SOUTH LUZON');
    }

    public function test_it_admin_and_gm_can_switch_areas_or_view_all(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'region' => null,
            'status' => 'active',
        ]);

        $this->createRequest([
            'from_region' => 'NCR',
            'request_series_code' => 'Mit NCR 10 001 26',
            'status' => 'Processing',
        ]);

        $this->createRequest([
            'from_region' => 'CEBU',
            'request_series_code' => 'Mit CEB 10 002 26',
            'status' => 'Finished',
        ]);

        // Default: Admin sees both
        $response = $this->actingAs($admin)->followingRedirects()->get(route('rfp.index', ['tab' => 'timeline']));
        $response->assertOk();
        $response->assertSee('Mit NCR 10 001 26');
        $response->assertSee('Mit CEB 10 002 26');

        // Filter to Cebu only
        $responseCebu = $this->actingAs($admin)->followingRedirects()->get(route('rfp.index', [
            'tab' => 'timeline',
            'timeline_area' => 'CEBU',
        ]));
        $responseCebu->assertOk();
        $cebuSeries = $responseCebu->viewData('timelineRequests')->pluck('request_series_code')->all();
        $this->assertContains('Mit CEB 10 002 26', $cebuSeries);
        $this->assertNotContains('Mit NCR 10 001 26', $cebuSeries);
    }

    public function test_timeline_steps_have_date_and_time_on_each_completed_step(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'name' => 'Jane Staff',
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'name' => 'John Supervisor',
            'region' => 'NCR',
            'status' => 'active',
        ]);

        // Create finished request with all lifecycle timestamps
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-9999',
            'request_series_code' => 'Mit NCR 10 999 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'payment_mode' => 'Petty Cash',
            'check_pay_to' => 'LTO NCR Cashier',
            'total_amount' => 800.00,
            'status' => 'Finished',
            'requested_by' => $user->id,
            'requested_date' => Carbon::parse('2026-10-15'),
            'approved_by' => $supervisor->id,
            'approved_date' => Carbon::parse('2026-10-15'),
            'closed_by' => $supervisor->id,
            'closed_at' => Carbon::parse('2026-10-16 14:30:00'),
            'finished_by' => $supervisor->id,
            'finished_at' => Carbon::parse('2026-10-16 15:45:00'),
            'created_at' => Carbon::parse('2026-10-15 08:30:00'),
        ]);

        $item = $rfp->items()->create([
            'item_description' => 'Vehicle Registration',
            'amount' => 800.00,
            'registration_verified_by' => $supervisor->id,
            'registration_verified_at' => Carbon::parse('2026-10-16 14:15:00'),
            'has_physical_plate' => true,
            'unit_snapshot' => [
                'cs_no' => 'CS-TIMELINE-123',
                'brand' => 'MITSUBISHI',
                'model' => 'Xpander',
                'customer' => 'Test Customer',
            ],
        ]);

        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'test/or.pdf',
            'original_name' => 'official-receipt.pdf',
            'mime_type' => 'application/pdf',
            'size' => 12345,
            'uploaded_by' => $user->id,
            'created_at' => Carbon::parse('2026-10-16 11:20:00'),
        ]);

        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => 'registration_documents',
            'path' => 'test/cr.pdf',
            'original_name' => 'certificate-of-registration.pdf',
            'mime_type' => 'application/pdf',
            'size' => 23456,
            'uploaded_by' => $user->id,
            'created_at' => Carbon::parse('2026-10-16 11:25:00'),
        ]);

        $response = $this->actingAs($user)->followingRedirects()->get(route('rfp.index', [
            'tab' => 'timeline',
            'selected_rfp' => $rfp->id,
        ]));

        $response->assertOk();
        $response->assertSee('Mit NCR 10 999 26');
        $response->assertSee('RFP-2026-10-9999');

        // Check that each step is rendered with step number and title (without Payment Approval and LTO Supervisor Verification)
        $response->assertSee('Step 1: Request Created (RFP Submitted)');
        $response->assertDontSee('Payment Approval');
        $response->assertSee('Step 2: Physical Plate, OR &amp; CR Availability', false);
        $response->assertDontSee('LTO Supervisor Verification');
        $response->assertSee('Step 3: Request Closed &amp; Final Sign-off', false);
        $response->assertSee('CLOSED');

        // Check that dates and times are present on the steps
        $response->assertSee('Oct 15, 2026'); // Request submission date
        $response->assertSee('official-receipt.pdf');
        $response->assertSee('certificate-of-registration.pdf');
        $response->assertSee('Jane Staff');
        $response->assertSee('John Supervisor');
    }

    public function test_dealer_can_view_all_branches_in_their_area_on_timeline(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'region' => 'NCR',
            'branch' => 'Mitsubishi Greenhills',
            'brand' => 'MITSUBISHI',
            'status' => 'active',
        ]);

        // Request with Greenhills vehicle
        $recordGreenhills = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'Mitsubishi Greenhills',
            'region' => 'NCR',
            'cs_no' => 'CS-GH-1',
            'customer' => 'Customer GH',
            'model' => 'Montero',
            'status' => 'Under Registration',
        ]);

        $rfpGh = PaymentRequest::create([
            'rfp_number' => 'RFP-GH-001',
            'request_series_code' => 'Mit NCR 10 001 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800,
            'status' => 'Processing',
        ]);

        $rfpGh->items()->create([
            'lto_record_id' => $recordGreenhills->id,
            'item_description' => 'Montero GH',
            'amount' => 800,
            'unit_snapshot' => ['branch' => 'Mitsubishi Greenhills', 'cs_no' => 'CS-GH-1'],
        ]);

        // Request with Fairview vehicle (different dealership branch)
        $recordFairview = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'Mitsubishi Fairview',
            'region' => 'NCR',
            'cs_no' => 'CS-FV-1',
            'customer' => 'Customer FV',
            'model' => 'Mirage',
            'status' => 'Under Registration',
        ]);

        $rfpFv = PaymentRequest::create([
            'rfp_number' => 'RFP-FV-002',
            'request_series_code' => 'Mit NCR 10 002 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800,
            'status' => 'Processing',
        ]);

        $rfpFv->items()->create([
            'lto_record_id' => $recordFairview->id,
            'item_description' => 'Mirage FV',
            'amount' => 800,
            'unit_snapshot' => ['branch' => 'Mitsubishi Fairview', 'cs_no' => 'CS-FV-1'],
        ]);

        $response = $this->actingAs($dealer)->followingRedirects()->get(route('rfp.index', ['tab' => 'timeline']));
        $response->assertOk();
        $response->assertSee('RFP-GH-001');
        $response->assertSee('RFP-FV-002');
    }

    public function test_registration_documents_view_renders_step_by_step_guide_in_grid_column(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $rfp = $this->createRequest([
            'from_region' => 'NCR',
            'request_series_code' => 'Mit NCR 10 088 26',
            'status' => 'Processing',
        ]);

        $response = $this->actingAs($staff)->get(route('rfp.show', $rfp));
        $response->assertOk();
        $response->assertSee('rfp-registration-grid-container');
        $response->assertSee('rfp-registration-timeline-column');
        $response->assertSee('STEP-BY-STEP GUIDE');
        $response->assertSee('Processing Lifecycle');
        $response->assertSee('Request Created (RFP Submitted)');
        $response->assertSee('Physical Plate, OR &amp; CR Availability', false);
    }

    public function test_sidebar_has_combined_table_and_processing_timeline_tabs(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $response = $this->actingAs($staff)->get(route('dashboard'))->assertOk();
        $xpath = $this->xpath($response->getContent());

        $combinedLinks = $xpath->query('//aside//nav//a[@href="'.route('lto.index').'"]');
        $this->assertSame(1, $combinedLinks->length);
        $this->assertStringContainsString('Vehicle Records', $combinedLinks->item(0)->textContent);
        $this->assertSame(0, $xpath->query('//aside//nav//a[@href="'.route('rfp.queue').'"]')->length);
        $this->assertSame(0, $xpath->query('//aside//nav//a[@href="'.route('rfp.index').'"]')->length);

        $timelineLinks = $xpath->query('//aside//nav//a[@href="'.route('rfp.timeline').'"]');
        $this->assertSame(1, $timelineLinks->length);
        $this->assertStringContainsString('Processing Timeline', $timelineLinks->item(0)->textContent);
    }

    public function test_visiting_processing_timeline_activates_timeline_tab_in_sidebar(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $response = $this->actingAs($staff)->get(route('rfp.timeline'))->assertOk();
        $response->assertSee('Processing Timeline');
        $response->assertSee('Processing &amp; Processed Requests', false);

        $xpath = $this->xpath($response->getContent());
        $currentLinks = $xpath->query('//aside//nav//a[@aria-current="page"]');
        $this->assertSame(1, $currentLinks->length);
        $this->assertSame(route('rfp.timeline'), $currentLinks->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Processing Timeline', $currentLinks->item(0)->textContent);
    }

    public function test_visiting_request_queue_alias_activates_combined_table_tab_in_sidebar(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $response = $this->actingAs($staff)->followingRedirects()->get(route('rfp.queue'))->assertOk();
        $response->assertSee('Vehicles and Payment Requests');

        $xpath = $this->xpath($response->getContent());
        $currentLinks = $xpath->query('//aside//nav//a[@aria-current="page"]');
        $this->assertSame(1, $currentLinks->length);
        $this->assertSame(route('lto.index'), $currentLinks->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Vehicle Records', $currentLinks->item(0)->textContent);
    }

    public function test_short_payment_inserted_at_the_exact_step_requested_in_registration_timeline(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'name' => 'LTO Encoder',
            'status' => 'active',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'name' => 'LTO Reviewer',
            'status' => 'active',
        ]);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-10-10',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY',
            'status' => 'Processing',
            'requested_by' => $staff->id,
            'approved_by' => $supervisor->id,
            'approved_date' => '2026-10-11',
            'request_series_code' => 'HON-NCR-10-201-26',
            'rfp_number' => 'RFP-202610-0201',
            'created_at' => Carbon::parse('2026-10-10 08:00:00'),
            'updated_at' => Carbon::parse('2026-10-11 09:00:00'),
        ]);

        $item = $regRfp->items()->create([
            'item_description' => 'CITY 1.5',
            'amount' => 800.00,
            'unit_snapshot' => ['cs_no' => 'CS-SP-TIMELINE-1', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Customer A'],
        ]);

        // Add OR & CR documents uploaded on 2026-10-12
        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'test/or.pdf',
            'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
            'created_at' => Carbon::parse('2026-10-12 10:00:00'),
        ]);
        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => 'registration_documents',
            'path' => 'test/cr.pdf',
            'original_name' => 'cr.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
            'created_at' => Carbon::parse('2026-10-12 10:05:00'),
        ]);

        // Create short payment requested AFTER docs upload (2026-10-13)
        $spRfp = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-10-13',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 1500.00,
            'amount_in_words' => 'ONE THOUSAND FIVE HUNDRED PESOS ONLY',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $staff->id,
            'request_series_code' => 'HON-NCR-10-SP1-26',
            'rfp_number' => 'RFP-202610-0SP1',
            'source_rfp_id' => $regRfp->id,
            'created_at' => Carbon::parse('2026-10-13 14:00:00'),
        ]);

        $timelineService = app(RequestTimelineService::class);
        $steps = $timelineService->getTimelineSteps($regRfp->fresh());
        $stepMap = collect($steps)->keyBy('step_number')->all();

        // The final closure and sign-off share one step; short payment is nested inside Step 2.
        $this->assertCount(3, $steps);
        $this->assertSame('Request Created (RFP Submitted)', $stepMap['1']['title']);
        $this->assertSame('Physical Plate, OR & CR Availability', $stepMap['2']['title']);
        $this->assertSame('Request Closed & Final Sign-off', $stepMap['3']['title']);

        // Check nested short payments dropdown sub-steps
        $this->assertNotEmpty($stepMap['2']['short_payments']);
        $spSteps = $stepMap['2']['short_payments'][0]['steps'];
        $this->assertSame('2.1', $spSteps[0]['step_number']);
        $this->assertSame('Short Payment Request', $spSteps[0]['title']);
        $this->assertSame('completed', $spSteps[0]['status']);
        $this->assertSame('2.2', $spSteps[1]['step_number']);
        $this->assertSame('Short Payment Accomplished', $spSteps[1]['title']);
        $this->assertSame('current', $spSteps[1]['status']);

        // Staff marks short payment as Paid: short payment step completes without supervisor closure
        $spRfp->update([
            'status' => 'Paid',
            'updated_at' => Carbon::parse('2026-10-14 11:00:00'),
        ]);

        $updatedSteps = $timelineService->getTimelineSteps($regRfp->fresh());
        $updatedStepMap = collect($updatedSteps)->keyBy('step_number')->all();
        $this->assertCount(3, $updatedSteps);
        $updatedSpSteps = $updatedStepMap['2']['short_payments'][0]['steps'];
        $this->assertSame('completed', $updatedSpSteps[1]['status']);
        $this->assertSame('Accomplished by Staff', $updatedSpSteps[1]['role_label']);
    }

    public function test_short_payment_rfp_flow_has_no_supervisor_close_or_settle_step(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'name' => 'LTO Staffer',
            'status' => 'active',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'name' => 'LTO Approver',
            'status' => 'active',
        ]);

        $spRfp = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-10-15',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 2000.00,
            'amount_in_words' => 'TWO THOUSAND PESOS ONLY',
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'approved_by' => $supervisor->id,
            'approved_date' => '2026-10-15',
            'request_series_code' => 'HON-NCR-10-SP2-26',
            'rfp_number' => 'RFP-202610-0SP2',
            'created_at' => Carbon::parse('2026-10-15 09:00:00'),
        ]);

        $timelineService = app(RequestTimelineService::class);
        $steps = $timelineService->getTimelineSteps($spRfp);
        $stepMap = collect($steps)->keyBy('step_number')->all();

        // Exactly 3 steps: 1: Created, 2: Supervisor Approval, 3: Short Payment Accomplished
        $this->assertCount(3, $steps);
        $this->assertSame('Request Created (RFP Submitted)', $stepMap['1']['title']);
        $this->assertSame('LTO Supervisor Approval', $stepMap['2']['title']);
        $this->assertSame('completed', $stepMap['2']['status']);
        $this->assertSame('Short Payment Accomplished', $stepMap['3']['title']);
        $this->assertSame('current', $stepMap['3']['status']);
        $this->assertArrayNotHasKey('4', $stepMap);

        // When staff marks as Paid
        $spRfp->update([
            'status' => 'Paid',
            'updated_at' => Carbon::parse('2026-10-16 10:00:00'),
        ]);

        $paidSteps = $timelineService->getTimelineSteps($spRfp->fresh());
        $paidStepMap = collect($paidSteps)->keyBy('step_number')->all();
        $this->assertCount(3, $paidSteps);
        $this->assertSame('completed', $paidStepMap['3']['status']);
        $this->assertSame('Accomplished by Staff', $paidStepMap['3']['role_label']);
    }

    public function test_vehicle_processing_lifecycle_guide_inserts_short_payment_at_requested_step_and_settles_on_paid(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'name' => 'Encoder',
            'status' => 'active',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'name' => 'Supervisor',
            'status' => 'active',
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'cs_no' => 'CS-V-GUIDE-99',
            'customer' => 'Customer Vehicle Guide',
            'model' => 'Civic',
            'status' => 'Under Registration',
            'created_at' => Carbon::parse('2026-10-01 08:00:00'),
        ]);

        $regRfp = PaymentRequest::create([
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-10-02',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'approved_by' => $supervisor->id,
            'approved_date' => '2026-10-03',
            'request_series_code' => 'HON-NCR-10-V01-26',
            'rfp_number' => 'RFP-202610-0V01',
            'created_at' => Carbon::parse('2026-10-02 09:00:00'),
            'updated_at' => Carbon::parse('2026-10-03 10:00:00'),
        ]);

        $item = $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Civic Registration',
            'amount' => 800.00,
        ]);

        // Upload OR & CR
        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'test/or.pdf',
            'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
            'created_at' => Carbon::parse('2026-10-04 11:00:00'),
        ]);
        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => 'registration_documents',
            'path' => 'test/cr.pdf',
            'original_name' => 'cr.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
            'created_at' => Carbon::parse('2026-10-04 11:05:00'),
        ]);

        // Create short payment requested after docs upload (2026-10-05)
        $spRfp = PaymentRequest::create([
            'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-10-05',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 3000.00,
            'status' => 'Approved',
            'requested_by' => $staff->id,
            'approved_by' => $supervisor->id,
            'approved_date' => '2026-10-05',
            'request_series_code' => 'HON-NCR-10-VSP-26',
            'rfp_number' => 'RFP-202610-0VSP',
            'source_rfp_id' => $regRfp->id,
            'created_at' => Carbon::parse('2026-10-05 14:00:00'),
        ]);
        $spRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Short payment for Civic',
            'amount' => 3000.00,
        ]);
        $record->update([
            'short_payment_amount' => 3000.00,
            'short_payment_status' => 'Approved',
        ]);

        $timelineService = app(RequestTimelineService::class);
        $vSteps = $timelineService->getVehicleTimelineSteps($record->fresh());
        $vStepMap = collect($vSteps)->keyBy('step_number')->all();

        // The combined availability check is step 2 for both request and vehicle timelines.
        $this->assertCount(4, $vSteps);
        $this->assertSame('Vehicle Encoded / Imported', $vStepMap['1']['title']);
        $this->assertSame('Physical Plate, OR & CR Availability', $vStepMap['2']['title']);
        $this->assertSame('Request Created (RFP Submitted)', $vStepMap['3']['title']);
        $this->assertSame('Registration Closed', $vStepMap['4']['title']);

        // Short payments remain nested under the combined availability step.
        $this->assertNotEmpty($vStepMap['2']['short_payments']);
        $vSpSteps = $vStepMap['2']['short_payments'][0]['steps'];
        $this->assertSame('2.1', $vSpSteps[0]['step_number']);
        $this->assertSame('Short Payment Request', $vSpSteps[0]['title']);
        $this->assertSame('completed', $vSpSteps[0]['status']);
        $this->assertSame('2.2', $vSpSteps[1]['step_number']);
        $this->assertSame('Short Payment Accomplished', $vSpSteps[1]['title']);
        $this->assertSame('current', $vSpSteps[1]['status']);

        // Mark as Paid
        $spRfp->update(['status' => 'Paid']);
        $record->update(['short_payment_status' => 'Paid']);

        $paidVSteps = $timelineService->getVehicleTimelineSteps($record->fresh());
        $paidVStepMap = collect($paidVSteps)->keyBy('step_number')->all();
        $this->assertCount(4, $paidVSteps);
        $paidVSpSteps = $paidVStepMap['2']['short_payments'][0]['steps'];
        $this->assertSame('completed', $paidVSpSteps[1]['status']);
        $this->assertSame('Accomplished by Staff', $paidVSpSteps[1]['role_label']);
    }

    private function xpath(string $html): \DOMXPath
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

    private function createRequest(array $attributes = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'RFP-'.Str::uuid(),
            'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'Mit NCR 10 001 26',
            'brand' => 'MITSUBISHI',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 800.00,
            'status' => 'Processing',
            'created_at' => now(),
        ], $attributes));

        $rfp->items()->create([
            'item_description' => 'Vehicle Registration',
            'amount' => 800.00,
            'unit_snapshot' => [
                'cs_no' => (string) Str::uuid(),
                'brand' => $rfp->brand,
                'customer' => 'Sample Customer',
                'model' => 'Mirage',
            ],
        ]);

        return $rfp;
    }
}
