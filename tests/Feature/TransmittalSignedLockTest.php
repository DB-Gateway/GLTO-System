<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransmittalSignedLockTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $dealer;

    private User $cnc;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = 'transmittal_lock_test_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);

        $this->staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
    }

    public function test_one_step_transmittal_for_dealer_stays_locked_until_signed_file_is_uploaded(): void
    {
        $record = $this->readyImportedRecord(0);
        $step1 = $this->prepareInitial($record, includeOriginalCr: true, includePhysicalPlate: true);

        // Before LTO uploads the signed transmittal scan at customer-transmittals.show:
        $before = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $before->assertSee('One-step Transmittal')
            ->assertSee('Locked · Awaiting Signed Transmittal');
        $xpathBefore = $this->xpath($before->getContent());
        $this->assertSame(1, $xpathBefore->query('//section[@data-transmittal-stages and @data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(1, $xpathBefore->query('//button[@data-transmittal-receiving-step="1" and @data-destination="Dealer" and @data-transmittal-step-locked="true"]')->length);
        $this->assertSame(0, $xpathBefore->query('//a[@data-transmittal-receiving-step="1"]')->length);
        $this->assertSame('true', $xpathBefore->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-step-1-locked)'));

        // LTO uploads the signed transmittal scan:
        $this->sign($step1);

        $after = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $xpathAfter = $this->xpath($after->getContent());
        $this->assertSame(0, $xpathAfter->query('//section[@data-transmittal-stages and @data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(1, $xpathAfter->query('//a[@data-transmittal-receiving-step="1" and @data-destination="Dealer"]')->length);
        $this->assertSame('false', $xpathAfter->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-step-1-locked)'));
    }

    public function test_two_step_and_three_step_transmittals_lock_dealer_and_cnc_steps_until_each_signed_file_is_uploaded(): void
    {
        $record = $this->readyImportedRecord(250000);
        $step1 = $this->prepareInitial($record, includeOriginalCr: false, includePhysicalPlate: false);
        $completionIcon = 'svg[@class="vehicle-transmittal-stage-check"]';

        // Step 1 prepared (unsigned) -> Three-step Transmittal is locked for both Dealer and CNC.
        $dealerBeforeStep1 = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $dealerBeforeStep1->assertSee('Three-step Transmittal');
        $dealerXpath1 = $this->xpath($dealerBeforeStep1->getContent());
        $this->assertSame(1, $dealerXpath1->query('//section[@data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(0, $dealerXpath1->query('//section[@data-transmittal-stages]//a[@data-transmittal-stage-link]')->length);
        $this->assertSame(0, $dealerXpath1->query('//'.$completionIcon)->length);

        $cncBeforeStep1 = $this->actingAs($this->cnc)->get(route('lto.show', $record))->assertOk();
        $cncBeforeStep1->assertSee('Three-step Transmittal')
            ->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $cncXpath1 = $this->xpath($cncBeforeStep1->getContent());
        $this->assertSame(1, $cncXpath1->query('//section[@data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(0, $cncXpath1->query('//section[@data-transmittal-stages]//a[@data-transmittal-stage-link]')->length);

        // Sign Step 1 & confirm Dealer receipt, then prepare Step 2 (Physical Plate) WITHOUT signing it yet.
        $this->sign($step1);
        $this->confirmDealerStep($record, $step1);
        $step2 = $this->prepareFollowUp($record, CustomerTransmittal::TYPE_PHYSICAL_PLATE);

        // Step 2 is prepared but unsigned -> Dealer Step 2 MUST remain locked (button, not link).
        $dealerStep2Unsigned = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $dealerXpath2 = $this->xpath($dealerStep2Unsigned->getContent());
        $this->assertSame(1, $dealerXpath2->query('//button[@data-transmittal-receiving-step="2" and @data-destination="Dealer" and @data-transmittal-step-locked="true"]')->length);
        $this->assertSame(0, $dealerXpath2->query('//a[@data-transmittal-receiving-step="2"]')->length);
        $this->assertSame(1, $dealerXpath2->query('//a[@data-transmittal-receiving-step="1"]/'.$completionIcon)->length);
        $this->assertSame(1, $dealerXpath2->query('//'.$completionIcon)->length);

        // Sign Step 2 & confirm Dealer receipt, then prepare Step 3 (CNC Original CR) WITHOUT signing it yet.
        $this->sign($step2);
        $this->confirmDealerStep($record, $step2);
        $step3 = $this->prepareFollowUp($record, CustomerTransmittal::TYPE_ORIGINAL_CR);

        // CRITICAL: Step 3 (CNC) form exists, but LTO has NOT uploaded the signed scan yet.
        // CNC step on lto.show MUST be locked (button, not <a> link), Bank Transmittal UI MUST be locked,
        // and PATCH bank-transmittal MUST be rejected (422).
        $cncBeforeSign = $this->actingAs($this->cnc)->get(route('lto.show', $record))->assertOk();
        $cncBeforeSign->assertSee('Three-step Transmittal')
            ->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $cncXpathBeforeSign = $this->xpath($cncBeforeSign->getContent());
        $this->assertSame(1, $cncXpathBeforeSign->query('//section[@data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(1, $cncXpathBeforeSign->query('//button[@data-transmittal-receiving-step="3" and @data-destination="CNC" and @data-transmittal-step-locked="true"]')->length);
        $this->assertSame(0, $cncXpathBeforeSign->query('//a[@data-transmittal-receiving-step="3"]')->length);
        $this->assertSame(0, $cncXpathBeforeSign->query('//'.$completionIcon)->length);

        $cncTransmittalShowBefore = $this->actingAs($this->cnc)->get(route('customer-transmittals.show', $step3))->assertOk();
        $cncTransmittalShowBefore->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);

        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        // Now LTO uploads the signed transmittal scan for Step 3 (CNC):
        $this->sign($step3);

        // Step 3 unlocks on lto.show AND Bank Transmittal confirmation unlocks on lto.show, customer-transmittals.show, and backend!
        $cncAfterSign = $this->actingAs($this->cnc)->get(route('lto.show', $record))->assertOk();
        $cncAfterSign->assertDontSee('data-bank-transmittal-locked="true"', false)
            ->assertSee('data-confirm-bank-transmittal', false);
        $cncXpathAfterSign = $this->xpath($cncAfterSign->getContent());
        $this->assertSame(0, $cncXpathAfterSign->query('//section[@data-transmittal-stages-locked="true"]')->length);
        $this->assertSame(1, $cncXpathAfterSign->query('//a[@data-transmittal-receiving-step="3" and @data-destination="CNC"]')->length);

        $cncTransmittalShowAfter = $this->actingAs($this->cnc)->get(route('customer-transmittals.show', $step3))->assertOk();
        $cncTransmittalShowAfter->assertDontSee('data-bank-transmittal-locked="true"', false)
            ->assertSee('data-confirm-bank-transmittal', false);

        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true);

        $dealerComplete = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $completedStages = $this->xpath($dealerComplete->getContent());
        $this->assertSame(3, $completedStages->query('//*[@data-transmittal-receiving-step]/'.$completionIcon)->length);
        $this->assertSame(1, $completedStages->query('//button[@data-transmittal-receiving-step="3" and @data-transmittal-step-locked="true"]/'.$completionIcon)->length);
    }

    public function test_cnc_bank_transmittal_confirmation_is_locked_on_rfp_and_backend_until_signed_transmittal_is_uploaded(): void
    {
        [$record, $rfp] = $this->readyRfpRecord();

        // 1. No transmittal prepared yet -> Bank confirmation is locked on rfp.show and rejected by backend.
        $rfpBefore = $this->actingAs($this->cnc)->get(route('rfp.show', $rfp))->assertOk();
        $rfpBefore->assertSee('data-bank-transmittal-panel', false)
            ->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        // 2. LTO prepares legacy CNC transmittal form WITHOUT uploading the signed scan yet -> still locked!
        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $workflow->create($this->staff, [$record->id], CustomerTransmittal::TYPE_FINANCING);

        $rfpUnsigned = $this->actingAs($this->cnc)->get(route('rfp.show', $rfp))->assertOk();
        $rfpUnsigned->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $showUnsigned = $this->actingAs($this->cnc)->get(route('customer-transmittals.show', $cncForm))->assertOk();
        $showUnsigned->assertSee('data-bank-transmittal-locked="true"', false)
            ->assertDontSee('data-confirm-bank-transmittal', false);
        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('completed');

        // 3. LTO uploads signed transmittal scan -> Bank confirmation unlocks on rfp.show, customer-transmittals.show, and backend!
        $this->sign($cncForm);

        $rfpSigned = $this->actingAs($this->cnc)->get(route('rfp.show', $rfp))->assertOk();
        $rfpSigned->assertDontSee('data-bank-transmittal-locked="true"', false)
            ->assertSee('data-confirm-bank-transmittal', false);
        $showSigned = $this->actingAs($this->cnc)->get(route('customer-transmittals.show', $cncForm))->assertOk();
        $showSigned->assertDontSee('data-bank-transmittal-locked="true"', false)
            ->assertSee('data-confirm-bank-transmittal', false);
        $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => true, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', true);
    }

    public function test_view_signed_scan_dropdown_opens_generic_document_viewer_modal(): void
    {
        $record = $this->readyImportedRecord(0);
        $step1 = $this->prepareInitial($record, includeOriginalCr: true, includePhysicalPlate: true);
        $this->sign($step1);

        foreach ([$this->staff, $this->dealer] as $viewer) {
            foreach ([route('customer-transmittals.index'), route('customer-transmittals.index', ['view' => 'forms'])] as $url) {
                $response = $this->actingAs($viewer)->get($url)->assertOk();
                $xpath = $this->xpath($response->getContent());
                $this->assertSame(0, $xpath->query('//*[@data-transmittal-dropdown] | //table//tbody//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action")]')->length);
                $rowHref = $xpath->evaluate('string(//tr[@data-record-id="'.$record->id.'"]/@data-row-href)');
                $this->assertNotSame('', $rowHref, "Missing clickable row for {$viewer->role} on {$url}");
            }

            $showResponse = $this->actingAs($viewer)->get(route('customer-transmittals.show', $step1))->assertOk();
            $showXpath = $this->xpath($showResponse->getContent());
            $link = $showXpath->query('//a[contains(concat(" ",normalize-space(@class)," ")," rfp-doc-preview-trigger ") and @data-preview-url="'.route('customer-transmittals.preview', $step1).'"]')->item(0);
            $this->assertNotNull($link, "Missing modal trigger on transmittal show for {$viewer->role}");
            $this->assertSame(route('customer-transmittals.preview', $step1), $link->getAttribute('data-preview-url'));
            $this->assertSame(route('customer-transmittals.preview', [$step1, 'download' => 1]), $link->getAttribute('data-download-url'));
            $this->assertSame('dialog', $link->getAttribute('aria-haspopup'));
            $this->assertSame('', $link->getAttribute('target'));
        }
    }

    private function readyImportedRecord(int $balance): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'LOCK TEST CUSTOMER', 'cs_no' => 'LOCK-'.Str::upper(Str::random(8)),
            'engine_no' => 'ENG-'.Str::random(6), 'chassis_no' => 'CHS-'.Str::random(6),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'transmittal_type' => $balance > 0 ? 'Financing' : 'Cash', 'outstanding_balance' => $balance,
            'financing_company' => $balance > 0 ? 'BDO' : null,
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $this->staff->id,
            'created_by' => $this->staff->id, 'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ]);

        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $path = 'imported/'.$record->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        return $record;
    }

    private function readyRfpRecord(): array
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CIVIC',
            'customer' => 'CNC RFP LOCK CUSTOMER', 'cs_no' => 'RFP-LOCK-'.Str::upper(Str::random(6)),
            'engine_no' => 'ENG-'.Str::random(6), 'chassis_no' => 'CHS-'.Str::random(6),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'transmittal_type' => 'Financing', 'outstanding_balance' => 350000, 'financing_company' => 'BPI',
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $this->staff->id,
            'created_by' => $this->staff->id,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LOCK-'.Str::upper(Str::random(6)),
            'request_series_code' => 'Hon NCR 11 '.random_int(100, 999).' 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'payment_mode' => 'Check',
            'total_amount' => 1000, 'status' => 'Registered',
            'requested_by' => $this->staff->id, 'requested_date' => now()->toDateString(),
        ]);

        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'amount' => 1000,
            'has_physical_plate' => true, 'has_original_cr' => true,
        ]);

        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $path = 'rfp/'.$rfp->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
            ]);
        }

        return [$record, $rfp];
    }

    private function prepareInitial(LtoRecord $record, bool $includeOriginalCr, bool $includePhysicalPlate): CustomerTransmittal
    {
        $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => 'dealer',
            'include_original_cr' => $includeOriginalCr,
            'include_physical_plate' => $includePhysicalPlate,
        ])->assertSessionHasNoErrors();

        return $record->fresh()->customerTransmittal;
    }

    private function prepareFollowUp(LtoRecord $record, string $type): CustomerTransmittal
    {
        $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => $type,
        ])->assertSessionHasNoErrors();

        $record->refresh();

        return match ($type) {
            CustomerTransmittal::TYPE_ORIGINAL_CR => $record->originalCrTransmittal,
            default => $record->physicalPlateTransmittal,
        };
    }

    private function sign(CustomerTransmittal $form): void
    {
        $this->actingAs($this->staff)->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed transmittal'),
        ])->assertSessionHasNoErrors();

        $this->assertTrue($form->fresh()->isTransmitted());
    }

    private function confirmDealerStep(LtoRecord $record, CustomerTransmittal $form): void
    {
        $stage = app(DealerReceivingStage::class)->stageForForm($record->fresh(), $form->fresh());
        $this->actingAs($this->dealer)->post(route('lto.receipt-documents.upload', $record), [
            'transmittal_stage' => $stage,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed-receipt.pdf', '%PDF-1.4 signed receipt'),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->dealer)->patch(route('lto.receipt-confirmation.update', $record), [
            'transmittal_stage' => $stage,
            ...CustomerTransmittal::formChecklist($form->formVehicles()[0], $form->type),
        ])->assertSessionHasNoErrors();
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
