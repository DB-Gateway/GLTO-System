<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\DealerReceiptWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerTransmittalAccessTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    public function test_dealer_receipt_print_upload_and_customer_receiving_wait_for_signed_transmittal(): void
    {
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($dealer);
        Storage::disk('registration_documents')->put('proof.pdf', '%PDF-1.4 registration proof');
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'Customer waiting for transmittal', 'cs_no' => 'WAITING-TRANSMITTAL',
            'status' => 'Registered', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 28,
            ]);
        }

        $this->assertReceivingLocked($record);
        $transmittal = $this->transmitCustomerRecord($record);
        $transmittal->update(['status' => 'Pending', 'transmitted_at' => null, 'path' => null]);
        $this->assertReceivingLocked($record->fresh());

        // A status label alone cannot substitute for the signed upload.
        $transmittal->update(['status' => 'Transmitted']);
        $this->assertReceivingLocked($record->fresh());

        $transmittal->update(['path' => 'customer-transmittals/test-'.$record->id.'.pdf', 'transmitted_at' => now()]);
        $record->refresh();
        $this->assertTrue(app(DealerReceiptWorkflow::class)->eligible($record, $dealer));
        $this->get(route('lto.receipt', $record))->assertOk();
        $this->get(route('lto.receipt.pdf', $record))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('lto.show', $record))->assertOk()->assertSee('data-receipt-open', false);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nSigned receipt"),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
    }

    private function assertReceivingLocked(LtoRecord $record): void
    {
        $this->assertFalse(app(DealerReceiptWorkflow::class)->eligible($record, auth()->user()));
        $this->get(route('lto.receipt', $record))->assertNotFound();
        $this->get(route('lto.receipt.pdf', $record))->assertNotFound();
        $this->get(route('lto.receipt.pdf', [$record, 'download' => 1]))->assertNotFound();
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('Step 1 Locked (Awaiting Transmittal or Registration Incomplete)')
            ->assertSee('Awaiting signed LTO transmittal.')
            ->assertSee('dealer-receipt-lock-overlay', false)
            ->assertDontSee('data-receipt-open', false)
            ->assertDontSee('name="document"', false);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nSigned receipt"),
        ])->assertNotFound();
        $this->patchJson(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => 1,
        ])->assertUnprocessable()->assertJsonFragment([
            'message' => 'Customer receiving is available after LTO uploads the signed transmittal and completes this vehicle\'s transmittal.',
        ]);
        $this->patchJson(route('lto.receipt-recipient.update', $record), [
            'dealer_received_by' => 'representative',
        ])->assertUnprocessable();
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
        $this->assertSame('customer', $record->fresh()->dealerReceivedBy());
    }
}
