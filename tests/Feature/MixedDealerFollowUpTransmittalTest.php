<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceiptWorkflow;
use App\Services\DealerReceivingStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MixedDealerFollowUpTransmittalTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'customer_transmittal_tests']);
        Storage::fake('customer_transmittal_tests');
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_mixed_dealer_follow_up_group_previews_creates_uploads_and_undoes_while_keeping_outstanding_balance_cr_for_cnc(): void
    {
        $workflow = app(CustomerTransmittalWorkflow::class);
        $stages = app(DealerReceivingStage::class);
        $receiptWorkflow = app(DealerReceiptWorkflow::class);

        // Vehicle A: Financing (outstanding balance > 0) - Step 1 OR/CR sent to Dealer.
        // Now has Physical Plate ready for Dealer, and Original CR ready for CNC ONLY.
        $financingPlateReady = $this->readyRecord([
            'cs_no' => 'FIN-PLATE-1',
            'transmittal_type' => 'Financing',
            'financing_company' => 'BPI',
            'outstanding_balance' => 500000,
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);
        $step1A = $workflow->create($this->staff, [$financingPlateReady->id], CustomerTransmittal::TYPE_CASH, null, null, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $workflow->upload($step1A, $this->staff, $this->scan());
        $financingPlateReady->update(['has_physical_plate' => true, 'has_original_cr' => true]);

        // Vehicle B: Cash (zero balance) - Step 1 OR/CR sent to Dealer.
        // Now has Original CR ready for Dealer (no Physical Plate yet).
        $cashOrigCrReady = $this->readyRecord([
            'cs_no' => 'CASH-CR-2',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);
        $step1B = $workflow->create($this->staff, [$cashOrigCrReady->id], CustomerTransmittal::TYPE_CASH, null, null, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $workflow->upload($step1B, $this->staff, $this->scan());
        $cashOrigCrReady->update(['has_original_cr' => true]);

        // Vehicle C: Financing (outstanding balance > 0) - Step 1 OR/CR + Physical Plate already sent to Dealer.
        // Only has Original CR ready for CNC (NO Dealer follow-up).
        $financingCncOnly = $this->readyRecord([
            'cs_no' => 'FIN-CNC-3',
            'transmittal_type' => 'Financing',
            'financing_company' => 'BDO',
            'outstanding_balance' => 300000,
            'has_original_cr' => false,
            'has_physical_plate' => true,
        ]);
        $step1C = $workflow->create($this->staff, [$financingCncOnly->id], CustomerTransmittal::TYPE_CASH, null, null, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $workflow->upload($step1C, $this->staff, $this->scan());
        $financingCncOnly->update(['has_original_cr' => true]);

        // 1. Preview mixed Dealer follow-up (Vehicle A Physical Plate + Vehicle B Original CR):
        // Must NOT render Step 1 document checkboxes (include_original_cr / step_destination).
        $previewResponse = $this->get(route('customer-transmittals.create', [
            'configure' => 1,
            'record_ids' => [$financingPlateReady->id, $cashOrigCrReady->id],
            'type' => 'cash',
        ]));
        $previewResponse->assertOk();
        $previewResponse->assertViewHas('isMixedFollowUp', true);
        $previewResponse->assertDontSee('name="include_original_cr"', false);
        $previewResponse->assertDontSee('name="step_destination"', false);

        // 2. Store mixed Dealer follow-up group:
        $storeResponse = $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$financingPlateReady->id, $cashOrigCrReady->id],
            'type' => 'cash',
            'prepared_by_name' => $this->staff->name,
        ]);
        $storeResponse->assertSessionHasNoErrors();
        $storeResponse->assertRedirect();

        $financingPlateReady->refresh();
        $cashOrigCrReady->refresh();

        $mixedForm = $financingPlateReady->physicalPlateTransmittal;
        $this->assertNotNull($mixedForm);
        $this->assertTrue($mixedForm->isMixedFollowUp());
        $this->assertSame($mixedForm->id, $cashOrigCrReady->original_cr_transmittal_id);

        // Step 1 customer_transmittal_id must NOT be overwritten!
        $this->assertSame($step1A->id, $financingPlateReady->customer_transmittal_id);
        $this->assertSame($step1B->id, $cashOrigCrReady->customer_transmittal_id);

        // Vehicle A (Outstanding Balance) must ONLY get physical_plate on the Dealer form; Original CR stays unassigned for CNC!
        $this->assertNull($financingPlateReady->original_cr_transmittal_id);
        $this->assertSame(['physical_plate'], $mixedForm->documentsForRecord($financingPlateReady));

        // Vehicle B (Zero Balance) must ONLY get original_cr on the Dealer form; Physical Plate stays unassigned!
        $this->assertNull($cashOrigCrReady->physical_plate_transmittal_id);
        $this->assertSame(['original_cr'], $mixedForm->documentsForRecord($cashOrigCrReady));

        // 3. Visibility, linkedRecords, Show, Print:
        $this->assertTrue($workflow->visibleTransmittals($this->staff)->whereKey($mixedForm->id)->exists());
        $this->assertEqualsCanonicalizing(
            [$financingPlateReady->id, $cashOrigCrReady->id],
            $mixedForm->linkedRecords()->pluck('id')->all()
        );
        $this->get(route('customer-transmittals.show', $mixedForm))->assertRedirect();
        $this->get(route('customer-transmittals.print', $mixedForm))->assertOk();

        // 4. Refresh pending mixed follow-up form works cleanly:
        $workflow->refresh($mixedForm, $this->staff);

        // 5. Upload signed scan succeeds cleanly:
        $workflow->upload($mixedForm, $this->staff, $this->scan());
        $mixedForm->refresh();
        $this->assertTrue($mixedForm->isTransmitted());

        // Per-vehicle physical plate & dealer receiving stages are accurate and do not bleed across vehicles:
        $this->assertTrue($financingPlateReady->fresh()->hasPhysicalPlateTransmitted());
        $this->assertFalse($cashOrigCrReady->fresh()->hasPhysicalPlateTransmitted());
        $this->assertSame('plate', $stages->stageForForm($financingPlateReady->fresh(), $mixedForm));
        $this->assertSame('original_cr', $stages->stageForForm($cashOrigCrReady->fresh(), $mixedForm));

        // After Dealer confirms Vehicle B's OR & Original CR receipt, Vehicle B is NOT flagged as awaiting plate receipt:
        $cashOrigCrReady->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_receipt_saved_at' => now(),
        ]);
        $this->assertFalse(
            $receiptWorkflow->awaitingTransmittedReceiptUnits(LtoRecord::query()->whereKey($cashOrigCrReady->id))->exists()
        );

        // 6. Undo signed scan succeeds cleanly (reset Vehicle B's receipt first):
        $cashOrigCrReady->update([
            'dealer_received_or_at' => null,
            'dealer_received_cr_at' => null,
            'dealer_receipt_saved_at' => null,
        ]);
        $workflow->undo($mixedForm, $this->staff);
        $this->assertFalse($mixedForm->fresh()->isTransmitted());

        // 7. Outstanding Balance CNC-only vehicle CANNOT be included in a Dealer follow-up transmittal:
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$financingCncOnly->id],
            'type' => 'cash',
            'prepared_by_name' => $this->staff->name,
        ])->assertSessionHasErrors('record_ids');
        $this->assertNull($financingCncOnly->fresh()->original_cr_transmittal_id);

        // 8. Both Vehicle A and Vehicle C (Outstanding Balance) CAN still transmit Original CR to CNC independently:
        $cncForm = $workflow->create($this->staff, [$financingPlateReady->id, $financingCncOnly->id], CustomerTransmittal::TYPE_ORIGINAL_CR);
        $this->assertTrue($cncForm->isCncDestination());
        $this->assertSame($cncForm->id, $financingPlateReady->fresh()->original_cr_transmittal_id);
        $this->assertSame($cncForm->id, $financingCncOnly->fresh()->original_cr_transmittal_id);
    }

    public function test_mixed_dealer_follow_up_renders_in_forms_index_unified_show_and_supports_dual_doc_zero_balance_vehicle(): void
    {
        $workflow = app(CustomerTransmittalWorkflow::class);

        // Vehicle 1: Financing (outstanding balance > 0) - Step 1 OR/CR sent, now Plate ready for Dealer (+ Original CR for CNC).
        $financing = $this->readyRecord([
            'cs_no' => 'FIN-MIX-10',
            'transmittal_type' => 'Financing',
            'financing_company' => 'MBTC',
            'outstanding_balance' => 250000,
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);
        $step1F = $workflow->create($this->staff, [$financing->id], CustomerTransmittal::TYPE_CASH, null, null, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $workflow->upload($step1F, $this->staff, $this->scan());
        $financing->update(['has_physical_plate' => true, 'has_original_cr' => true]);

        // Vehicle 2: Cash (zero balance) - Step 1 OR/CR sent, now BOTH Physical Plate AND Original CR ready for Dealer.
        $cashBoth = $this->readyRecord([
            'cs_no' => 'CASH-BOTH-20',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);
        $step1C = $workflow->create($this->staff, [$cashBoth->id], CustomerTransmittal::TYPE_CASH, null, null, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $workflow->upload($step1C, $this->staff, $this->scan());
        $cashBoth->update(['has_physical_plate' => true, 'has_original_cr' => true]);

        // Even if include_* params are submitted alongside type=cash, backend must NOT fail with "initial Dealer transmittal has already been created".
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$financing->id, $cashBoth->id],
            'type' => 'cash',
            'step_destination' => 'dealer',
            'include_original_cr' => 1,
            'include_physical_plate' => 1,
            'prepared_by_name' => $this->staff->name,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $financing->refresh();
        $cashBoth->refresh();
        $mixedForm = $financing->physicalPlateTransmittal;
        $this->assertNotNull($mixedForm);

        // Cash vehicle gets BOTH physical_plate and original_cr linked to the same form, counted ONCE in documentScopedForms & linkedRecords:
        $this->assertSame($mixedForm->id, $cashBoth->physical_plate_transmittal_id);
        $this->assertSame($mixedForm->id, $cashBoth->original_cr_transmittal_id);
        $this->assertEqualsCanonicalizing(['original_cr', 'physical_plate'], $mixedForm->documentsForRecord($cashBoth));
        $this->assertCount(2, $cashBoth->documentScopedForms()); // Step 1 + mixed follow-up (not duplicated!)

        // Financing vehicle gets ONLY physical_plate on the Dealer form; Original CR remains strictly for CNC:
        $this->assertSame(['physical_plate'], $mixedForm->documentsForRecord($financing));
        $this->assertNull($financing->original_cr_transmittal_id);

        // Forms index and unified vehicle show pages render 200 OK:
        $this->get(route('customer-transmittals.index', ['view' => 'forms']))
            ->assertOk()
            ->assertSee($mixedForm->reference());
        $this->get(route('lto.show', ['record' => $financing, 'section' => 'transmittal', 'transmittal_id' => $mixedForm->id]))
            ->assertOk()
            ->assertSee($mixedForm->reference());
        $this->get(route('lto.show', ['record' => $cashBoth, 'section' => 'transmittal', 'transmittal_id' => $mixedForm->id]))
            ->assertOk()
            ->assertSee($mixedForm->reference());
    }

    private function readyRecord(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY RS',
            'customer' => 'TRANSMITTAL CUSTOMER',
            'cs_no' => 'CT-'.Str::uuid(),
            'engine_no' => 'ENGINE-123',
            'chassis_no' => 'CHASSIS-123',
            'color' => 'WHITE',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => true,
            'transmittal_type' => 'Cash',
            'created_by' => $this->staff->id,
            'imported_closed_at' => now(),
            'imported_closed_by' => $this->staff->id,
        ], $overrides));

        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = 'imported-registration/'.$record->id.'/'.$type.'.pdf';
            Storage::disk('customer_transmittal_tests')->put($path, '%PDF-1.4 registered');
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => 'customer_transmittal_tests',
                'path' => $path,
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 20,
            ]);
        }

        return $record;
    }

    private function scan(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('signed-transmittal.pdf', "%PDF-1.4\nSigned transmittal");
    }
}
