<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Support\WorkflowStatusLabel;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TransmittalBadgeLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    private User $staff;

    private User $dealer;

    private User $cnc;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'transmittal_badge_lifecycle_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->cnc = User::factory()->create([
            'role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON,
        ]);
        $this->admin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN, 'status' => 'active',
        ]);
    }

    public function test_dealer_transmittal_badge_and_dashboard_lifecycle_across_roles(): void
    {
        [$record, $rfp] = $this->savedRegistration([
            'cs_no' => 'LIFE-DEALER-01',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
        ]);

        // 1. Saved request complete, no transmittal form yet:
        //    LTO sees Completed Registration (cyan); Dealer/Admin see Pending Transmittal (LTO) (amber).
        //    Dashboard counts Pending Transmittal = 1, Completed Transmittal = 0 for everyone.
        $this->actingAs($this->staff);
        $this->assertDashboardState($record, 'Completed Registration', 'cyan', pendingCount: 1, completedCount: 0);
        $this->assertLtoAndDetailBadges($record, $rfp, 'Completed Registration');

        foreach ([$this->dealer, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (LTO)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (LTO)');
        }

        // 2. LTO prepares unsigned Dealer transmittal -> ALL roles (including LTO) see Pending Transmittal (LTO)
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($this->staff, [$record->id], CustomerTransmittal::TYPE_CASH);
        foreach ([$this->staff, $this->dealer, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (LTO)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (LTO)');
            $this->assertTransmittalShowBadge($form, 'Pending Transmittal (LTO)');
        }

        // 3. LTO uploads signed Dealer transmittal -> ALL roles see Pending Transmittal (Dealer) until Dealer completes receiving
        $workflow->upload($form, $this->staff, $this->scan('dealer-signed.pdf'));
        foreach ([$this->staff, $this->dealer, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (Dealer)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (Dealer)');
            $this->assertTransmittalShowBadge($form, 'Pending Transmittal (Dealer)');
            $this->assertTransmittalIndexBadge($record, 'pending_transit', 'Pending Transmittal (Dealer)');
        }

        // 4. Dealer completes customer receiving -> ALL roles see Completed Transmittal (green) and dashboard flips counts
        $record->dealerReceiptDocuments()->create([
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => $this->disk,
            'path' => 'receipts/dealer-signed-receipt.pdf',
            'original_name' => 'dealer-signed-receipt.pdf',
            'mime_type' => 'application/pdf',
            'size' => 25,
        ]);
        $this->actingAs($this->dealer)->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => true,
            'received_cr' => true,
            'received_plate' => true,
            'receipt_remarks' => 'Released to customer',
        ])->assertRedirect()->assertSessionHasNoErrors();

        foreach ([$this->staff, $this->dealer, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Completed Transmittal', 'green', pendingCount: 0, completedCount: 1);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Completed Transmittal');
            $this->assertTransmittalShowBadge($form, 'Completed Transmittal');
            $this->assertTransmittalIndexBadge($record, 'transmitted', 'Completed Transmittal');
        }
    }

    public function test_cnc_transmittal_badge_and_dashboard_lifecycle_across_roles(): void
    {
        [$record, $rfp] = $this->savedRegistration([
            'cs_no' => 'LIFE-CNC-01',
            'transmittal_type' => 'Financing',
            'financing_company' => 'BDO',
            'outstanding_balance' => 250000,
            'has_physical_plate' => true,
            'has_original_cr' => true,
        ]);

        // 1. Saved request complete, untransmitted:
        //    LTO sees Completed Registration; CNC & Admin see Pending Transmittal (LTO).
        $this->actingAs($this->staff);
        $this->assertDashboardState($record, 'Completed Registration', 'cyan', pendingCount: 1, completedCount: 0);
        $this->assertLtoAndDetailBadges($record, $rfp, 'Completed Registration');

        foreach ([$this->cnc, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (LTO)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (LTO)');
        }

        // 2. LTO prepares unsigned CNC transmittal -> ALL roles see Pending Transmittal (LTO)
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($this->staff, [$record->id], CustomerTransmittal::TYPE_FINANCING);
        foreach ([$this->staff, $this->cnc, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (LTO)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (LTO)');
            $this->assertTransmittalShowBadge($form, 'Pending Transmittal (LTO)');
            $formsPage = $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
            $this->assertSame('Pending Transmittal (LTO)', $this->rowBadge($formsPage, $record->id));
        }

        // 3. LTO uploads signed CNC transmittal -> ALL roles see Pending Transmittal (CNC) until CNC confirms Bank Transmittal
        $workflow->upload($form, $this->staff, $this->scan('cnc-signed.pdf'));
        foreach ([$this->staff, $this->cnc, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Pending Transmittal (CNC)', 'amber', pendingCount: 1, completedCount: 0);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Pending Transmittal (CNC)');
            $this->assertTransmittalShowBadge($form, 'Pending Transmittal (CNC)');
            $this->assertTransmittalIndexBadge($record, 'pending_transit', 'Pending Transmittal (CNC)');
            $formsPage = $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
            $this->assertSame('Pending Transmittal (CNC)', $this->rowBadge($formsPage, $record->id));
        }

        // 4. CNC confirms Bank Transmittal -> ALL roles see Completed Transmittal (green) and dashboard flips counts
        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true,
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'Transmitted')->assertJsonPath('display_status_label', 'Completed Transmittal');

        foreach ([$this->staff, $this->cnc, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($record, 'Completed Transmittal', 'green', pendingCount: 0, completedCount: 1);
            $this->assertLtoAndDetailBadges($record, $rfp, 'Completed Transmittal');
            $this->assertTransmittalShowBadge($form, 'Completed Transmittal');
            $this->assertTransmittalIndexBadge($record, 'transmitted', 'Completed Transmittal');
            $formsPage = $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
            $this->assertSame('Completed Transmittal', $this->rowBadge($formsPage, $record->id));
        }
    }

    public function test_partial_registration_shows_pending_transmittal_lto_immediately_and_upgrades_for_lto_when_completed(): void
    {
        [$missingPlate, $rfpPlate] = $this->savedRegistration([
            'cs_no' => 'LIFE-PARTIAL-PLATE',
            'has_physical_plate' => false,
            'has_original_cr' => true,
        ]);
        [$missingCr, $rfpCr] = $this->savedRegistration([
            'cs_no' => 'LIFE-PARTIAL-CR',
            'has_physical_plate' => true,
            'has_original_cr' => false,
        ]);

        // Partially registered vehicles immediately show Pending Transmittal (LTO) for LTO, Dealer, and Admin
        foreach ([$this->staff, $this->dealer, $this->admin] as $user) {
            $this->actingAs($user);
            $this->assertDashboardState($missingPlate, 'Pending Transmittal (LTO)', 'amber', pendingCount: 2, completedCount: 0);
            $this->assertDashboardState($missingCr, 'Pending Transmittal (LTO)', 'amber', pendingCount: 2, completedCount: 0);
            $this->assertLtoAndDetailBadges($missingPlate, $rfpPlate, 'Pending Transmittal (LTO)');
            $this->assertLtoAndDetailBadges($missingCr, $rfpCr, 'Pending Transmittal (LTO)');
        }

        // Confirming Original CR via LTO endpoint upgrades badge to Completed Registration for LTO (still Pending Transmittal (LTO) for Dealer)
        $this->actingAs($this->staff)->patchJson(route('lto.original-cr.update', $missingCr), [
            'has_original_cr' => true,
            'original_cr_confirmed' => true,
        ])->assertOk()
            ->assertJsonPath('display_status', 'REGISTERED')
            ->assertJsonPath('display_status_label', 'Completed Registration')
            ->assertJsonPath('request_statuses.'.$rfpCr->id, 'REGISTERED')
            ->assertJsonPath('request_status_labels.'.$rfpCr->id, 'Completed Registration');

        $this->assertDashboardState($missingCr, 'Completed Registration', 'cyan', pendingCount: 2, completedCount: 0);

        $this->actingAs($this->dealer);
        $this->assertDashboardState($missingCr, 'Pending Transmittal (LTO)', 'amber', pendingCount: 2, completedCount: 0);
    }

    public function test_two_stage_dealer_handoff_tracks_active_turn_between_lto_and_dealer(): void
    {
        [$record, $rfp] = $this->savedRegistration([
            'cs_no' => 'LIFE-2STAGE-01',
            'has_physical_plate' => false,
            'has_original_cr' => true,
        ]);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $requests = app(LtoRequestWorkflow::class);

        // Step 1 signed OR/CR transmittal uploaded -> Dealer's turn for Step 1 receiving
        $step1Form = $workflow->create($this->staff, [$record->id], CustomerTransmittal::TYPE_CASH);
        $workflow->upload($step1Form, $this->staff, $this->scan('step1.pdf'));
        $this->assertSame('Pending Transmittal (Dealer)', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Pending Transmittal (Dealer)', $requests->vehicleDisplayStatus($record->fresh(), $this->dealer));

        // Dealer saves Step 1 OR/CR receipt -> LTO's turn for Physical Plate Step 2
        $record->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_receipt_saved_at' => now(),
        ]);
        $this->assertSame('Pending Transmittal (LTO)', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Pending Transmittal (LTO)', $requests->vehicleDisplayStatus($record->fresh(), $this->dealer));

        // LTO confirms plate via real endpoint & uploads Step 2 signed scan -> Dealer's turn for Plate receiving
        $this->actingAs($this->staff)->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true,
            'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'Pending Transmittal (LTO)');
        $step2Form = $workflow->create($this->staff, [$record->id]);
        $this->assertSame('Pending Transmittal (LTO)', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $workflow->upload($step2Form, $this->staff, $this->scan('step2.pdf'));
        $this->assertSame('Pending Transmittal (Dealer)', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Pending Transmittal (Dealer)', $requests->vehicleDisplayStatus($record->fresh(), $this->dealer));

        // Dealer confirms Plate receiving -> Completed Transmittal
        $record->update(['dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now()]);
        $this->assertSame('Transmitted', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Transmitted', $requests->requestDisplayStatus($rfp->fresh(), $this->dealer));
    }

    public function test_dashboard_counts_aggregate_dealer_and_cnc_completion_accurately(): void
    {
        $workflow = app(CustomerTransmittalWorkflow::class);

        // 1. Saved request, untransmitted -> Pending Transmittal count
        [$untransmitted] = $this->savedRegistration(['cs_no' => 'MIX-UNTRANS-01']);

        // 2. Signed Dealer transmittal, awaiting Dealer customer receiving -> Pending Transmittal count
        [$dealerPending] = $this->savedRegistration(['cs_no' => 'MIX-DEALER-PEND']);
        $dealerPendingForm = $workflow->create($this->staff, [$dealerPending->id], CustomerTransmittal::TYPE_CASH);
        $workflow->upload($dealerPendingForm, $this->staff, $this->scan('mix-dp.pdf'));

        // 3. Signed Dealer transmittal + Dealer receiving complete -> Completed Transmittal count
        [$dealerDone] = $this->savedRegistration([
            'cs_no' => 'MIX-DEALER-DONE',
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $dealerDoneForm = $workflow->create($this->staff, [$dealerDone->id], CustomerTransmittal::TYPE_CASH);
        $workflow->upload($dealerDoneForm, $this->staff, $this->scan('mix-dd.pdf'));

        // 4. Signed CNC transmittal, awaiting CNC Bank Transmittal confirmation -> Pending Transmittal count
        [$cncPending] = $this->savedRegistration([
            'cs_no' => 'MIX-CNC-PEND',
            'transmittal_type' => 'Financing',
            'financing_company' => 'BPI',
            'outstanding_balance' => 300000,
        ]);
        $cncPendingForm = $workflow->create($this->staff, [$cncPending->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncPendingForm, $this->staff, $this->scan('mix-cp.pdf'));

        // 5. Signed CNC transmittal + CNC Bank Transmittal confirmed -> Completed Transmittal count
        [$cncDone] = $this->savedRegistration([
            'cs_no' => 'MIX-CNC-DONE',
            'transmittal_type' => 'Financing',
            'financing_company' => 'BDO',
            'outstanding_balance' => 350000,
            'bank_transmittal_completed_at' => now(),
            'bank_transmittal_completed_by' => $this->cnc->id,
        ]);
        $cncDoneForm = $workflow->create($this->staff, [$cncDone->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncDoneForm, $this->staff, $this->scan('mix-cd.pdf'));

        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 4);

        $pendingIds = $this->get(route('lto.index', ['scope' => 'units', 'transmittal_status' => 'pending_transit']))
            ->assertOk()->viewData('rows')->getCollection()->pluck('record.id')->all();
        $completedIds = $this->get(route('lto.index', ['scope' => 'units', 'transmittal_status' => 'transmitted']))
            ->assertOk()->viewData('rows')->getCollection()->pluck('record.id')->all();

        $this->assertEqualsCanonicalizing([$untransmitted->id], $pendingIds);
        $this->assertEqualsCanonicalizing([$dealerPending->id, $dealerDone->id, $cncPending->id, $cncDone->id], $completedIds);
    }

    private function savedRegistration(array $overrides = []): array
    {
        $hasPlate = $overrides['has_physical_plate'] ?? true;
        $hasOrigCr = $overrides['has_original_cr'] ?? true;
        $complete = $hasPlate && $hasOrigCr;

        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY RS',
            'customer' => 'LIFECYCLE CUSTOMER',
            'cs_no' => 'LIFE-'.Str::upper(Str::random(8)),
            'engine_no' => 'ENG-'.Str::random(6),
            'chassis_no' => 'CHS-'.Str::random(6),
            'status' => $complete ? 'Registered' : 'Processing',
            'yana_status' => $complete ? 'Registered' : 'Processing',
            'has_physical_plate' => $hasPlate,
            'has_original_cr' => $hasOrigCr,
            'original_cr_confirmed_at' => $hasOrigCr ? now() : null,
            'original_cr_confirmed_by' => $hasOrigCr ? $this->staff->id : null,
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'created_by' => $this->staff->id,
        ], $overrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LIFE-'.Str::upper(Str::random(8)),
            'request_series_code' => 'Hon NCR 11 '.random_int(100, 999).' 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => $record->brand,
            'from_region' => $record->region,
            'payment_mode' => 'Check',
            'total_amount' => 1500,
            'status' => $complete ? 'Registered' : 'Processing',
            'requested_by' => $this->staff->id,
            'requested_date' => now()->toDateString(),
        ]);

        $item = $rfp->items()->create([
            'lto_record_id' => $record->id,
            'amount' => 1500,
            'has_physical_plate' => $hasPlate,
            'has_original_cr' => $hasOrigCr,
        ]);

        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $path = 'rfp/'.$rfp->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $item->registrationDocuments()->create([
                'document_type' => $type,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 24,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        return [$record->fresh(), $rfp->fresh()];
    }

    private function scan(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\nSigned transmittal");
    }

    private function assertDashboardState(LtoRecord $record, string $label, string $tone, int $pendingCount, int $completedCount): void
    {
        $response = $this->get(route('dashboard'))->assertOk();

        $xpath = $this->xpath($response);
        $row = $xpath->query('//tr[@data-table-row-key="'.$record->id.'"]')->item(0);
        $this->assertNotNull($row, 'Dashboard row not found for record '.$record->cs_no);
    }

    private function assertLtoAndDetailBadges(LtoRecord $record, PaymentRequest $rfp, string $expectedLabel): void
    {
        $table = $this->get(route('lto.index', ['unit_search' => $record->cs_no]))->assertOk();
        $this->assertSame($expectedLabel, $this->ltoStatusLabel($table, $record->id));

        $vehicleShow = $this->get(route('lto.show', $record))->assertOk();
        $vehicleStatus = trim($this->xpath($vehicleShow)->evaluate('string((//*[@data-vehicle-display-status])[1]/@data-vehicle-display-status)'));
        $this->assertSame($expectedLabel, WorkflowStatusLabel::for($vehicleStatus));

        $rfpShow = $this->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
        $requestStatus = trim($this->xpath($rfpShow)->evaluate('string((//*[@data-request-display-status])[1]/@data-request-display-status)'));
        $this->assertSame($expectedLabel, WorkflowStatusLabel::for($requestStatus));
    }

    private function assertTransmittalShowBadge(CustomerTransmittal $form, string $expectedLabel): void
    {
        $page = $this->followingRedirects()->get(route('customer-transmittals.show', $form))->assertOk();
        $status = $form->fresh()->displayStatus(auth()->user());
        $this->assertSame($expectedLabel, $status === 'Transmitted' ? 'Completed Transmittal' : $status);
    }

    private function assertTransmittalIndexBadge(LtoRecord $record, string $statusFilter, string $expectedLabel): void
    {
        $this->get(route('customer-transmittals.index', ['transmittal_status' => $statusFilter]))->assertOk();
        $status = $record->fresh()->customerTransmittal?->displayStatus(auth()->user());
        $this->assertSame($expectedLabel, $status === 'Transmitted' ? 'Completed Transmittal' : $status);
    }

    private function rowBadge(TestResponse $response, int $recordId): string
    {
        $xpath = $this->xpath($response);
        $transmittalLabel = $xpath->evaluate('string(//tr[@data-record-id="'.$recordId.'"]/@data-transmittal-status-label)');

        return trim($transmittalLabel !== ''
            ? $transmittalLabel
            : $xpath->evaluate('string(//tr[@data-record-id="'.$recordId.'"]/@data-vehicle-display-status)'));
    }

    private function ltoStatusLabel(TestResponse $response, int $recordId): string
    {
        return WorkflowStatusLabel::for(trim($this->xpath($response)->evaluate('string(//tr[@id="lto-vehicle-row-'.$recordId.'"]/@data-vehicle-display-status)')));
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
