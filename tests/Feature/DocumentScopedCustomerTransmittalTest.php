<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DocumentScopedCustomerTransmittalTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $dealer;

    private User $cnc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
    }

    #[DataProvider('documentPlans')]
    public function test_signed_transmittals_record_each_document_in_its_selected_step(
        int $balance,
        string $stepOneDestination,
        bool $includeOriginalCr,
        bool $includePhysicalPlate,
        array $expectedStepOneDocs,
        array $followUps,
    ): void {
        $record = $this->readyRecord($balance);
        if ($stepOneDestination === 'cnc' && count($followUps) === 2) {
            // Plate unavailable yet -> Step 2 Dealer OR/CR, Step 3 Dealer Plate
            $record->update(['has_physical_plate' => false]);
        } elseif ($balance === 0 && count($followUps) === 2) {
            // Defer second follow-up so Step 2 and Step 3 don't auto-merge at zero balance
            $record->update(['has_'.$followUps[1]['type'] => false]);
        }

        $primary = $this->prepareInitial($record, $includeOriginalCr, $includePhysicalPlate, $stepOneDestination);
        $this->assertTrue($primary->isDocumentScoped());
        $this->assertSame(1, $primary->stepNumber());
        $this->assertSame($stepOneDestination === 'cnc', $primary->isCncDestination());
        $this->assertSame($expectedStepOneDocs, $primary->document_plan['documents']);
        $this->assertSame([
            'received_or' => in_array('or', $expectedStepOneDocs, true),
            'received_cr_photocopy' => in_array('cr_copy', $expectedStepOneDocs, true),
            'received_cr' => in_array('original_cr', $expectedStepOneDocs, true),
            'received_plate' => in_array('physical_plate', $expectedStepOneDocs, true),
        ], CustomerTransmittal::formChecklist($primary->formVehicles()[0], $primary->type));
        $this->sign($primary);

        $dealerView = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $dealerView->assertSee('data-transmittal-receiving-step="1" data-destination="'.($stepOneDestination === 'cnc' ? 'CNC' : 'Dealer').'"', false);
        $this->assertSame(1 + count($followUps), substr_count($dealerView->getContent(), 'data-transmittal-receiving-step='));

        $previousForm = $primary;
        foreach ($followUps as $offset => $followUpSpec) {
            $this->confirmRecipient($record, $previousForm);
            if ($stepOneDestination === 'cnc' && $offset === 1) {
                $record->update(['has_physical_plate' => true]);
            } elseif ($balance === 0 && $offset === 1) {
                $record->update(['has_'.$followUpSpec['type'] => true]);
            }

            $followUp = $this->prepareFollowUp($record, $followUpSpec['type']);
            $this->assertTrue($followUp->isDocumentScoped());
            $this->assertSame($offset + 2, $followUp->stepNumber());
            $this->assertSame($followUpSpec['documents'], $followUp->document_plan['documents']);
            $this->assertSame($followUpSpec['destination'] === 'cnc', $followUp->isCncDestination());
            $this->assertSame([
                'received_or' => in_array('or', $followUpSpec['documents'], true),
                'received_cr_photocopy' => in_array('cr_copy', $followUpSpec['documents'], true),
                'received_cr' => in_array('original_cr', $followUpSpec['documents'], true),
                'received_plate' => in_array('physical_plate', $followUpSpec['documents'], true),
            ], CustomerTransmittal::formChecklist($followUp->formVehicles()[0], $followUp->type));
            $this->sign($followUp);
            $previousForm = $followUp;

            $recipient = $followUpSpec['destination'] === 'cnc' ? $this->cnc : $this->dealer;
            $otherPortal = $followUpSpec['destination'] === 'cnc' ? $this->dealer : $this->cnc;
            $this->actingAs($recipient)->get(route('customer-transmittals.show', $followUp))->assertOk();
            $this->get(route('customer-transmittals.preview', $followUp))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->actingAs($otherPortal)->get(route('customer-transmittals.show', $followUp))->assertNotFound();
            $this->get(route('customer-transmittals.preview', $followUp))->assertNotFound();
        }

        $this->confirmRecipient($record, $previousForm);
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $this->assertTrue(app(LtoRequestWorkflow::class)->completedTransitUnits(LtoRecord::query()->whereKey($record->id))->exists());

        $this->assertDatabaseCount('customer_transmittals', 1 + count($followUps));
        $this->actingAs($this->staff)->get(route('customer-transmittals.show', $primary))->assertOk()
            ->assertSee('data-transmittal-document-step="'.(1 + count($followUps)).'"', false)
            ->assertDontSee('data-transmittal-document-step="'.(2 + count($followUps)).'"', false);
    }

    public static function documentPlans(): array
    {
        return [
            'one step (no outstanding, all documents + plate)' => [
                0, 'dealer', true, true,
                ['or', 'cr_copy', 'original_cr', 'physical_plate'],
                [],
            ],
            'two steps (no outstanding, deferred original CR to Dealer)' => [
                0, 'dealer', false, true,
                ['or', 'cr_copy', 'physical_plate'],
                [['type' => 'original_cr', 'destination' => 'dealer', 'documents' => ['original_cr']]],
            ],
            'two steps (no outstanding, deferred plate to Dealer)' => [
                0, 'dealer', true, false,
                ['or', 'cr_copy', 'original_cr'],
                [['type' => 'physical_plate', 'destination' => 'dealer', 'documents' => ['physical_plate']]],
            ],
            'two steps (outstanding, Dealer first OR/CR/Plate then CNC Original CR)' => [
                26000, 'dealer', false, true,
                ['or', 'cr_copy', 'physical_plate'],
                [['type' => 'original_cr', 'destination' => 'cnc', 'documents' => ['original_cr']]],
            ],
            'three steps (no outstanding, Original CR before Plate, all Dealer)' => [
                0, 'dealer', false, false,
                ['or', 'cr_copy'],
                [
                    ['type' => 'original_cr', 'destination' => 'dealer', 'documents' => ['original_cr']],
                    ['type' => 'physical_plate', 'destination' => 'dealer', 'documents' => ['physical_plate']],
                ],
            ],
            'three steps (no outstanding, Plate before Original CR, all Dealer)' => [
                0, 'dealer', false, false,
                ['or', 'cr_copy'],
                [
                    ['type' => 'physical_plate', 'destination' => 'dealer', 'documents' => ['physical_plate']],
                    ['type' => 'original_cr', 'destination' => 'dealer', 'documents' => ['original_cr']],
                ],
            ],
            'three steps (outstanding, Dealer OR/CR then Dealer Plate then CNC Original CR last)' => [
                26000, 'dealer', false, false,
                ['or', 'cr_copy'],
                [
                    ['type' => 'physical_plate', 'destination' => 'dealer', 'documents' => ['physical_plate']],
                    ['type' => 'original_cr', 'destination' => 'cnc', 'documents' => ['original_cr']],
                ],
            ],
        ];
    }

    public function test_configure_preview_defaults_to_two_steps_without_step_three_when_all_documents_and_plate_exist_with_balance(): void
    {
        $record = $this->readyRecord(26000);

        // Step 1 always goes to Dealer first (OR + CR Copy + Physical Plate); Step 2 (final) is CNC Original CR (NO Step 3!).
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id], 'type' => 'cash', 'configure' => true,
        ]))->assertOk()
            ->assertViewHas('stepDestination', 'dealer')
            ->assertViewHas('includeOriginalCr', false)
            ->assertViewHas('includePhysicalPlate', true)
            ->assertViewHas('canPrioritizeCnc', false);

        // CNC cannot be prioritized as Step 1.
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id], 'type' => 'financing', 'configure' => true,
        ]))->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertSessionHas('error');

        $dealerFirst = $this->prepareInitial($record, false, true, 'dealer');
        $this->actingAs($this->staff)->get(route('customer-transmittals.show', $dealerFirst))->assertOk()
            ->assertSee('rfp-registration-files--two-step', false)
            ->assertSee('data-transmittal-document-step="1"', false)
            ->assertSee('data-transmittal-document-step="2"', false)
            ->assertDontSee('data-transmittal-document-step="3"', false);
        $this->sign($dealerFirst);
        $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk()
            ->assertSee('Two-step Transmittal')
            ->assertSee('data-transmittal-receiving-step="1" data-destination="Dealer"', false)
            ->assertSee('data-transmittal-receiving-step="2" data-destination="CNC"', false)
            ->assertDontSee('data-transmittal-receiving-step="3"', false);
    }

    public function test_zero_balance_complete_vehicle_is_always_one_step_dealer_and_rejects_cnc(): void
    {
        $record = $this->readyRecord(0);

        $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$record->id], 'configure' => true,
        ]))->assertOk()
            ->assertViewHas('stepDestination', 'dealer')
            ->assertViewHas('includeOriginalCr', true)
            ->assertViewHas('includePhysicalPlate', true)
            ->assertViewHas('canPrioritizeCnc', false);

        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => 'cnc',
            'include_original_cr' => true,
            'include_physical_plate' => false,
        ])->assertUnprocessable();

        $oneStep = $this->prepareInitial($record, true, true, 'dealer');
        $this->actingAs($this->staff)->get(route('customer-transmittals.show', $oneStep))->assertOk()
            ->assertSee('rfp-registration-files--single', false)
            ->assertSee('data-transmittal-document-step="1"', false)
            ->assertDontSee('data-transmittal-document-step="2"', false)
            ->assertDontSee('data-transmittal-document-step="3"', false);
    }

    public function test_follow_ups_require_the_prior_scan_and_receipt_before_the_next_step(): void
    {
        $record = $this->readyRecord(26000);
        $primary = $this->prepareInitial($record, false, false, 'dealer');

        $this->assertFollowUpRejected($record, 'original_cr');
        $this->assertFollowUpRejected($record, 'physical_plate');
        $this->sign($primary);

        $this->assertFollowUpRejected($record, 'original_cr');
        $this->assertFollowUpRejected($record, 'physical_plate');
        $this->actingAs($this->dealer)->get(route('lto.show', ['record' => $record, 'transmittal_stage' => 'or_cr']))->assertOk()
            ->assertSee('Three-step Transmittal')->assertSee('Dealer must save the received items for Step 1.')
            ->assertSee('data-transmittal-receiving-step="2" data-destination="Dealer"', false)
            ->assertSee('data-transmittal-receiving-step="3" data-destination="CNC"', false)
            ->assertDontSee('data-transmittal-stage-link="plate"', false);
        $this->confirmRecipient($record, $primary);

        // After Step 1 is confirmed, Step 2 is always Physical Plate (Dealer), while Step 3 (Original CR · CNC)
        // stays strictly locked with no button until Step 2 completes.
        $showUrl = route('customer-transmittals.show', $primary);
        $stepTwoReadyPage = $this->actingAs($this->staff)->get($showUrl)->assertOk()
            ->assertSee('Prepare Physical Plate Form')
            ->assertDontSee('Prepare Original CR Form')
            ->assertSee('LTO must upload the signed scan for Step 2.')
            ->assertDontSee(route('customer-transmittals.undo', $primary));
        $domCheck = new DOMDocument;
        $domCheck->loadHTML($stepTwoReadyPage->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpathCheck = new DOMXPath($domCheck);
        $this->assertSame(0, $xpathCheck->query('//*[@data-transmittal-document-step="3"]//a[@data-prepare-document-transmittal]')->length);
        $this->assertSame(0, $xpathCheck->query('//*[@data-transmittal-document-step="3"]//button')->length);
        $this->assertFollowUpRejected($record, 'original_cr');

        $previewUrl = route('customer-transmittals.create', ['configure' => true, 'record_ids' => [$record->id]]);
        $dealerPreview = $this->actingAs($this->staff)->get($previewUrl)->assertOk()->assertViewHas('stepNumber', 2);
        preg_match_all('/data-preview-doc="([^"]+)"[^>]*>(Yes|No)<\/td>/', $dealerPreview->getContent(), $dealerCells, PREG_SET_ORDER);
        $this->assertSame(['received_or' => 'Yes', 'received_cr' => 'No', 'received_cr_photocopy' => 'Yes', 'received_plate' => 'Yes'], array_column($dealerCells, 2, 1));

        $workflow = app(CustomerTransmittalWorkflow::class);
        $this->assertTrue($workflow->eligiblePhysicalPlateUnits(LtoRecord::query()->whereKey($record->id), $this->staff)->exists());
        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->assertSame(2, $plate->stepNumber());
        $this->assertFollowUpRejected($record, 'original_cr');
        $this->actingAs($this->dealer)->post(route('lto.receipt-confirmation.undo', $record), [
            'transmittal_stage' => 'or_cr', 'password' => 'password',
        ])->assertConflict();

        // A follow-up prepared under the earlier rules must still pass the upload guard.
        $stages = $record->fresh()->dealer_receiving_stages;
        $record->update(['dealer_receiving_stages' => null, 'dealer_receipt_saved_at' => null]);
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.upload', $plate), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed transmittal'),
        ])->assertUnprocessable()->assertJsonValidationErrors('document');
        $record->update(['dealer_receiving_stages' => $stages, 'dealer_receipt_saved_at' => now()]);
        $this->assertFollowUpRejected($record, 'original_cr');
        $this->assertFollowUpRejected($record, 'physical_plate');
        $this->assertDatabaseCount('customer_transmittals', 2);

        $this->sign($plate);
        $this->assertFollowUpRejected($record, 'original_cr');
        $this->assertFollowUpRejected($record, 'physical_plate');
        $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-transmittal-stage-link="plate"', false);
        $this->confirmRecipient($record, $plate);

        $cncPreview = $this->actingAs($this->staff)->get($previewUrl)->assertOk()->assertViewHas('stepNumber', 3);
        preg_match_all('/data-preview-doc="([^"]+)"[^>]*>(Yes|No)<\/td>/', $cncPreview->getContent(), $cncCells, PREG_SET_ORDER);
        $this->assertSame(['received_or' => 'No', 'received_cr' => 'Yes', 'received_cr_photocopy' => 'No', 'received_plate' => 'No'], array_column($cncCells, 2, 1));

        $originalCr = $this->prepareFollowUp($record, 'original_cr');
        $this->assertSame(3, $originalCr->stepNumber());
        $this->assertTrue($originalCr->isCncDestination());
        $this->sign($originalCr);
        $this->confirmRecipient($record, $originalCr);
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
    }

    public function test_all_documents_in_one_form_require_zero_outstanding_balance(): void
    {
        $record = $this->readyRecord(26000);

        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => 'dealer',
            'include_original_cr' => true,
            'include_physical_plate' => true,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('customer_transmittals', 0);
        $this->assertNull($record->fresh()->customer_transmittal_id);
    }

    public function test_deferred_document_availability_does_not_change_the_prepared_step_one(): void
    {
        $record = $this->readyRecord(26000);
        $record->update([
            'has_original_cr' => false, 'original_cr_confirmed_at' => null, 'original_cr_confirmed_by' => null,
            'has_physical_plate' => false,
        ]);

        $primary = $this->prepareInitial($record, false, false, 'dealer');
        $this->assertFollowUpRejected($record, 'original_cr');
        $this->patchJson(route('lto.original-cr.update', $record), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk();
        $this->sign($primary);
        $this->assertFollowUpRejected($record, 'physical_plate');
        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();

        $this->confirmRecipient($record, $primary);
        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->sign($plate);
        $this->confirmRecipient($record, $plate);
        $this->sign($this->prepareFollowUp($record, 'original_cr'));
        $this->assertFalse($primary->fresh()->includesDocument('original_cr'));
        $this->assertFalse($primary->fresh()->includesDocument('physical_plate'));
    }

    public function test_only_the_latest_unacknowledged_upload_can_be_undone(): void
    {
        $record = $this->readyRecord(26000);
        $primary = $this->prepareInitial($record, false, false, 'dealer');
        $this->sign($primary);
        $this->confirmRecipient($record, $primary);
        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->sign($plate);
        $this->confirmRecipient($record, $plate);
        $originalCr = $this->prepareFollowUp($record, 'original_cr');
        $this->sign($originalCr);

        foreach ([$primary, $plate] as $form) {
            $this->postJson(route('customer-transmittals.undo', $form))
                ->assertUnprocessable()->assertJsonValidationErrors('document');
            $this->assertTrue($form->fresh()->isTransmitted());
        }

        $this->post(route('customer-transmittals.undo', $originalCr))->assertSessionHasNoErrors();
        $this->assertFalse($originalCr->fresh()->isTransmitted());
        $this->sign($originalCr->fresh());
    }

    public function test_an_existing_unsigned_form_can_be_updated_to_start_a_three_step_flow(): void
    {
        $record = $this->readyRecord(26000);
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', ['record_ids' => [$record->id], 'type' => 'cash', 'configure' => true, 'edit' => true]))
            ->assertOk()->assertSee('data-rfp-mode="preview"', false)
            ->assertViewHas('stepDestination', 'dealer')
            ->assertViewHas('includeOriginalCr', false)->assertViewHas('includePhysicalPlate', true);
        $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => 'financing',
        ])->assertSessionHasNoErrors();
        $primary = $record->fresh()->customerTransmittal;
        $this->assertFalse($primary->isDocumentScoped());

        $this->get(route('customer-transmittals.show', $primary))->assertOk()
            ->assertDontSee('Update Step 1 Documents and Form');
        $this->post(route('customer-transmittals.refresh', $primary), [
            'step_destination' => 'dealer',
            'include_original_cr' => false,
            'include_physical_plate' => false,
        ])->assertSessionHasNoErrors()->assertRedirect(route('customer-transmittals.show', $primary));

        $primary->refresh();
        $this->assertTrue($primary->isDocumentScoped());
        $this->assertSame(1, $primary->stepNumber());
        $this->assertTrue($primary->includesDocument('cr_copy'));
        $this->assertFalse($primary->includesDocument('physical_plate'));
        $this->assertFalse($primary->includesDocument('original_cr'));

        $cards = ['data-transmittal-document-step="1"', 'data-transmittal-document-step="2"', 'data-transmittal-document-step="3"'];
        $showUrl = route('customer-transmittals.show', $primary);
        $this->get($showUrl)->assertOk()
            ->assertSee('rfp-registration-files--three-step', false)
            ->assertSeeInOrder($cards, false)
            ->assertSee('<span class="transmittal-step-label">Step 3 · CNC</span>', false)
            ->assertSee('LTO must upload the signed scan for Step 1.')
            ->assertDontSee('data-prepare-document-transmittal', false);

        $this->sign($primary);
        $this->get($showUrl)->assertOk()->assertSee('Dealer must save the received items for Step 1.');
        $this->confirmRecipient($record, $primary);
        $this->actingAs($this->staff);
        $response = $this->get($showUrl)->assertOk()
            ->assertSeeInOrder([$cards[1], 'Prepare Physical Plate Form', $cards[2], 'LTO must upload the signed scan for Step 2.'], false)
            ->assertDontSee('Prepare Original CR Form')
            ->assertDontSee(route('customer-transmittals.undo', $primary));
        $this->assertSame(1, substr_count($response->getContent(), $cards[1]));

        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->assertSame(2, $plate->stepNumber());
        $this->get(route('customer-transmittals.show', $plate))->assertOk()
            ->assertSeeInOrder([$cards[0], $cards[1], 'action="'.route('customer-transmittals.upload', $plate).'"', $cards[2]], false)
            ->assertSee('LTO must upload the signed scan for Step 2.');
    }

    public function test_locked_step_three_displays_cnc_when_the_batch_has_both_recipients(): void
    {
        $financed = $this->readyRecord(26000);
        $paidOff = $this->readyRecord(26000);

        $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$financed->id, $paidOff->id],
            'step_destination' => 'dealer',
            'include_original_cr' => false,
            'include_physical_plate' => false,
        ])->assertSessionHasNoErrors();

        $paidOff->update(['outstanding_balance' => 0, 'has_original_cr' => false]);

        $this->get(route('customer-transmittals.show', $financed->fresh()->customerTransmittal))->assertOk()
            ->assertSee('rfp-registration-files--three-step', false)
            ->assertSee('<span class="transmittal-step-label">Step 3 · CNC / Dealer</span>', false);
    }

    public function test_confirmed_original_cr_and_plate_are_combined_in_dealer_step_two_when_balance_is_zero(): void
    {
        $record = $this->readyRecord(0);
        $record->update(['has_physical_plate' => false]);
        $primary = $this->prepareInitial($record, false, false, 'dealer');
        $this->sign($primary);
        $this->confirmRecipient($record, $primary);
        $this->actingAs($this->staff);

        $showUrl = route('customer-transmittals.show', $primary);
        $this->get($showUrl)->assertOk()->assertSee('Prepare Original CR Form');
        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();

        $this->get($showUrl)->assertOk()
            ->assertSee('rfp-registration-files--two-step', false)
            ->assertSee('Prepare Original CR + Physical Plate Form')
            ->assertDontSee('data-transmittal-document-step="3"', false);
        $this->assertFollowUpRejected($record, 'original_cr');
        $combined = $this->prepareFollowUp($record, 'physical_plate');
        $this->assertSame(['step' => 2, 'destination' => 'dealer', 'documents' => ['original_cr', 'physical_plate']], $combined->document_plan);
        $this->assertFalse($combined->isCncDestination());
        $this->sign($combined);
        $this->assertFollowUpRejected($record, 'original_cr');

        $this->actingAs($this->cnc)->get(route('customer-transmittals.preview', $combined))->assertNotFound();
        $this->actingAs($this->dealer)->get(route('customer-transmittals.preview', $combined))->assertOk();
        $receiptUrl = route('lto.receipt-confirmation.update', $record);
        $this->get(route('lto.show', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk()
            ->assertSee('Two-step Transmittal')->assertSee('Original CR + Physical Plate')
            ->assertDontSee('data-transmittal-receiving-step="3"', false);
        $this->assertTrue($record->fresh()->dealerOrCrReceiptComplete());
        $this->assertFalse($record->fresh()->hasCompletedTransmittal());

        $this->uploadDealerReceipt($record, 'plate');
        $this->patch($receiptUrl, [
            'transmittal_stage' => 'plate', 'received_or' => false, 'received_cr' => true, 'received_plate' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $this->assertTrue(app(LtoRequestWorkflow::class)->completedTransitUnits(LtoRecord::query()->whereKey($record->id))->exists());
    }

    public function test_cnc_can_confirm_only_a_signed_original_cr_sent_to_cnc(): void
    {
        $record = $this->readyRecord(26000);
        $dealerOnlyRecord = $this->readyRecord(0);
        $primary = $this->prepareInitial($record, false, true, 'dealer');
        $this->sign($primary);
        $this->confirmRecipient($record, $primary);
        $this->sign($this->prepareInitial($dealerOnlyRecord, true, true, 'dealer'));
        $originalCr = $this->prepareFollowUp($record, 'original_cr');

        $url = route('lto.bank-transmittal.update', $record);
        $batchUrl = route('customer-transmittals.bank-transmittal.batch');
        $confirmed = ['completed' => true, 'confirmed' => true];
        $this->actingAs($this->cnc)->patchJson($url, $confirmed)->assertUnprocessable();
        $this->patchJson($batchUrl, [...$confirmed, 'record_ids' => [$record->id]])->assertUnprocessable();

        $this->sign($originalCr);
        $this->actingAs($this->cnc)->patchJson($url, $confirmed)->assertOk()->assertJsonPath('completed', true);
        $this->assertTrue($record->fresh()->hasBankTransmittalCompleted());
        $this->patchJson($batchUrl, ['record_ids' => [$record->id], 'completed' => false, 'confirmed' => true])
            ->assertOk()->assertJsonPath('completed', false);
        $this->assertFalse($record->fresh()->hasBankTransmittalCompleted());

        $this->patchJson($batchUrl, [...$confirmed, 'record_ids' => [$record->id, $dealerOnlyRecord->id]])->assertUnprocessable();
        $this->assertFalse($record->fresh()->hasBankTransmittalCompleted());
        $this->assertFalse($dealerOnlyRecord->fresh()->hasBankTransmittalCompleted());
        $this->patchJson($batchUrl, [...$confirmed, 'record_ids' => [$record->id]])->assertOk();
        $this->assertTrue($record->fresh()->hasBankTransmittalCompleted());
    }

    public function test_dealer_receives_only_the_documents_on_each_signed_dealer_form(): void
    {
        $record = $this->readyRecord(26000);
        $this->sign($this->prepareInitial($record, false, false, 'dealer'));

        $url = route('lto.receipt-confirmation.update', $record);
        $orCrCopy = ['transmittal_stage' => 'or_cr', 'received_or' => true, 'received_cr_photocopy' => true, 'received_plate' => false];
        $this->uploadDealerReceipt($record, 'or_cr');
        $showUrl = route('lto.show', $record).'#dealer-receipt-confirmation';
        $page = $this->get($showUrl)->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $card = '//*[@data-dealer-step="1"]';
        $this->assertStringContainsString('is-readonly', $xpath->evaluate("string($card/@class)"));
        $this->assertStringNotContainsString('is-unlocked', $xpath->evaluate("string($card/@class)"));
        $this->assertSame(4, $xpath->query("$card//input[@type='checkbox']")->length);
        $this->assertSame(2, $xpath->query("$card//input[@type='checkbox' and @checked and @disabled]")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_or' and @checked and @disabled and @data-stage-item='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr_photocopy' and @checked and @disabled and @data-stage-item='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr' and not(@checked) and @disabled]")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_plate' and not(@checked) and @disabled]")->length);
        $this->assertSame(0, $xpath->query("$card//input[@name='receipt_remarks']")->length);
        $this->patchJson($url, [...$orCrCopy, 'received_cr' => true])->assertUnprocessable();
        $this->patch($url, [...$orCrCopy, 'received_cr' => false])->assertSessionHasNoErrors();
        $this->assertNotNull($record->fresh()->dealer_received_or_at);
        $this->assertNull($record->fresh()->dealer_received_cr_at);

        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->sign($plate);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertFalse($record->fresh()->hasCompletedTransmittal());
        $this->assertFalse($workflow->completedTransitUnits(LtoRecord::query()->whereKey($record->id))->exists());

        $this->uploadDealerReceipt($record, 'plate');
        $page = $this->actingAs($this->dealer)->get($showUrl)->assertOk()
            ->assertDontSee('dealer-plate-followup-banner', false);
        $dom->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        // Step 2 (Physical Plate): OR and CR Photocopy received in Step 1 stay checked, Physical Plate is checked,
        // while CR Original Copy (Step 3 CNC) remains unchecked for Dealer; hidden inputs still submit only Step 2.
        $this->assertSame(4, $xpath->query("$card//input[@type='checkbox']")->length);
        $this->assertSame(3, $xpath->query("$card//input[@type='checkbox' and @checked and @disabled]")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_plate' and @checked and @disabled and @data-stage-item='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_or' and @checked and @disabled and @data-prior-received='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr_photocopy' and @checked and @disabled and @data-prior-received='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr' and not(@checked) and @disabled]")->length);
        $payload = [];
        foreach ($xpath->query("$card//input[@type='hidden']") as $field) {
            $payload[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        $this->assertSame('plate', $payload['transmittal_stage']);
        $this->assertSame('1', $payload['received_plate']);
        $this->assertSame('0', $payload['received_or']);
        $this->assertSame('0', $payload['received_cr_photocopy']);
        $this->assertSame('0', $payload['received_cr']);
        $this->patch($url, $payload)->assertSessionHasNoErrors();
        $this->assertNotNull($record->fresh()->dealer_received_or_at);
        $this->assertNotNull($record->fresh()->dealer_received_plate_at);
        $this->assertNull($record->fresh()->dealer_received_cr_at);
        $this->assertFalse($record->fresh()->hasCompletedTransmittal());

        $originalCr = $this->prepareFollowUp($record, 'original_cr');
        $this->assertSame(3, $originalCr->stepNumber());
        $this->sign($originalCr);
        $this->confirmRecipient($record, $originalCr);

        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $this->assertTrue($workflow->completedTransitUnits(LtoRecord::query()->whereKey($record->id))->exists());
    }

    #[TestWith([0, false])]
    #[TestWith([0, true])]
    #[TestWith([26000, false])]
    public function test_dealer_dashboard_counts_each_signed_stage_until_customer_receipt_is_saved(int $balance, bool $deferOriginalCr): void
    {
        $record = $this->readyRecord($balance);
        $record->update(['has_physical_plate' => false]);
        if ($deferOriginalCr) {
            $record->update(['has_original_cr' => false, 'original_cr_confirmed_at' => null, 'original_cr_confirmed_by' => null]);
        }
        $orCr = $this->prepareInitial($record, $balance === 0 && ! $deferOriginalCr, false, 'dealer');
        $this->assertDealerTransmittalCards($record, 'lto_pending');

        $this->sign($orCr);
        $this->assertDealerTransmittalCards($record, 'lto_transmitted', 'pending_transit');
        $this->confirmRecipient($record, $orCr);
        $this->assertDealerTransmittalCards($record, 'lto_pending');

        $this->actingAs($this->staff)->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();
        $plate = $this->prepareFollowUp($record, 'physical_plate');
        $this->assertDealerTransmittalCards($record, 'lto_pending');
        $this->sign($plate);
        $this->assertDealerTransmittalCards($record, 'lto_transmitted', 'pending_transit');
        $this->confirmRecipient($record, $plate);

        if ($deferOriginalCr) {
            $this->assertDealerTransmittalCards($record, 'lto_pending');
            $this->actingAs($this->staff)->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true, 'original_cr_confirmed' => true,
            ])->assertOk();
            $originalCr = $this->prepareFollowUp($record, 'original_cr');
            $this->sign($originalCr);
            $this->assertDealerTransmittalCards($record, 'lto_transmitted', 'pending_transit');
            $this->confirmRecipient($record, $originalCr);
        }
        $this->assertDealerTransmittalCards($record, 'lto_transmitted', 'transmitted');

        if ($balance > 0) {
            $this->sign($this->prepareFollowUp($record, 'original_cr'));
            $this->assertDealerTransmittalCards($record, 'lto_transmitted', 'transmitted');
        }
    }

    public function test_dealer_dashboard_completes_financed_vehicles_in_mixed_batches_independently_of_cnc(): void
    {
        $cash = $this->readyRecord(0);
        $financed = $this->readyRecord(26000);

        $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$cash->id, $financed->id],
            'step_destination' => 'dealer',
            'include_original_cr' => true,
            'include_physical_plate' => true,
        ])->assertSessionHasNoErrors();

        $dealerForm = $financed->fresh()->customerTransmittal;
        $this->sign($dealerForm);
        $this->assertTrue($dealerForm->includesDocumentFor('original_cr', $cash));
        $this->assertFalse($dealerForm->includesDocumentFor('original_cr', $financed));
        $this->actingAs($this->dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 2)->assertViewHas('transmittedCount', 0);

        $this->confirmRecipient($financed, $dealerForm);
        $this->assertNull($financed->fresh()->dealer_received_cr_at);
        $this->assertNull($financed->fresh()->original_cr_transmittal_id);
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 1)
            ->assertViewHas('completedVehicleCount', 1);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$cash->id]);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$financed->id]);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Transmitted', $workflow->vehicleDisplayStatus($financed->fresh(), $this->dealer));

        $this->confirmRecipient($cash, $dealerForm);
        $cncForm = $this->prepareFollowUp($financed, 'original_cr');
        $this->sign($cncForm);
        $this->assertNull($financed->fresh()->bank_transmittal_completed_at);
        $this->assertSame(LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC, $workflow->vehicleDisplayStatus($financed->fresh(), $this->cnc));
        $this->assertSame('Transmitted', $dealerForm->fresh()->displayStatus($this->dealer));
        $this->actingAs($this->dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 2);

        $this->confirmRecipient($financed, $cncForm);
        $this->actingAs($this->dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 2);
    }

    public function test_cnc_is_always_last_and_cannot_be_prepared_before_dealer_steps(): void
    {
        $record = $this->readyRecord(26000);
        $this->assertCncTransmittalsFromLto();

        // CNC is rejected as Step 1.
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => 'cnc',
            'include_original_cr' => true,
            'include_physical_plate' => false,
        ])->assertUnprocessable();

        // In a 3-step flow, Step 1 is Dealer OR + CR Copy, Step 2 MUST be Dealer Physical Plate,
        // and CNC Original CR is rejected until Step 2 is completed.
        $stepOne = $this->prepareInitial($record, false, false, 'dealer');
        $this->sign($stepOne);
        $this->confirmRecipient($record, $stepOne);
        $this->assertFollowUpRejected($record, 'original_cr');

        $stepTwo = $this->prepareFollowUp($record, 'physical_plate');
        $this->assertSame(['step' => 2, 'destination' => 'dealer', 'documents' => ['physical_plate']], $stepTwo->document_plan);
        $this->sign($stepTwo);
        $this->assertCncTransmittalsFromLto();
        $this->assertFollowUpRejected($record, 'original_cr');
        $this->confirmRecipient($record, $stepTwo);

        $stepThree = $this->prepareFollowUp($record, 'original_cr');
        $this->assertSame(['step' => 3, 'destination' => 'cnc', 'documents' => ['original_cr']], $stepThree->document_plan);
        $this->assertCncTransmittalsFromLto($record);
        $this->sign($stepThree);
        $this->assertNull($record->fresh()->bank_transmittal_completed_at);
        $this->assertCncTransmittalsFromLto(completed: $record);
        $this->confirmRecipient($record, $stepThree);
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $this->assertCncTransmittalsFromLto(completed: $record);

        $this->patchJson(route('lto.bank-transmittal.update', $record), [
            'completed' => false, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', false);
        $this->assertCncTransmittalsFromLto(completed: $record);

        $this->actingAs($this->staff)->post(route('customer-transmittals.undo', $stepThree))->assertSessionHasNoErrors();
        $this->assertCncTransmittalsFromLto($record);
    }

    public function test_or_cr_with_confirmed_physical_plate_is_a_two_step_transmittal_with_original_cr_as_step_two(): void
    {
        foreach ([0 => 'Dealer', 26000 => 'CNC'] as $balance => $stepTwoDestination) {
            $record = $this->readyRecord($balance);
            $record->update(['has_original_cr' => false, 'original_cr_confirmed_at' => null, 'original_cr_confirmed_by' => null, 'has_physical_plate' => true]);

            $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
                'record_ids' => [$record->id], 'type' => 'cash', 'configure' => true,
            ]))->assertOk()
                ->assertViewHas('stepDestination', 'dealer')
                ->assertViewHas('includeOriginalCr', false)
                ->assertViewHas('includePhysicalPlate', true)
                ->assertViewHas('header', 'Transmittal OR + CR Copy + Physical Plate - Dealer');

            $primary = $this->prepareInitial($record, false, true, 'dealer');
            $this->assertSame(['step' => 1, 'destination' => 'dealer', 'documents' => ['or', 'cr_copy', 'physical_plate']], $primary->document_plan);

            $this->actingAs($this->staff)->get(route('customer-transmittals.show', $primary))->assertOk()
                ->assertSee('rfp-registration-files--two-step', false)
                ->assertSee('data-transmittal-document-step="1"', false)
                ->assertSee('data-transmittal-document-step="2"', false)
                ->assertDontSee('data-transmittal-document-step="3"', false);

            $this->sign($primary);
            $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk()
                ->assertSee('Two-step Transmittal')
                ->assertSee('data-transmittal-receiving-step="1" data-destination="Dealer"', false)
                ->assertSee('data-transmittal-receiving-step="2" data-destination="'.$stepTwoDestination.'"', false)
                ->assertDontSee('data-transmittal-receiving-step="3"', false);

            $this->confirmRecipient($record, $primary);
            $this->actingAs($this->staff)->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true, 'original_cr_confirmed' => true,
            ])->assertOk();

            $stepTwo = $this->prepareFollowUp($record, 'original_cr');
            $this->assertSame(2, $stepTwo->stepNumber());
            $this->assertSame($stepTwoDestination === 'CNC', $stepTwo->isCncDestination());
            $this->assertCncTransmittalsFromLto($stepTwo->isCncDestination() ? $record : null);
            $this->sign($stepTwo);
            $this->assertCncTransmittalsFromLto(completed: $stepTwo->isCncDestination() ? $record : null);
            $this->confirmRecipient($record, $stepTwo);
            $this->assertTrue($record->fresh()->hasCompletedTransmittal());
            $this->assertCncTransmittalsFromLto(completed: $stepTwo->isCncDestination() ? $record : null);
        }

        // Zero-balance 2-step (Step 1: OR + CR Copy + Original CR -> Step 2: Physical Plate) carries forward
        // previously received items as checked in Step 2 and never renders dealer-plate-followup-banner.
        $zeroPlateSecond = $this->readyRecord(0);
        $zeroPlateSecond->update(['has_physical_plate' => false]);
        $stepOne = $this->prepareInitial($zeroPlateSecond, true, false, 'dealer');
        $this->sign($stepOne);
        $this->confirmRecipient($zeroPlateSecond, $stepOne);
        $zeroPlateSecond->update(['has_physical_plate' => true]);
        $stepTwo = $this->prepareFollowUp($zeroPlateSecond, 'physical_plate');
        $this->sign($stepTwo);

        $page = $this->actingAs($this->dealer)->get(route('lto.show', $zeroPlateSecond))->assertOk()
            ->assertDontSee('dealer-plate-followup-banner', false)
            ->assertDontSee('data-plate-followup-banner', false);
        $dom = new DOMDocument;
        @$dom->loadHTML($page->getContent());
        $xpath = new DOMXPath($dom);
        $card = '//*[@data-dealer-step="1"]';
        $this->assertSame(4, $xpath->query("$card//input[@type='checkbox' and @checked and @disabled]")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_or' and @checked and @data-prior-received='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr_photocopy' and @checked and @data-prior-received='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_cr' and @checked and @data-prior-received='true']")->length);
        $this->assertSame(1, $xpath->query("$card//input[@name='received_plate' and @checked and @data-stage-item='true']")->length);
        $this->confirmRecipient($zeroPlateSecond, $stepTwo);
        $this->assertTrue($zeroPlateSecond->fresh()->hasCompletedTransmittal());
    }

    public function test_transmittal_index_table_exposes_and_groups_ready_follow_ups_with_balance_and_step_conditions(): void
    {
        // Two-step with outstanding balance: Step 1 (OR + CR Copy + Physical Plate -> Dealer) confirmed, Step 2 (Original CR -> CNC) ready.
        $cncStepTwoA = $this->readyRecord(26000);
        $cncStepTwoB = $this->readyRecord(54000);
        foreach ([$cncStepTwoA, $cncStepTwoB] as $record) {
            $stepOne = $this->prepareInitial($record, false, true, 'dealer');
            $this->sign($stepOne);
            $this->confirmRecipient($record, $stepOne);
        }

        // Two-step with NO outstanding balance: Step 1 (OR + CR Copy + Physical Plate -> Dealer) confirmed, Step 2 (Original CR -> Dealer) ready.
        $dealerStepTwoA = $this->readyRecord(0);
        $dealerStepTwoB = $this->readyRecord(0);
        foreach ([$dealerStepTwoA, $dealerStepTwoB] as $record) {
            $record->update(['has_original_cr' => false, 'original_cr_confirmed_at' => null, 'original_cr_confirmed_by' => null]);
            $stepOne = $this->prepareInitial($record, false, true, 'dealer');
            $this->sign($stepOne);
            $this->confirmRecipient($record, $stepOne);
            $record->update(['has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $this->staff->id]);
        }

        // Three-step with outstanding balance after Step 1 (OR+CR): Step 2 is ALWAYS Physical Plate (Dealer), never CNC.
        $threeStepPlateReady = $this->readyRecord(35000);
        $threeStepOne = $this->prepareInitial($threeStepPlateReady, false, false, 'dealer');
        $this->sign($threeStepOne);
        $this->confirmRecipient($threeStepPlateReady, $threeStepOne);

        // Three-step with outstanding balance after Step 2 (Physical Plate) confirmed: Step 3 (final) Original CR -> CNC is ready.
        $threeStepCncFinal = $this->readyRecord(42000);
        $ts1 = $this->prepareInitial($threeStepCncFinal, false, false, 'dealer');
        $this->sign($ts1);
        $this->confirmRecipient($threeStepCncFinal, $ts1);
        $ts2 = $this->prepareFollowUp($threeStepCncFinal, 'physical_plate');
        $this->sign($ts2);
        $this->confirmRecipient($threeStepCncFinal, $ts2);

        // Locked vehicle: Step 1 uploaded but Dealer has NOT confirmed receipt yet -> must NOT be selectable in table.
        $lockedRecord = $this->readyRecord(28000);
        $lockedStepOne = $this->prepareInitial($lockedRecord, false, true, 'dealer');
        $this->sign($lockedStepOne);

        // Unprepared Step 1 vehicles (zero balance vs. outstanding balance).
        $stepOneZero = $this->readyRecord(0);
        $stepOneBal = $this->readyRecord(19000);

        $index = $this->actingAs($this->staff)->get(route('customer-transmittals.index'))->assertOk();
        $dom = new DOMDocument;
        @$dom->loadHTML($index->getContent());
        $xpath = new DOMXPath($dom);

        // Ready follow-up rows expose selectable checkboxes with data-ready-follow-ups and row prepare links.
        foreach ([$cncStepTwoA, $cncStepTwoB] as $record) {
            $box = $xpath->query('//*[@id="transmittal-unit-'.$record->id.'"]//input[@data-transmittal-unit-box]')->item(0);
            $this->assertNotNull($box);
            $this->assertSame('follow_up', $box->getAttribute('data-transmittal-stage'));
            $this->assertSame('original_cr', $box->getAttribute('data-transmittal-type'));
            $this->assertSame('cnc', $box->getAttribute('data-transmittal-destination'));
            $plans = json_decode($box->getAttribute('data-ready-follow-ups'), true);
            $this->assertSame(2, $plans['original_cr']['step']);
            $this->assertSame('cnc', $plans['original_cr']['destination']);
            $this->assertSame(1, $xpath->query('//*[@id="transmittal-unit-'.$record->id.'"]//a[@data-prepare-follow-up-transmittal="original_cr"]')->length);
        }

        foreach ([$dealerStepTwoA, $dealerStepTwoB] as $record) {
            $box = $xpath->query('//*[@id="transmittal-unit-'.$record->id.'"]//input[@data-transmittal-unit-box]')->item(0);
            $this->assertNotNull($box);
            $this->assertSame('original_cr', $box->getAttribute('data-transmittal-type'));
            $this->assertSame('dealer', $box->getAttribute('data-transmittal-destination'));
        }

        // Three-step Step 2 is strictly Dealer Physical Plate (not CNC Original CR).
        $plateBox = $xpath->query('//*[@id="transmittal-unit-'.$threeStepPlateReady->id.'"]//input[@data-transmittal-unit-box]')->item(0);
        $this->assertNotNull($plateBox);
        $this->assertSame('physical_plate', $plateBox->getAttribute('data-transmittal-type'));
        $this->assertSame('dealer', $plateBox->getAttribute('data-transmittal-destination'));
        $platePlans = json_decode($plateBox->getAttribute('data-ready-follow-ups'), true);
        $this->assertArrayHasKey('physical_plate', $platePlans);
        $this->assertArrayNotHasKey('original_cr', $platePlans);
        $this->assertSame(1, $xpath->query('//*[@id="transmittal-unit-'.$threeStepPlateReady->id.'"]//a[@data-prepare-follow-up-transmittal="physical_plate"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="transmittal-unit-'.$threeStepPlateReady->id.'"]//a[@data-prepare-follow-up-transmittal="original_cr"]')->length);

        // Three-step Step 3 (final) is CNC Original CR.
        $cncStepThreeBox = $xpath->query('//*[@id="transmittal-unit-'.$threeStepCncFinal->id.'"]//input[@data-transmittal-unit-box]')->item(0);
        $this->assertNotNull($cncStepThreeBox);
        $this->assertSame('original_cr', $cncStepThreeBox->getAttribute('data-transmittal-type'));
        $this->assertSame('cnc', $cncStepThreeBox->getAttribute('data-transmittal-destination'));
        $cncStepThreePlans = json_decode($cncStepThreeBox->getAttribute('data-ready-follow-ups'), true);
        $this->assertSame(3, $cncStepThreePlans['original_cr']['step']);
        $this->assertSame('cnc', $cncStepThreePlans['original_cr']['destination']);

        // Locked row has NO checkbox and shows locked follow-up item in dropdown.
        $this->assertSame(0, $xpath->query('//*[@id="transmittal-unit-'.$lockedRecord->id.'"]//input[@data-transmittal-unit-box]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="transmittal-unit-'.$lockedRecord->id.'"]//button[@data-follow-up-transmittal-locked]')->length);

        // Backend grouping conditions:
        // 1. Reject mixing Step 1 no-outstanding and with-outstanding vehicles.
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$stepOneZero->id, $stepOneBal->id],
            'step_destination' => 'dealer',
            'include_original_cr' => false,
            'include_physical_plate' => true,
        ])->assertUnprocessable();

        // 2. Reject mixing Step 1 and Step 2 follow-up vehicles.
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$stepOneBal->id, $cncStepTwoA->id],
            'type' => 'original_cr',
        ])->assertUnprocessable();

        // 3. Reject mixing Step 2 Original CR (CNC, outstanding) with Step 2 Original CR (Dealer, zero balance).
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$cncStepTwoA->id, $dealerStepTwoA->id],
            'type' => 'original_cr',
        ])->assertUnprocessable();

        // 4. Grouping two matching Step 2 Original CR (CNC) vehicles succeeds in ONE CNT form.
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
            'configure' => true,
            'record_ids' => [$cncStepTwoA->id, $cncStepTwoB->id],
            'type' => 'original_cr',
        ]))->assertOk()->assertViewHas('stepNumber', 2)->assertViewHas('stepDestination', 'cnc');
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$cncStepTwoA->id, $cncStepTwoB->id],
            'type' => 'original_cr',
        ])->assertSessionHasNoErrors();
        $groupedCnc = $cncStepTwoA->fresh()->originalCrTransmittal;
        $this->assertNotNull($groupedCnc);
        $this->assertSame($groupedCnc->id, $cncStepTwoB->fresh()->original_cr_transmittal_id);
        $this->assertTrue($groupedCnc->isCncDestination());
        $this->assertSame(2, $groupedCnc->records_count);

        // 5. Grouping two matching Step 2 Original CR (Dealer, no outstanding) vehicles succeeds in ONE DLT form.
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', [
            'configure' => true,
            'record_ids' => [$dealerStepTwoA->id, $dealerStepTwoB->id],
            'type' => 'original_cr',
        ]))->assertOk()->assertViewHas('stepNumber', 2)->assertViewHas('stepDestination', 'dealer');
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$dealerStepTwoA->id, $dealerStepTwoB->id],
            'type' => 'original_cr',
        ])->assertSessionHasNoErrors();
        $groupedDealer = $dealerStepTwoA->fresh()->originalCrTransmittal;
        $this->assertNotNull($groupedDealer);
        $this->assertSame($groupedDealer->id, $dealerStepTwoB->fresh()->original_cr_transmittal_id);
        $this->assertFalse($groupedDealer->isCncDestination());
        $this->assertSame(2, $groupedDealer->records_count);
    }

    private function assertDealerTransmittalCards(LtoRecord $record, string $ltoStatus, ?string $customerStatus = null): void
    {
        $dashboard = $this->actingAs($this->dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 0)
            ->assertViewHas('registrationCompletedCount', 1);

        foreach ([
            'lto_pending' => 'ltoTransmittalPendingCount',
            'lto_transmitted' => 'ltoTransmittalCompletedCount',
            'pending_transit' => 'pendingTransitCount',
            'transmitted' => 'transmittedCount',
        ] as $status => $count) {
            $ids = in_array($status, [$ltoStatus, $customerStatus], true) ? [$record->id] : [];
            $dashboard->assertViewHas($count, count($ids));
            $this->get(route('customer-transmittals.index', ['transmittal_status' => $status]))->assertOk()
                ->assertViewHas('units', fn ($units) => $units->total() === count($ids)
                    && $units->getCollection()->modelKeys() === $ids);
        }
    }

    private function assertCncTransmittalsFromLto(?LtoRecord $pending = null, ?LtoRecord $completed = null): void
    {
        $this->actingAs($this->cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('ltoTransmittalPendingCount', (int) ($pending !== null))
            ->assertViewHas('ltoTransmittalCompletedCount', (int) ($completed !== null));

        foreach (['lto_pending' => $pending, 'lto_transmitted' => $completed] as $status => $record) {
            $expectedIds = $record === null ? [] : [$record->id];
            $this->get(route('customer-transmittals.index', ['transmittal_status' => $status]))->assertOk()
                ->assertViewHas('units', fn ($units) => $units->total() === count($expectedIds)
                    && $units->getCollection()->modelKeys() === $expectedIds);
        }
    }

    private function confirmRecipient(LtoRecord $record, CustomerTransmittal $form): void
    {
        if ($form->isCncDestination()) {
            $this->actingAs($this->cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
                'completed' => true, 'confirmed' => true,
            ])->assertOk();
        } else {
            $stage = app(DealerReceivingStage::class)->stageForForm($record->fresh(), $form->fresh());
            $this->uploadDealerReceipt($record, $stage);
            $this->patch(route('lto.receipt-confirmation.update', $record), [
                'transmittal_stage' => $stage, ...CustomerTransmittal::formChecklist($form->vehicleSnapshot($record->id), $form->type),
            ])->assertSessionHasNoErrors();
        }

        $this->assertTrue($record->fresh()->transmittalReceiptConfirmed($form->fresh()));
    }

    private function prepareInitial(LtoRecord $record, bool $includeOriginalCr, bool $includePhysicalPlate, string $destination = 'dealer'): CustomerTransmittal
    {
        $response = $this->actingAs($this->staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => $destination,
            'include_original_cr' => $includeOriginalCr,
            'include_physical_plate' => $includePhysicalPlate,
        ])->assertSessionHasNoErrors();

        $form = $record->fresh()->customerTransmittal;
        $this->assertInstanceOf(CustomerTransmittal::class, $form);
        $response->assertRedirect(route('customer-transmittals.show', $form));

        return $form;
    }

    private function prepareFollowUp(LtoRecord $record, string $document): CustomerTransmittal
    {
        $params = [
            'record_ids' => [$record->id],
            'type' => $document,
        ];
        $this->actingAs($this->staff)->get(route('customer-transmittals.create', $params))->assertOk();
        $response = $this->post(route('customer-transmittals.store'), $params)->assertSessionHasNoErrors();

        $record->refresh();
        $form = match ($document) {
            CustomerTransmittal::TYPE_OR_CR => $record->orCrTransmittal,
            CustomerTransmittal::TYPE_ORIGINAL_CR => $record->originalCrTransmittal,
            default => $record->physicalPlateTransmittal,
        };
        $this->assertInstanceOf(CustomerTransmittal::class, $form);
        $response->assertRedirect(route('customer-transmittals.show', $form));
        $this->get(route('customer-transmittals.show', $record->customerTransmittal))->assertOk()
            ->assertSee('action="'.route('customer-transmittals.upload', $form).'"', false);

        return $form;
    }

    private function assertFollowUpRejected(LtoRecord $record, string $document): void
    {
        $this->actingAs($this->staff)->postJson(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => $document,
        ])->assertUnprocessable();
    }

    private function sign(CustomerTransmittal $form): void
    {
        $this->actingAs($this->staff)->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed transmittal'),
        ])->assertSessionHasNoErrors();

        $this->assertTrue($form->fresh()->isTransmitted());
    }

    private function uploadDealerReceipt(LtoRecord $record, string $stage): void
    {
        $this->actingAs($this->dealer)->post(route('lto.receipt-documents.upload', $record), [
            'transmittal_stage' => $stage,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed-receipt.pdf', '%PDF-1.4 signed receipt'),
        ])->assertSessionHasNoErrors();
    }

    private function readyRecord(int $balance): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'CS-'.Str::upper(Str::random(8)),
            'engine_no' => 'ENG-'.Str::random(6), 'chassis_no' => 'CHS-'.Str::random(6),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'transmittal_type' => $balance > 0 ? 'Financing' : 'Cash', 'outstanding_balance' => $balance,
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $this->staff->id,
            'created_by' => $this->staff->id, 'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ]);

        $disk = config('registration-documents.disk');
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $path = 'imported/'.$record->id.'/'.$type.'.pdf';
            Storage::disk($disk)->put($path, '%PDF-1.4 '.$type);
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        return $record;
    }
}
