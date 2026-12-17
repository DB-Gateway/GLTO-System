<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\DealerReceivingStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DealerReceiptSaveAllAndModalStayTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);
    }

    public function test_save_all_button_appears_only_when_both_attachments_are_uploaded_and_single_save_stays_in_modal(): void
    {
        Storage::fake('local');
        $record = $this->twoStageTransmittedRecord();

        // 0 uploaded attachments -> no Save All button, grid is visible
        $this->actingAs($this->dealer)
            ->get(route('lto.show', ['record' => $record, 'modal' => 1]))
            ->assertOk()
            ->assertSee('dealer-receiving-columns-grid is-combined-recipient', false)
            ->assertDontSee('data-dealer-receipt-save-all-button', false);

        // Upload OR/CR signed receipt only -> still only 1 attachment -> no Save All button
        $this->uploadSignedReceipt($record, 'or_cr');
        $this->actingAs($this->dealer)
            ->get(route('lto.show', ['record' => $record, 'modal' => 1]))
            ->assertOk()
            ->assertDontSee('data-dealer-receipt-save-all-button', false);

        // Upload Physical Plate signed receipt -> both attachments uploaded -> Save All button appears!
        $this->uploadSignedReceipt($record, 'plate');
        $this->actingAs($this->dealer)
            ->get(route('lto.show', ['record' => $record, 'modal' => 1]))
            ->assertOk()
            ->assertSee('data-dealer-receipt-save-all-button', false)
            ->assertSee('Save All', false);

        // Save ONLY OR/CR stage in modal -> allStagesSaved must be false, receiptSaved must be false (stay on request)
        $afterOneSave = $this->actingAs($this->dealer)
            ->followingRedirects()
            ->patch(route('lto.receipt-confirmation.update', $record), [
                'transmittal_stage' => 'or_cr',
                'received_or' => '1',
                'received_cr' => '1',
                'received_cr_photocopy' => '0',
                'received_plate' => '0',
                'dealer_received_by' => 'customer',
                'modal' => '1',
            ])
            ->assertOk();

        $afterOneSave->assertSee('allStagesSaved: false', false);
        $afterOneSave->assertSee('receiptSaved: false', false);
        $afterOneSave->assertSee('Transmittal to Customer (OR/CR)', false);
        // Remaining plate column is still visible (container not hidden)
        $this->assertFalse(app(DealerReceivingStage::class)->allTransmittedStagesSaved($record->fresh()));

        // Now save the remaining Physical Plate stage -> allStagesSaved becomes true, receiptSaved becomes true!
        $afterSecondSave = $this->actingAs($this->dealer)
            ->followingRedirects()
            ->patch(route('lto.receipt-confirmation.update', $record), [
                'transmittal_stage' => 'plate',
                'received_or' => '0',
                'received_cr' => '0',
                'received_cr_photocopy' => '0',
                'received_plate' => '1',
                'dealer_received_by' => 'customer',
                'modal' => '1',
            ])
            ->assertOk();

        $afterSecondSave->assertSee('allStagesSaved: true', false);
        $afterSecondSave->assertSee('receiptSaved: true', false);
        $afterSecondSave->assertSee('Transmittal to Customer (OR/CR)', false);
        $afterSecondSave->assertSee('Transmittal to Customer (Plate)', false);
        $this->assertTrue(app(DealerReceivingStage::class)->allTransmittedStagesSaved($record->fresh()));
    }

    public function test_save_all_endpoint_saves_both_stages_atomically_and_marks_all_stages_saved_in_modal(): void
    {
        Storage::fake('local');
        $record = $this->twoStageTransmittedRecord();
        $this->uploadSignedReceipt($record, 'or_cr');
        $this->uploadSignedReceipt($record, 'plate');

        $response = $this->actingAs($this->dealer)
            ->followingRedirects()
            ->patch(route('lto.receipt-confirmation.update', $record), [
                'save_all' => '1',
                'modal' => '1',
                'stages' => [
                    'or_cr' => [
                        'transmittal_stage' => 'or_cr',
                        'received_or' => '1',
                        'received_cr' => '1',
                        'received_cr_photocopy' => '0',
                        'received_plate' => '0',
                        'dealer_received_by' => 'customer',
                        'receipt_remarks' => 'OR/CR ok',
                    ],
                    'plate' => [
                        'transmittal_stage' => 'plate',
                        'received_or' => '0',
                        'received_cr' => '0',
                        'received_cr_photocopy' => '0',
                        'received_plate' => '1',
                        'dealer_received_by' => 'customer',
                        'receipt_remarks' => 'Plate ok',
                    ],
                ],
            ])
            ->assertOk();

        $fresh = $record->fresh();
        $stages = app(DealerReceivingStage::class);
        $this->assertTrue($stages->saved($fresh, 'or_cr'));
        $this->assertTrue($stages->saved($fresh, 'plate'));
        $this->assertTrue($stages->allTransmittedStagesSaved($fresh));
        $this->assertNotNull($fresh->dealer_received_or_at);
        $this->assertNotNull($fresh->dealer_received_cr_at);
        $this->assertNotNull($fresh->dealer_received_plate_at);
        $this->assertSame('OR/CR ok', $stages->state($fresh, 'or_cr')['remarks'] ?? null);
        $this->assertSame('Plate ok', $stages->state($fresh, 'plate')['remarks'] ?? null);

        $response->assertSee('allStagesSaved: true', false);
        $response->assertSee('receiptSaved: true', false);
        $response->assertSee('Transmittal to Customer (OR/CR)', false);
        $response->assertSee('Transmittal to Customer (Plate)', false);
    }

    private function twoStageTransmittedRecord(): LtoRecord
    {
        $record = LtoRecord::create([
            'cs_no' => 'CS'.strtoupper(Str::random(6)),
            'customer' => 'Test Customer',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'brand' => 'HONDA',
            'model' => 'CITY',
            'color' => 'WHITE',
            'engine_no' => 'ENG'.strtoupper(Str::random(6)),
            'chassis_no' => 'CHS'.strtoupper(Str::random(6)),
            'transmittal_type' => 'cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'status' => 'Closed',
            'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);

        foreach (['official_receipt', 'certificate_of_registration'] as $docType) {
            ImportedRegistrationDocument::create([
                'lto_record_id' => $record->id,
                'document_type' => $docType,
                'disk' => 'local',
                'path' => "imported/{$record->id}/{$docType}.pdf",
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 100,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        $orCrForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => CustomerTransmittal::STATUS_TRANSMITTED,
            'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name,
            'records_count' => 1,
            'vehicles' => [['lto_record_id' => $record->id, 'cs_no' => $record->cs_no, 'transmitted_documents' => ['or', 'original_cr']]],
            'disk' => 'local',
            'path' => "transmittals/{$record->id}/orcr.pdf",
            'original_name' => 'orcr.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'uploaded_by' => $this->staff->id,
            'transmitted_at' => now()->subMinutes(2),
            'document_plan' => [
                'version' => 1,
                'step' => 1,
                'destination' => 'dealer',
                'documents' => ['or', 'original_cr'],
                'follow_ups' => [
                    CustomerTransmittal::TYPE_PHYSICAL_PLATE => [
                        'step' => 2,
                        'destination' => 'dealer',
                        'documents' => ['physical_plate'],
                    ],
                ],
            ],
        ]);

        $plateForm = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE,
            'status' => CustomerTransmittal::STATUS_TRANSMITTED,
            'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name,
            'records_count' => 1,
            'vehicles' => [['lto_record_id' => $record->id, 'cs_no' => $record->cs_no, 'transmitted_documents' => ['physical_plate']]],
            'disk' => 'local',
            'path' => "transmittals/{$record->id}/plate.pdf",
            'original_name' => 'plate.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'uploaded_by' => $this->staff->id,
            'transmitted_at' => now()->subMinute(),
            'document_plan' => [
                'version' => 1,
                'step' => 2,
                'destination' => 'dealer',
                'documents' => ['physical_plate'],
                'follow_ups' => [],
            ],
        ]);

        $record->update([
            'customer_transmittal_id' => $orCrForm->id,
            'physical_plate_transmittal_id' => $plateForm->id,
        ]);

        return $record->fresh();
    }

    private function uploadSignedReceipt(LtoRecord $record, string $stage): void
    {
        $docType = app(DealerReceivingStage::class)->documentType(DealerReceiptDocument::SIGNED_RECEIPT, $stage);
        Storage::disk('local')->put("dealer-receipts/{$record->id}/{$stage}.pdf", '%PDF-1.4 receipt');
        DealerReceiptDocument::create([
            'lto_record_id' => $record->id,
            'document_type' => $docType,
            'disk' => 'local',
            'path' => "dealer-receipts/{$record->id}/{$stage}.pdf",
            'original_name' => "{$stage}-receipt.pdf",
            'mime_type' => 'application/pdf',
            'size' => 100,
            'uploaded_by' => $this->dealer->id,
        ]);
    }
}
