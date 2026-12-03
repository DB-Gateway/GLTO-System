<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RegistrationDocumentText;
use App\Services\RequestActivityLock;
use App\Services\RfpPdf;
use App\Services\RfpSeries;
use App\Services\VehicleRecordDefaults;
use App\Support\VehicleFields;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ElevenUserRequestsVerificationTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'eleven_req_'.Str::lower(Str::random(8));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'status' => 'active',
            'region' => 'NCR',
        ], $overrides));
    }

    private function makeRegisteredVehicle(User $staff, array $overrides = [], bool $withOr = true, bool $withCr = true): LtoRecord
    {
        $record = LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'color' => 'WHITE',
            'cs_no' => 'ER'.Str::upper(Str::random(6)),
            'customer' => 'JUAN DELA CRUZ',
            'engine_no' => 'ENG'.Str::upper(Str::random(6)),
            'chassis_no' => 'CHS'.Str::upper(Str::random(6)),
            'plate_assignment' => 'ABC 1234',
            'mv_file_no' => '1301-0001234',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'created_by' => $staff->id,
        ], $overrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(),
            'brand' => $record->brand,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => $record->region,
            'request_series_code' => 'HON NCR 12 '.random_int(100, 999).' 26',
            'status' => ($withOr && $withCr && $record->has_physical_plate && $record->has_original_cr) ? 'Registered' : 'Processing',
            'requested_by' => $staff->id,
            'closed_at' => ($withOr && $withCr && $record->has_physical_plate && $record->has_original_cr) ? now() : null,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 3500,
            'has_physical_plate' => (bool) $record->has_physical_plate,
            'has_original_cr' => (bool) $record->has_original_cr,
        ]);

        $docs = [];
        if ($withOr) {
            $docs[VehicleRegistrationDocument::OFFICIAL_RECEIPT] = 'or.pdf';
        }
        if ($withCr) {
            $docs[VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] = 'cr.pdf';
        }
        foreach ($docs as $type => $name) {
            $path = "requests/{$rfp->id}/vehicles/{$item->id}/{$name}";
            Storage::disk($this->disk)->put($path, '%PDF-1.4 Test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $type,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => $name,
                'mime_type' => 'application/pdf',
                'size' => 14,
                'uploaded_by' => $staff->id,
            ]);
        }

        return $record->fresh();
    }

    private function signedPdf(string $name = 'signed.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 Signed');
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function sheetRows(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'req11-');
        try {
            file_put_contents($tmp, $bytes);
            $book = IOFactory::load($tmp);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            @unlink($tmp);
        }
    }

    public function test_req1_branding_name_and_wordmark_logo_without_circle(): void
    {
        $login = $this->get(route('login'))->assertOk();
        $login->assertSee('Gateway New Vehicle Registration System')
            ->assertSee('NEW VEHICLE REGISTRATION SYSTEM')
            ->assertSee('images/no-bg-gateway-logo.png')
            ->assertSee('class="brand-wordmark"', false)
            ->assertDontSee('class="brand-orb"', false)
            ->assertDontSee('images/gateway-logo.png')
            ->assertDontSee('GATEWAY LTO SYSTEM');

        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dashboard = $this->actingAs($staff)->get(route('dashboard'))->assertOk();
        $dashboard->assertSee('Gateway New Vehicle Registration System')
            ->assertSee('NEW VEHICLE REGISTRATION SYSTEM')
            ->assertDontSee('Gateway LTO System');

        $this->assertStringContainsString('Gateway New Vehicle Registration System', config('registration-documents.footer_notice'));
    }

    public function test_req2_transfer_undo_button_acts_as_cancel_and_counts_as_cancelled(): void
    {
        $originStaff = $this->makeUser(User::ROLE_LTO_STAFF, ['region' => 'NCR']);
        $originSup = $this->makeUser(User::ROLE_LTO_SUPERVISOR, ['region' => 'NCR']);
        $destSup = $this->makeUser(User::ROLE_LTO_SUPERVISOR, ['region' => 'CEBU']);
        $destStaff = $this->makeUser(User::ROLE_LTO_STAFF, ['region' => 'CEBU']);

        // Case A: Undo awaiting approval transfer -> Cancelled
        $vPending = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'UNDOAWAIT1', 'customer' => 'TEST AWAIT', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU', 'created_by' => $originStaff->id,
        ]);
        $tPending = AreaTransferRequest::create([
            'lto_record_id' => $vPending->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $originStaff->id, 'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);

        // Visible in BOTH embedded #section-transfer AND standalone transfers.show
        $this->actingAs($originStaff)->get(route('lto.show', [$vPending, 'section' => 'transfer', 'transfer_id' => $tPending->id]))
            ->assertOk()
            ->assertSee('data-undo-transfer-button', false)
            ->assertSee('Undo Transfer');
        $this->actingAs($originStaff)->get(route('transfers.show', $tPending))
            ->assertOk()
            ->assertSee('Undo Transfer');

        // Destination supervisor cannot cancel while still awaiting approval
        $this->actingAs($destSup)->post(route('transfers.cancel', $tPending))->assertForbidden();

        // Requester undoes awaiting transfer -> counts as Cancelled
        $this->actingAs($originStaff)->post(route('transfers.cancel', $tPending))->assertSessionHas('success');
        $this->assertSame(AreaTransferRequest::STATUS_CANCELLED, $tPending->fresh()->status);
        $this->assertSame(AreaTransferRequest::STATUS_CANCELLED, $vPending->fresh()->transfer_status);

        // Case B: Undo ACCEPTED (unprocessed, assigned) transfer -> restores vehicle & counts as Cancelled
        $vAccepted = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CIVIC',
            'cs_no' => 'UNDOACCP1', 'customer' => 'TEST ACCEPTED', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU', 'created_by' => $originStaff->id,
        ]);
        $tAccepted = AreaTransferRequest::create([
            'lto_record_id' => $vAccepted->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $originStaff->id, 'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);
        $this->actingAs($destSup)->post(route('transfers.accept', $tAccepted), ['assigned_to' => $destStaff->id])
            ->assertSessionHas('success');
        $this->assertSame('CEBU', $vAccepted->fresh()->region);
        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $tAccepted->fresh()->status);

        // Destination supervisor sees Undo Transfer on embedded #section-transfer
        $this->actingAs($destSup)->get(route('lto.show', [$vAccepted, 'section' => 'transfer', 'transfer_id' => $tAccepted->id]))
            ->assertOk()
            ->assertSee('Undo Transfer');

        // Origin supervisor still gets 404 on plain lto.show (vehicle moved to CEBU),
        // while section=transfer&transfer_id redirects to transfers.show with Undo Transfer visible
        $this->actingAs($originSup)->get(route('lto.show', $vAccepted))->assertNotFound();
        $this->actingAs($originSup)->get(route('lto.show', [$vAccepted, 'section' => 'transfer', 'transfer_id' => $tAccepted->id]))
            ->assertRedirect(route('transfers.show', $tAccepted));
        $this->actingAs($originSup)->get(route('transfers.show', $tAccepted))
            ->assertOk()
            ->assertSee('Undo Transfer');

        $this->actingAs($originSup)->post(route('transfers.cancel', $tAccepted))
            ->assertSessionHas('success');

        $tAccepted->refresh();
        $vAccepted->refresh();
        $this->assertSame(AreaTransferRequest::STATUS_CANCELLED, $tAccepted->status);
        $this->assertNull($tAccepted->assigned_to);
        $this->assertSame('NCR', $vAccepted->region);
        $this->assertSame('HONDA MAKATI', $vAccepted->branch);
        $this->assertSame(AreaTransferRequest::STATUS_CANCELLED, $vAccepted->transfer_status);
        $this->assertNull($vAccepted->transferred_at);

        // Counts as Cancelled on /transfers?status=canceled
        $this->actingAs($originSup)->get(route('transfers.index', ['status' => 'canceled']))
            ->assertOk()
            ->assertSee('UNDOAWAIT1')
            ->assertSee('UNDOACCP1');
    }

    public function test_req3_linked_rfp_fee_summary_is_removed_from_vehicle_show(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $record = $this->makeRegisteredVehicle($staff, ['cs_no' => 'NOFEE001']);

        $this->actingAs($staff)->get(route('lto.show', $record))
            ->assertOk()
            ->assertDontSee('Linked RFP fees')
            ->assertDontSee('data-rfp-fee-summary', false);
    }

    public function test_req4_vehicle_records_row_exposes_request_section_capability_attribute(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dealer = $this->makeUser(User::ROLE_DEALERS, ['branch' => 'HONDA MAKATI']);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);
        $record = $this->makeRegisteredVehicle($staff, ['cs_no' => 'GRPVIEW1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 100000]);

        $this->actingAs($staff)->get(route('lto.index'))
            ->assertOk()
            ->assertSee('data-can-view-request-section="true"', false);

        $this->actingAs($dealer)->get(route('lto.index'))
            ->assertOk()
            ->assertSee('data-can-view-request-section="false"', false);

        $this->actingAs($cnc)->get(route('lto.index'))
            ->assertOk()
            ->assertSee('data-can-view-request-section="false"', false);

        // Navigating to /lto/{id}?section=request focuses #section-request
        $this->actingAs($staff)->get(route('lto.show', ['record' => $record, 'section' => 'request']))
            ->assertOk()
            ->assertSee('data-active-section="request"', false);
    }

    public function test_req5_direct_document_checking_validates_pdf_and_rejects_mismatches(): void
    {
        // Build a minimal real PDF containing selectable registration fields for direct extraction
        $pdfContent = $this->minimalTextPdf([
            'OFFICIAL RECEIPT',
            'RECEIVED FROM: JUAN DELA CRUZ',
            'ADDRESS: 123 RIZAL ST, MAKATI CITY',
            'PLATE NO: ABC 1234',
            'MV FILE NO: 1301-0001234',
        ]);
        $mismatchedPdf = $this->minimalTextPdf([
            'OFFICIAL RECEIPT',
            'RECEIVED FROM: MARIA SANTOS',
            'ADDRESS: 123 RIZAL ST, MAKATI CITY',
            'PLATE NO: ABC 1234',
            'MV FILE NO: 1301-0001234',
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'ocr-direct-');
        file_put_contents($tmp, $pdfContent);

        try {
            $reader = app(RegistrationDocumentText::class);
            $text1 = $reader->extract($tmp, 'application/pdf');
            $this->assertStringContainsString('OFFICIAL RECEIPT', $text1);
            $this->assertStringContainsString('JUAN DELA CRUZ', $text1);
        } finally {
            @unlink($tmp);
        }

        // validation_only=1 checks the file directly on rfp.registration.upload
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $other = $this->makeUser(User::ROLE_LTO_STAFF);
        $record = $this->makeRegisteredVehicle($staff, ['cs_no' => 'LOCKCHK1'], withOr: false, withCr: false);
        $rfp = $record->paymentRequests()->firstOrFail();
        $item = $rfp->items()->firstOrFail();

        $file = UploadedFile::fake()->createWithContent('JUAN DELA CRUZ OR.pdf', $pdfContent);
        $this->actingAs($staff)->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $file,
            'validation_only' => '1',
        ])->assertOk()->assertJson(['validated' => true]);

        // Mismatched document triggers override/mismatch rejection
        $badFile = UploadedFile::fake()->createWithContent('JUAN DELA CRUZ OR.pdf', $mismatchedPdf);
        $this->actingAs($staff)->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $badFile,
            'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true);

        // Still rejects if ANOTHER user actively holds the lock
        app(RequestActivityLock::class)->acquireRequest($rfp, $other, 'saving registration documents');
        $this->actingAs($staff)->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $file,
            'validation_only' => '1',
        ])->assertUnprocessable();
    }

    private function minimalTextPdf(array $lines): string
    {
        $escaped = array_map(fn (string $l) => '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $l).') Tj T*', $lines);
        $stream = "BT /F1 12 Tf 50 750 Td 16 TL\n".implode("\n", $escaped)."\nET";
        $objects = [
            "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n",
            "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n",
            "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >> endobj\n",
            '4 0 obj << /Length '.strlen($stream)." >> stream\n{$stream}\nendstream endobj\n",
            "5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= $obj;
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer << /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

        return $pdf;
    }

    public function test_req6_dealer_can_batch_both_cash_and_financing_vehicles_together(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $cash = $this->makeRegisteredVehicle($staff, ['cs_no' => 'MIXDEAL1', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0]);
        $financing = $this->makeRegisteredVehicle($staff, ['cs_no' => 'MIXDEAL2', 'transmittal_type' => 'Financing', 'outstanding_balance' => 250000, 'financing_company' => 'BDO']);
        $workflow = app(CustomerTransmittalWorkflow::class);

        // Preview under Dealer succeeds with both Cash & Financing; Original CR enabled for the zero-balance Cash vehicle only
        $preview = $workflow->preview($staff, [$cash->id, $financing->id], 'cash', true);
        $this->assertSame('dealer', $preview['stepDestination']);
        $this->assertTrue($preview['canIncludeOriginalCrForDealer']);
        $this->assertTrue($preview['canIncludePhysicalPlate']);
        $this->assertTrue($preview['includePhysicalPlate']);
        $this->assertTrue($preview['includeOriginalCr']);

        // Including Original CR for Dealer on an all-Financing batch is still rejected
        try {
            $workflow->create($staff, [$financing->id], 'cash', null, $staff->name, [
                'destination' => 'dealer',
                'original_cr' => true,
                'physical_plate' => true,
            ]);
            $this->fail('Expected ValidationException when including Original CR for Dealer on an all-Financing batch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }

        // Creating Dealer form for BOTH Cash and Financing (OR + CR Copy + Plate) succeeds
        $form = $workflow->create($staff, [$cash->id, $financing->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $this->assertSame(CustomerTransmittal::TYPE_CASH, $form->type);
        $this->assertSame(['or', 'cr_copy', 'physical_plate'], $form->document_plan['documents']);
        $this->assertSame(2, $form->records_count);

        // Both checkboxes on Dealer filter have data-allows-dealer-initial="true"
        $html = $this->actingAs($staff)->get(route('customer-transmittals.index', ['type' => 'cash']))->assertOk()->getContent();
        $this->assertStringContainsString('MIXDEAL1', $html);
        $this->assertStringContainsString('MIXDEAL2', $html);
    }

    public function test_req7_cnc_transmittal_is_independent_and_decoupled_from_dealer(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);

        // V1: Financing vehicle with NO Dealer transmittal yet
        $v1 = $this->makeRegisteredVehicle($staff, ['cs_no' => 'CNCIND1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 300000, 'financing_company' => 'BDO']);
        // V2: Financing vehicle with Dealer Step 1 prepared (unsigned, no plate)
        $v2 = $this->makeRegisteredVehicle($staff, ['cs_no' => 'CNCIND2', 'transmittal_type' => 'Financing', 'outstanding_balance' => 280000, 'financing_company' => 'BPI', 'has_physical_plate' => false]);
        $dealerFormV2 = $workflow->create($staff, [$v2->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);

        // Both V1 and V2 appear under CNC filter and can be batched together into ONE independent CNC transmittal!
        $cncIndex = $this->actingAs($staff)->get(route('customer-transmittals.index', ['type' => 'financing']))->assertOk();
        $cncIndex->assertSee('CNCIND1')->assertSee('CNCIND2');

        $cncForm = $workflow->create($staff, [$v1->id, $v2->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'Bank Rep', $staff->name);
        $this->assertTrue($cncForm->isIndependentCnc());
        $this->assertSame(CustomerTransmittal::TYPE_ORIGINAL_CR, $cncForm->type);
        $this->assertSame(['original_cr'], $cncForm->document_plan['documents']);
        $this->assertNull($v1->fresh()->customer_transmittal_id);
        $this->assertSame($cncForm->id, $v1->fresh()->original_cr_transmittal_id);
        $this->assertSame($dealerFormV2->id, $v2->fresh()->customer_transmittal_id);
        $this->assertSame($cncForm->id, $v2->fresh()->original_cr_transmittal_id);

        // Upload signed CNC scan immediately (even though V1 has no Dealer form and V2 Dealer form is unsigned!)
        $workflow->upload($cncForm, $staff, $this->signedPdf('cnc-ind.pdf'));
        $this->assertTrue($v1->fresh()->canConfirmCncTransmittalReceipt());
        $this->assertTrue($v2->fresh()->canConfirmCncTransmittalReceipt());

        // CNC immediately confirms Bank Transmittal on V1 before Dealer even starts
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $v1), [
            'completed' => true,
            'confirmed' => true,
        ])->assertOk()->assertJson(['completed' => true]);
        $this->assertTrue($v1->fresh()->hasBankTransmittalCompleted());

        // Now LTO creates Dealer Step 1 for V1 — CNC Bank Transmittal stays intact!
        $dealerFormV1 = $workflow->create($staff, [$v1->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $this->assertTrue($v1->fresh()->hasBankTransmittalCompleted());
        $workflow->upload($dealerFormV1, $staff, $this->signedPdf('dealer-v1.pdf'));

        // Dealer signed scan can be undone independently even though CNC is completed!
        $workflow->undo($dealerFormV1, $staff);
        $this->assertFalse($dealerFormV1->fresh()->isTransmitted());
        $this->assertTrue($v1->fresh()->hasBankTransmittalCompleted());

        // CNC can undo Bank Transmittal independently even though Dealer form exists!
        $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $v1), [
            'completed' => false,
            'confirmed' => true,
        ])->assertOk()->assertJson(['completed' => false]);

        // UI checks on /customer-transmittals/{id}: no step-by-step, no locked cards, missing docs omitted, CNC next to Dealer, both uploadable simultaneously
        // Case 1: Only OR + CR Copy + Physical Plate prepared, Original CR missing -> ONLY 1 card (not locked, no three-step)
        $vPlateOnly = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'SHOWONLY1',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 170000,
            'financing_company' => 'BPI',
            'has_physical_plate' => true,
            'has_original_cr' => false,
        ]);
        $plateOnlyForm = $workflow->create($staff, [$vPlateOnly->id], 'cash', null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $plateOnlyHtml = $this->actingAs($staff)->get(route('customer-transmittals.show', $plateOnlyForm))
            ->assertOk()
            ->assertSee('rfp-registration-files--single', false)
            ->assertDontSee('rfp-registration-files--three-step', false)
            ->assertDontSee('transmittal-step-lock-overlay', false)
            ->assertSee('OR + CR Copy + Physical Plate')
            ->getContent();
        preg_match('/<section[^>]*id="signedTransmittal"[^>]*>.*?<\/section>/s', $plateOnlyHtml, $signedSectionMatch);
        $signedSection = $signedSectionMatch[0] ?? '';
        $this->assertNotSame('', $signedSection);
        $this->assertStringNotContainsString('Step 1', $signedSection);
        $this->assertStringNotContainsString('Step 2', $signedSection);
        $this->assertStringNotContainsString('Step 3', $signedSection);
        $this->assertStringNotContainsString('Original CR', $signedSection);
        $this->assertSame(1, substr_count($plateOnlyHtml, 'data-transmittal-document-step='));

        // Case 2: OR + CR Copy prepared, Physical Plate MISSING, Original CR CONFIRMED -> 2 cards: Dealer then CNC (missing plate omitted, CNC in slot 2!)
        $vNoPlateWithCr = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'SHOWCNC2',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 175000,
            'financing_company' => 'BDO',
            'has_physical_plate' => false,
            'has_original_cr' => true,
        ]);
        $dealerOrCrForm = $workflow->create($staff, [$vNoPlateWithCr->id], 'cash', null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $noPlateHtml = $this->actingAs($staff)->get(route('customer-transmittals.show', $dealerOrCrForm))
            ->assertOk()
            ->assertSee('rfp-registration-files--multi', false)
            ->assertDontSee('rfp-registration-files--three-step', false)
            ->assertDontSee('transmittal-step-lock-overlay', false)
            ->assertSee('Prepare Original CR Form')
            ->getContent();
        preg_match('/<section[^>]*id="signedTransmittal"[^>]*>.*?<\/section>/s', $noPlateHtml, $noPlateSectionMatch);
        $noPlateSignedSection = $noPlateSectionMatch[0] ?? '';
        $this->assertNotSame('', $noPlateSignedSection);
        $this->assertStringNotContainsString('Physical Plate', $noPlateSignedSection);
        $this->assertSame(2, substr_count($noPlateHtml, 'data-transmittal-document-step='));
        $this->assertLessThan(
            strpos($noPlateHtml, 'data-transmittal-destination="CNC"'),
            strpos($noPlateHtml, 'data-transmittal-destination="Dealer"')
        );

        // Case 3: Both Dealer (OR+CR+Plate) and CNC (Original CR) prepared -> both display side-by-side with active file inputs and can be uploaded at the same time!
        $vBothReady = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'SHOWBOTH3',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 190000,
            'financing_company' => 'BDO',
            'has_physical_plate' => true,
            'has_original_cr' => true,
        ]);
        $bothDealerForm = $workflow->create($staff, [$vBothReady->id], 'cash', null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $bothCncForm = $workflow->create($staff, [$vBothReady->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);
        $bothHtml = $this->actingAs($staff)->get(route('customer-transmittals.show', $bothDealerForm))
            ->assertOk()
            ->assertSee('rfp-registration-files--multi', false)
            ->assertDontSee('rfp-registration-files--three-step', false)
            ->assertDontSee('transmittal-step-lock-overlay', false)
            ->getContent();
        $this->assertSame(2, substr_count($bothHtml, 'data-transmittal-document-step='));
        $this->assertSame(2, substr_count($bothHtml, 'class="transmittal-signed-upload-form"'));

        // Both forms can be uploaded simultaneously in any order (CNC then Dealer)
        $workflow->upload($bothCncForm, $staff, $this->signedPdf('both-cnc.pdf'));
        $workflow->upload($bothDealerForm, $staff, $this->signedPdf('both-dealer.pdf'));
        $this->assertTrue($bothCncForm->fresh()->isTransmitted());
        $this->assertTrue($bothDealerForm->fresh()->isTransmitted());
    }

    public function test_req8_lto_dashboard_counts_all_transmitted_as_completed_and_disregards_dealer_or_cnc_turns(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dealer = $this->makeUser(User::ROLE_DEALERS, ['branch' => 'HONDA MAKATI']);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);

        // 1. Cash vehicle: LTO transmitted ALL 4 docs (signed), Dealer has NOT confirmed yet -> LTO Completed!
        $cashAllSent = $this->makeRegisteredVehicle($staff, ['cs_no' => 'LTOCOMP1', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0]);
        $f1 = $workflow->create($staff, [$cashAllSent->id], 'cash', null, $staff->name, ['destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true]);
        $workflow->upload($f1, $staff, $this->signedPdf('f1.pdf'));

        // 2. Financing vehicle: LTO transmitted Dealer (OR+CR+Plate) AND CNC (Original CR) signed, neither confirmed -> LTO Completed!
        $finAllSent = $this->makeRegisteredVehicle($staff, ['cs_no' => 'LTOCOMP2', 'transmittal_type' => 'Financing', 'outstanding_balance' => 200000, 'financing_company' => 'BDO']);
        $f2d = $workflow->create($staff, [$finAllSent->id], 'cash', null, $staff->name, ['destination' => 'dealer', 'original_cr' => false, 'physical_plate' => true]);
        $workflow->upload($f2d, $staff, $this->signedPdf('f2d.pdf'));
        $f2c = $workflow->create($staff, [$finAllSent->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);
        $workflow->upload($f2c, $staff, $this->signedPdf('f2c.pdf'));

        // 3. Cash vehicle: LTO has NOT started yet -> LTO Pending!
        $cashUnstarted = $this->makeRegisteredVehicle($staff, ['cs_no' => 'LTOPEND1', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0]);

        // 4. Financing vehicle: Dealer OR+CR+Plate signed, CNC Original CR NOT yet transmitted (independent!) -> LTO Pending!
        $finNeedsCnc = $this->makeRegisteredVehicle($staff, ['cs_no' => 'LTOPEND2', 'transmittal_type' => 'Financing', 'outstanding_balance' => 180000, 'financing_company' => 'BPI']);
        $f4d = $workflow->create($staff, [$finNeedsCnc->id], 'cash', null, $staff->name, ['destination' => 'dealer', 'original_cr' => false, 'physical_plate' => true]);
        $workflow->upload($f4d, $staff, $this->signedPdf('f4d.pdf'));

        // 5. Cash vehicle: OR+CR Copy signed by LTO (plate & original CR not yet available), Dealer has NOT saved receipt yet -> Dealer's turn (DISREGARD from LTO Pending)!
        $cashDealerTurn = $this->makeRegisteredVehicle($staff, ['cs_no' => 'DEALTURN1', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0, 'has_physical_plate' => false, 'has_original_cr' => false]);
        $f5 = $workflow->create($staff, [$cashDealerTurn->id], 'cash', null, $staff->name, ['destination' => 'dealer', 'original_cr' => false, 'physical_plate' => false]);
        $workflow->upload($f5, $staff, $this->signedPdf('f5.pdf'));

        // 6. Financing vehicle: OR+CR Copy signed awaiting Dealer (plate not yet available), AND CNC Original CR signed awaiting CNC -> Dealer & CNC turn (DISREGARD from LTO Pending)!
        $finOtherTurn = $this->makeRegisteredVehicle($staff, ['cs_no' => 'BOTHTURN1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 210000, 'financing_company' => 'BDO', 'has_physical_plate' => false, 'has_original_cr' => true]);
        $f6d = $workflow->create($staff, [$finOtherTurn->id], 'cash', null, $staff->name, ['destination' => 'dealer', 'original_cr' => false, 'physical_plate' => false]);
        $workflow->upload($f6d, $staff, $this->signedPdf('f6d.pdf'));
        $f6c = $workflow->create($staff, [$finOtherTurn->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);
        $workflow->upload($f6c, $staff, $this->signedPdf('f6c.pdf'));

        // LTO Dashboard: Completed = 2 (LTOCOMP1, LTOCOMP2), Pending = 2 (LTOPEND1, LTOPEND2); DEALTURN1 & BOTHTURN1 disregarded!
        $this->actingAs($staff)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('transmittedCount', 2)
            ->assertViewHas('pendingTransitCount', 2);

        // Clicking Pending & Completed links matches exactly
        $this->actingAs($staff)->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
            ->assertOk()
            ->assertSee('LTOCOMP1')->assertSee('LTOCOMP2')
            ->assertDontSee('LTOPEND1')->assertDontSee('DEALTURN1');

        $this->actingAs($staff)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee('LTOPEND1')->assertSee('LTOPEND2')
            ->assertDontSee('DEALTURN1')->assertDontSee('BOTHTURN1')
            ->assertDontSee('LTOCOMP1')->assertDontSee('LTOCOMP2');

        // Dealer & CNC dashboards still see their pending items on their end!
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk();
        $dealerPendingIds = app(LtoRequestWorkflow::class)
            ->transmittalStatusUnits(app(LtoRequestWorkflow::class)->visibleRecords($dealer), $dealer, 'pending_transit')
            ->pluck('cs_no')->all();
        $this->assertContains('DEALTURN1', $dealerPendingIds);
        $this->assertContains('LTOCOMP1', $dealerPendingIds);

        $cncPendingIds = app(LtoRequestWorkflow::class)
            ->transmittalStatusUnits(app(LtoRequestWorkflow::class)->visibleRecords($cnc), $cnc, 'pending_transit')
            ->pluck('cs_no')->all();
        $this->assertContains('BOTHTURN1', $cncPendingIds);
        $this->assertContains('LTOCOMP2', $cncPendingIds);
    }

    public function test_req9_confirm_bank_transmittal_button_is_on_left_side_of_table_header_for_cnc(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);
        $fin = $this->makeRegisteredVehicle($staff, ['cs_no' => 'CNCBTN1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 150000, 'financing_company' => 'BDO']);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$fin->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $staff->name);
        $workflow->upload($form, $staff, $this->signedPdf('cnc-btn.pdf'));

        $html = $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk()->getContent();
        $xpath = $this->xpath($html);

        // Button must NOT be inside .unified-table-tools (right side); it must be inside [data-bank-transmittal-controls] BEFORE .unified-table-tools (left side)
        $this->assertSame(0, $xpath->query('//*[contains(@class,"unified-table-tools")]//button[@data-bank-transmittal-batch-url]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"unified-table-heading")]/*[@data-bank-transmittal-controls]//button[@data-bank-transmittal-batch-url]')->length);
        $this->assertGreaterThan(
            0,
            strpos($html, 'class="unified-table-tools"') - strpos($html, 'data-bank-transmittal-batch-url')
        );
    }

    public function test_req10_completed_registration_and_lto_registration_status_require_or_cr_plate_and_original_cr(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dealer = $this->makeUser(User::ROLE_DEALERS, ['branch' => 'HONDA MAKATI']);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);

        // 1. Fully complete (OR + CR + Plate + Original CR) -> COUNTED
        $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'COMPALL1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 100000,
            'has_physical_plate' => true, 'has_original_cr' => true,
        ]);

        // 2. OR + CR + Plate, MISSING Original CR -> NOT counted
        $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'NOORIG1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 100000,
            'has_physical_plate' => true, 'has_original_cr' => false,
        ]);

        // 3. OR + CR + Original CR, MISSING Physical Plate -> NOT counted
        $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'NOPLATE1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 100000,
            'has_physical_plate' => false, 'has_original_cr' => true,
        ]);

        // 4. Imported closed with OR + CR, MISSING Original CR -> NOT counted
        $importedIncomplete = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'IMPINC1', 'customer' => 'IMPORT CUSTOMER', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 100000,
            'imported_closed_at' => now(), 'has_physical_plate' => true, 'has_original_cr' => false, 'created_by' => $staff->id,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $importedIncomplete->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => "imp/{$type}.pdf",
                'original_name' => "{$type}.pdf", 'mime_type' => 'application/pdf', 'size' => 10, 'uploaded_by' => $staff->id,
            ]);
        }

        // LTO dashboard: both Completed Registration & LTO Registration Status -> Completed equal 1
        $this->actingAs($staff)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('completedRegistrationCount', 1)
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('registrationPendingCount', 3);

        // Dealer dashboard: LTO Registration Status -> Completed equals 1 (NOT 4!)
        $this->actingAs($dealer)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('registrationPendingCount', 3);

        // CNC dashboard: Completed equals 1 (NOT 4 or 2!)
        $this->actingAs($cnc)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('completedRegistrationCount', 1)
            ->assertViewHas('registrationCompletedCount', 1)
            ->assertViewHas('registrationPendingCount', 3);
    }

    public function test_req11_export_differentiates_cr_copy_and_original_with_cnc_and_dealer_columns(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dealer = $this->makeUser(User::ROLE_DEALERS, ['branch' => 'HONDA MAKATI']);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);

        $vCopyOnly = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'EXCOPY1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 120000,
            'has_original_cr' => false, 'has_physical_plate' => true,
        ]);
        $vBoth = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'EXBOTH1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 120000,
            'has_original_cr' => true, 'has_physical_plate' => false,
        ]);

        // LTO Export: 4 document columns (OR, CR Copy, CR Original, Physical Plate)
        $ltoRows = $this->sheetRows($this->actingAs($staff)->get(route('lto.export'))->assertOk()->streamedContent());
        $chassisIdx = array_search('Chassis No.', $ltoRows[0], true);
        $this->assertSame([
            'Official Receipt',
            'Certificate of Registration Copy',
            'Certificate of Registration Original',
            'Physical Plate',
        ], array_slice($ltoRows[0], $chassisIdx + 1, 4));

        // Dealer Export: IDENTICAL columns and values to LTO side!
        $dealerRows = $this->sheetRows($this->actingAs($dealer)->get(route('lto.export'))->assertOk()->streamedContent());
        $this->assertSame($ltoRows[0], $dealerRows[0]);
        $csIdx = array_search('CS Number', $dealerRows[0], true);
        $dealerCopyRow = collect(array_slice($dealerRows, 1))->firstWhere($csIdx, 'EXCOPY1');
        $this->assertSame(['YES', 'YES', 'NO', 'YES'], array_slice($dealerCopyRow, $chassisIdx + 1, 4));
        $dealerBothRow = collect(array_slice($dealerRows, 1))->firstWhere($csIdx, 'EXBOTH1');
        $this->assertSame(['YES', 'YES', 'YES', 'NO'], array_slice($dealerBothRow, $chassisIdx + 1, 4));

        // CNC Export: ONLY OR, CR Copy, CR Original (NO Physical Plate!)
        $cncRows = $this->sheetRows($this->actingAs($cnc)->get(route('lto.export'))->assertOk()->streamedContent());
        $cncChassisIdx = array_search('Chassis No.', $cncRows[0], true);
        $this->assertSame([
            'Official Receipt',
            'Certificate of Registration Copy',
            'Certificate of Registration Original',
        ], array_slice($cncRows[0], $cncChassisIdx + 1, 3));
        $this->assertNotContains('Physical Plate', $cncRows[0]);
        $cncCsIdx = array_search('CS Number', $cncRows[0], true);
        $cncCopyRow = collect(array_slice($cncRows, 1))->firstWhere($cncCsIdx, 'EXCOPY1');
        $this->assertSame(['YES', 'YES', 'NO'], array_slice($cncCopyRow, $cncChassisIdx + 1, 3));
        $cncBothRow = collect(array_slice($cncRows, 1))->firstWhere($cncCsIdx, 'EXBOTH1');
        $this->assertSame(['YES', 'YES', 'YES'], array_slice($cncBothRow, $cncChassisIdx + 1, 3));
    }

    public function test_rfp_series_starts_at_001_and_increments_across_create_preview_show_and_pdf_after_encoding_vehicles(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 3, 13, 0, 0, 'Asia/Manila'));
        $staff = $this->makeUser(User::ROLE_LTO_STAFF, ['region' => 'NCR']);

        // Create 9 vehicles using VehicleRecordDefaults (same as Excel import / vehicle encoding)
        for ($i = 1; $i <= 9; $i++) {
            $values = [
                'brand' => 'HONDA',
                'branch' => 'HONDA MAKATI',
                'region' => 'NCR',
                'model' => 'CITY',
                'color' => 'White',
                'cs_no' => sprintf('SER%03d', $i),
                'customer' => 'SERIES CUSTOMER '.$i,
            ];
            $record = LtoRecord::create([...VehicleRecordDefaults::forNew($values, $staff), ...$values]);
            $this->assertNull($record->request_series_code);
        }

        // Before any RFP is created, suggested series starts at 001 (NOT 010!)
        $this->assertSame('Hon NCR 12 001 26', RfpSeries::code('HONDA', 'NCR'));
        $this->actingAs($staff)->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR', 'requested_date' => '2026-12-03']))
            ->assertOk()
            ->assertJson(['request_series_code' => 'Hon NCR 12 001 26']);

        // Create preview (including printed preview) shows HON NCR 12 001 26
        $this->actingAs($staff)->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR']))
            ->assertOk()
            ->assertSee('HON NCR 12 001 26');

        // Reserving consecutive RFPs increments cleanly: 001 -> 002 -> 003
        $s1 = RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-12-03');
        $rfp1 = PaymentRequest::create([
            'rfp_number' => RfpSeries::number('2026-12-03'),
            'request_series_code' => $s1,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'requested_date' => '2026-12-03',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO', 'total_amount' => '1000.00',
            'status' => 'For Approval', 'requested_by' => $staff->id,
        ]);
        $this->assertSame('Hon NCR 12 001 26', $s1);
        $this->actingAs($staff)->get(route('rfp.show', $rfp1))
            ->assertOk()
            ->assertSee('Request for Payment - Hon NCR 12 001 26')
            ->assertSee('RFP Print Preview &middot; Hon NCR 12 001 26', false);
        $pdfHtml = view('rfp.pdf', app(RfpPdf::class)->viewData($rfp1))->render();
        $this->assertStringContainsString('Hon NCR 12 001 26', $pdfHtml);

        $s2 = RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-12-03');
        $this->assertSame('Hon NCR 12 002 26', $s2);
        PaymentRequest::create([
            'rfp_number' => RfpSeries::number('2026-12-03'),
            'request_series_code' => $s2,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'requested_date' => '2026-12-03',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO', 'total_amount' => '1000.00',
            'status' => 'For Approval', 'requested_by' => $staff->id,
        ]);

        $this->assertSame('Hon NCR 12 003 26', RfpSeries::code('HONDA', 'NCR'));
        $this->actingAs($staff)->get(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR']))
            ->assertOk()
            ->assertSee('HON NCR 12 003 26');
    }

    public function test_mixed_cash_and_financing_dealer_transmittal_sets_original_cr_yes_only_for_cash_zero_balance_vehicle(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $workflow = app(CustomerTransmittalWorkflow::class);

        $cash = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'MIXCR01', 'customer' => 'CASH ZERO BAL',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_original_cr' => true, 'has_physical_plate' => true,
        ]);
        $fin1 = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'MIXCR02', 'customer' => 'FINANCING ONE',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 250000, 'financing_company' => 'BDO',
            'has_original_cr' => true, 'has_physical_plate' => true,
        ]);
        $fin2 = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'MIXCR03', 'customer' => 'FINANCING TWO',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 180000, 'financing_company' => 'BPI',
            'has_original_cr' => false, 'has_physical_plate' => true,
        ]);

        // Preview at /customer-transmittals/create?configure=1&record_ids[]=...&type=cash
        $preview = $workflow->preview($staff, [$cash->id, $fin1->id, $fin2->id], 'cash', configure: true);
        $this->assertTrue($preview['canIncludeOriginalCrForDealer']);
        $this->assertTrue($preview['includeOriginalCr']);

        $byId = collect($preview['vehicles'])->keyBy('id');
        // ONLY Cash (zero balance) has original_cr = Yes in preview checklist
        $this->assertTrue(CustomerTransmittal::formChecklist($byId[$cash->id], 'cash')['received_cr']);
        $this->assertFalse(CustomerTransmittal::formChecklist($byId[$fin1->id], 'cash')['received_cr']);
        $this->assertFalse(CustomerTransmittal::formChecklist($byId[$fin2->id], 'cash')['received_cr']);

        // HTTP preview renders Cash CR Original = Yes, Financing CR Original = No
        $html = $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'configure' => 1, 'record_ids' => [$cash->id, $fin1->id, $fin2->id], 'type' => 'cash',
        ]))->assertOk()->getContent();
        $xpath = $this->xpath($html);
        $this->assertSame('Yes', trim($xpath->evaluate('string(//tbody[@data-transmittal-vehicle-id="'.$cash->id.'"]//td[@data-preview-doc="received_cr"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//tbody[@data-transmittal-vehicle-id="'.$fin1->id.'"]//td[@data-preview-doc="received_cr"])')));
        $this->assertSame('No', trim($xpath->evaluate('string(//tbody[@data-transmittal-vehicle-id="'.$fin2->id.'"]//td[@data-preview-doc="received_cr"])')));

        // Creating and uploading the mixed Dealer form keeps Original CR ONLY on Cash; Financing fin1 STILL needs CNC Original CR!
        $dealerForm = $workflow->create($staff, [$cash->id, $fin1->id, $fin2->id], 'cash', null, $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $workflow->upload($dealerForm, $staff, $this->signedPdf('mixed-dealer-cr.pdf'));

        $cash->refresh();
        $fin1->refresh();
        $fin2->refresh();

        $this->assertTrue($dealerForm->includesDocumentFor('original_cr', $cash));
        $this->assertFalse($dealerForm->includesDocumentFor('original_cr', $fin1));
        $this->assertFalse($dealerForm->includesDocumentFor('original_cr', $fin2));

        $this->assertTrue($cash->hasOriginalCrTransmittedToDealer());
        $this->assertFalse($fin1->hasOriginalCrTransmittedToDealer());
        $this->assertFalse($fin2->hasOriginalCrTransmittedToDealer());

        $this->assertTrue($cash->dealerReceiptRequiresCr());
        $this->assertFalse($fin1->dealerReceiptRequiresCr());
        $this->assertFalse($fin2->dealerReceiptRequiresCr());

        // Financing vehicle fin1 (with confirmed Original CR) is STILL ready for independent CNC transmittal!
        $this->assertTrue($fin1->isReadyForOriginalCrTransmittal());
        $this->assertArrayHasKey(CustomerTransmittal::TYPE_ORIGINAL_CR, $fin1->pendingDocumentFollowUps());
        $this->assertSame([], $cash->pendingDocumentFollowUps());
    }

    public function test_dealer_transmittals_status_links_vehicle_selection_and_confirm_received_modal_flow(): void
    {
        $staff = $this->makeUser(User::ROLE_LTO_STAFF);
        $dealer = $this->makeUser(User::ROLE_DEALERS, [
            'branch' => 'HONDA MAKATI',
            'password' => bcrypt('secret-pass-123'),
        ]);
        $cnc = $this->makeUser(User::ROLE_CNC, ['region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);

        $pending = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'DLRMOD1', 'customer' => 'DEALER PENDING ONE',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_original_cr' => true, 'has_physical_plate' => true,
        ]);
        $pendingForm = $workflow->create($staff, [$pending->id], 'cash', null, $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $workflow->upload($pendingForm, $staff, $this->signedPdf('dealer-modal-pending.pdf'));

        $completed = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'DLRMOD2', 'customer' => 'DEALER DONE TWO',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 250000,
            'has_original_cr' => true, 'has_physical_plate' => true,
        ]);
        $completedForm = $workflow->create($staff, [$completed->id], 'cash', null, $staff->name, [
            'destination' => 'dealer', 'original_cr' => false, 'physical_plate' => true,
        ]);
        $workflow->upload($completedForm, $staff, $this->signedPdf('dealer-modal-done.pdf'));
        $now = now();
        $completed->forceFill([
            'dealer_received_or_at' => $now,
            'dealer_received_plate_at' => $now,
            'dealer_receipt_saved_at' => $now,
            'dealer_receipt_completed_at' => $now,
            'dealer_receiving_stages' => [
                'combined' => [
                    'received_or' => true,
                    'received_cr_photocopy' => true,
                    'received_cr' => false,
                    'received_plate' => true,
                    'dealer_received_by' => 'customer',
                    'saved_at' => $now->toISOString(),
                    'saved_by' => $dealer->id,
                ],
            ],
        ])->save();

        $untransmitted = $this->makeRegisteredVehicle($staff, [
            'cs_no' => 'DLRMOD3', 'customer' => 'DEALER LTO PENDING',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_original_cr' => true, 'has_physical_plate' => true,
        ]);

        // 1. Dealer viewing pending transmittals can select vehicles and open the receipt modal
        $pendingHtml = $this->actingAs($dealer)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee('DLRMOD1')
            ->assertDontSee('DLRMOD2')
            ->assertDontSee('DLRMOD3')
            ->getContent();
        $this->assertLessThan(
            strpos($pendingHtml, 'class="unified-table-tools"'),
            strpos($pendingHtml, 'data-dealer-receipt-controls'),
            'Dealer controls must sit on the top-left before unified-table-tools.'
        );
        $xpath = $this->xpath($pendingHtml);
        $this->assertSame(0, $xpath->query('//div[@data-customer-transmittal-index]//select[@id="dealerTransmittalStatusSelect" or @data-dealer-receipt-status-filter]')->length);
        $this->assertSame('pending_transit', $xpath->evaluate('string(//form[@data-transmittal-filter-form]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
        $this->assertSame(1, $xpath->query('//button[@data-dealer-receipt-open and @disabled and @aria-controls="dealer-receipt-confirm-modal"]')->length);
        $this->assertStringContainsString('Confirm Received by Customer', $pendingHtml);
        $this->assertSame(1, $xpath->query('//thead//input[@type="checkbox" and @data-dealer-receipt-select-all]')->length);
        $this->assertSame(1, $xpath->query('//tr[@data-record-id="'.$pending->id.'"]//input[@type="checkbox" and @data-dealer-receipt-unit-box and not(@disabled)]')->length);
        $modalUrl = $xpath->evaluate('string(//tr[@data-record-id="'.$pending->id.'"]//input[@data-dealer-receipt-unit-box]/@data-modal-url)');
        $this->assertStringContainsString('section=vehicle', $modalUrl);
        $this->assertStringContainsString('from=transmittals', $modalUrl);
        $this->assertStringContainsString('modal=1', $modalUrl);
        $this->assertSame(1, $xpath->query('//div[@id="dealer-receipt-confirm-modal"]//iframe[@data-dealer-receipt-frame]')->length);

        // 2. Filtering to lto_pending shows untransmitted vehicle WITHOUT a selectable checkbox
        $ltoPendingHtml = $this->actingAs($dealer)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))
            ->assertOk()
            ->assertSee('DLRMOD3')
            ->getContent();
        $ltoPendingXpath = $this->xpath($ltoPendingHtml);
        $this->assertSame('lto_pending', $ltoPendingXpath->evaluate('string(//form[@data-transmittal-filter-form]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
        $this->assertSame(0, $ltoPendingXpath->query('//tr[@data-record-id="'.$untransmitted->id.'"]//input[@data-dealer-receipt-unit-box]')->length);

        // 3. Completed receiving disables the row checkbox and confirmation controls.
        $completedHtml = $this->actingAs($dealer)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
            ->assertOk()
            ->assertSee('DLRMOD2')
            ->assertDontSee('DLRMOD1')
            ->getContent();
        $completedXpath = $this->xpath($completedHtml);
        $this->assertSame('transmitted', $completedXpath->evaluate('string(//form[@data-transmittal-filter-form]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
        $this->assertSame(1, $completedXpath->query('//tr[@data-record-id="'.$completed->id.'"]//input[@data-dealer-receipt-unit-box and @disabled]')->length);
        $this->assertSame(1, $completedXpath->query('//input[@data-dealer-receipt-select-all and @disabled]')->length);
        $this->assertSame(1, $completedXpath->query('//button[@data-dealer-receipt-open and @disabled]')->length);

        // 4. All view gives checkboxes only to eligible transmitted Dealer vehicles
        $allHtml = $this->actingAs($dealer)
            ->get(route('customer-transmittals.index'))
            ->assertOk()
            ->getContent();
        $allXpath = $this->xpath($allHtml);
        $this->assertSame(1, $allXpath->query('//tr[@data-record-id="'.$pending->id.'"]//input[@data-dealer-receipt-unit-box and not(@disabled)]')->length);
        $this->assertSame(1, $allXpath->query('//tr[@data-record-id="'.$completed->id.'"]//input[@data-dealer-receipt-unit-box and @disabled]')->length);
        $this->assertSame(0, $allXpath->query('//tr[@data-record-id="'.$untransmitted->id.'"]//input[@data-dealer-receipt-unit-box]')->length);

        // 5. LTO and CNC users do NOT see Dealer controls or modal
        $this->actingAs($staff)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertDontSee('data-dealer-receipt-controls', false)
            ->assertDontSee('id="dealer-receipt-confirm-modal"', false);
        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertDontSee('data-dealer-receipt-controls', false)
            ->assertDontSee('id="dealer-receipt-confirm-modal"', false);

        // 6. Modal embed URL renders ONLY unified-show-section--focused without shell chrome or lifecycle sidebar
        $embedHtml = $this->actingAs($dealer)->get($modalUrl)->assertOk()->getContent();
        $embedXpath = $this->xpath($embedHtml);
        $this->assertSame(1, $embedXpath->query('//body[contains(@class, "gls-modal-embed")]')->length);
        $this->assertSame(1, $embedXpath->query('//section[@id="section-vehicle" and contains(@class, "unified-show-section") and contains(@class, "unified-show-section--focused")]')->length);
        $this->assertSame(1, $embedXpath->query('//*[@id="dealer-receipt-documents"]')->length);
        $this->assertGreaterThanOrEqual(2, $embedXpath->query('//input[@type="hidden" and @name="modal" and @value="1"]')->length);
        $this->assertStringNotContainsString('class="gateway-sidebar"', $embedHtml);
        $this->assertStringNotContainsString('class="gateway-topbar', $embedHtml);
        $this->assertStringNotContainsString('data-processing-lifecycle', $embedHtml);

        // 7. Standalone lto.show (without modal=1) remains unchanged with full shell chrome
        $fullHtml = $this->actingAs($dealer)
            ->get(route('lto.show', ['record' => $pending, 'section' => 'vehicle', 'from' => 'transmittals']))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('gls-modal-embed', $fullHtml);
        $this->assertStringContainsString('gateway-topbar', $fullHtml);
        $this->assertStringContainsString('data-processing-lifecycle', $fullHtml);

        // 8. Receipt upload, save, undo confirmation, and undo upload all preserve modal=1 and emit postMessage on success
        $uploadResponse = $this->actingAs($dealer)->post(route('lto.receipt-documents.upload', $pending), [
            'document_type' => \App\Models\DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => $this->signedPdf('signed-receipt.pdf'),
            'transmittal_stage' => 'combined',
            'from' => 'transmittals',
            'modal' => '1',
        ]);
        $uploadLocation = (string) $uploadResponse->headers->get('Location');
        $uploadResponse->assertRedirect();
        $this->assertStringContainsString('modal=1', $uploadLocation);
        $this->assertStringContainsString('section=vehicle', $uploadLocation);

        $afterUploadHtml = $this->actingAs($dealer)->get($uploadLocation)->assertOk()->getContent();
        $this->assertStringContainsString('gls:dealer-receipt-updated', $afterUploadHtml);
        $this->assertStringContainsString('receiptComplete: false', $afterUploadHtml);

        $saveResponse = $this->actingAs($dealer)->patch(route('lto.receipt-confirmation.update', $pending), [
            'received_or' => '1',
            'received_cr_photocopy' => '1',
            'received_cr' => '1',
            'received_plate' => '1',
            'dealer_received_by' => 'customer',
            'receipt_remarks' => 'Received in modal',
            'transmittal_stage' => 'combined',
            'from' => 'transmittals',
            'modal' => '1',
        ]);
        $saveLocation = (string) $saveResponse->headers->get('Location');
        $saveResponse->assertRedirect();
        $this->assertStringContainsString('modal=1', $saveLocation);
        $this->assertStringContainsString('section=vehicle', $saveLocation);
        $savedReceipt = $this->get($saveLocation)->assertOk()->assertSee('receiptComplete: true', false);
        $savedReceiptXpath = $this->xpath($savedReceipt->getContent());
        $this->assertSame(2, $savedReceiptXpath->query('//input[@name="dealer_received_by_toggle" and @disabled]')->length);
        $this->assertSame(1, $savedReceiptXpath->query('//button[@data-dealer-receipt-save-button and @disabled]')->length);

        $undoConfirmResponse = $this->actingAs($dealer)->post(route('lto.receipt-confirmation.undo', $pending), [
            'password' => 'secret-pass-123',
            'transmittal_stage' => 'combined',
            'from' => 'transmittals',
            'modal' => '1',
        ]);
        $undoConfirmLocation = (string) $undoConfirmResponse->headers->get('Location');
        $undoConfirmResponse->assertRedirect();
        $this->assertStringContainsString('modal=1', $undoConfirmLocation);
        $this->assertStringContainsString('section=vehicle', $undoConfirmLocation);
        $this->get($undoConfirmLocation)->assertOk()->assertSee('receiptComplete: false', false);

        $doc = $pending->dealerReceiptDocuments()->firstOrFail();
        $undoDocResponse = $this->actingAs($dealer)->post(route('lto.receipt-documents.undo', [$pending, $doc]), [
            'transmittal_stage' => 'combined',
            'from' => 'transmittals',
            'modal' => '1',
        ]);
        $undoDocLocation = (string) $undoDocResponse->headers->get('Location');
        $undoDocResponse->assertRedirect();
        $this->assertStringContainsString('modal=1', $undoDocLocation);
        $this->assertStringContainsString('section=vehicle', $undoDocLocation);
    }
}
