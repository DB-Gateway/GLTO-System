<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerReceiptTimelineTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    public function test_receiving_checkboxes_are_beside_the_heading_and_save_is_in_the_outer_card_footer(): void
    {
        [$record, $request] = $this->registration();
        $service = app(RequestTimelineService::class);
        foreach ([$service->getVehicleTimelineSteps($record, $this->dealer), $service->getTimelineSteps($request, $this->dealer)] as $steps) {
            $this->assertSame([1, 2, 3, 4, 5, 6], array_column($steps, 'step_number'));
            $this->assertSame(['completed', 'completed', 'completed', 'completed', 'completed', 'current'], array_column($steps, 'status'));
            $this->assertSame('Dealer Receipt Confirmation', $steps[5]['title']);
        }
        $vehicle = $this->get(route('lto.show', $record))->assertOk()->assertSee('Step 6: Dealer Receipt Confirmation');
        $xpath = $this->xpath($vehicle);
        $this->assertSame(1, $xpath->query('//*[@data-dealer-receipt-heading]//h3[@id="dealer-receipt-documents-title"]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-dealer-receipt-form and @id="dealer-receiving-form-'.$record->id.'"]')->length);
        $this->assertSame(4, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox"]')->length);
        $this->assertSame('Save received items?', $xpath->evaluate('string(//form[@data-dealer-receipt-form]/@data-confirm-title)'));
        $this->assertSame('Keep editing', $xpath->evaluate('string(//form[@data-dealer-receipt-form]/@data-confirm-cancel)'));
        $this->assertStringContainsString('Unchecked items will remain pending', $xpath->evaluate('string(//form[@data-dealer-receipt-form]/@data-confirm)'));
        $this->assertStringContainsString('OR, CR and Physical Plate are required for completion', $xpath->evaluate('string(//*[@data-checklist-hint])'));
        $this->assertStringContainsString('save partial selections', $xpath->evaluate('string(//*[@data-checklist-hint])'));
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @required]')->length);
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//div[contains(concat(" ",normalize-space(@class)," ")," dealer-receipt-document-grid ")]//form[@enctype="multipart/form-data"]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="dealer-receipt-documents"]//*[@data-dealer-receipt-actions]//button[@type="submit" and @form="dealer-receiving-form-'.$record->id.'"]')->length);
        $this->assertSame(0, $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," dealer-receipt-document ")]//form[@data-dealer-receipt-form]')->length);
        $this->assertSame(0, $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," dealer-receipt-document ")]//*[@data-dealer-receipt-actions]')->length);
        $this->assertSame(0, $xpath->query('//form//form')->length);
        $this->assertSame(4, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox"]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @checked]')->length);
        // Step 1 checklist and save button remain usable before receipt documents are uploaded.
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-dealer-receipt-actions]//button[@data-dealer-receipt-save-button and not(@disabled)]')->length);
        $this->assertSame(0, $xpath->query('//aside//form[@data-dealer-receipt-form]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="dealer-receipt-confirmation"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="dealer_received_by_toggle" and @value="customer" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="dealer_received_by_toggle" and @value="representative" and not(@checked)]')->length);

        foreach ([route('rfp.show', $request), route('rfp.timeline')] as $url) {
            $response = $this->get($url)->assertOk()->assertSee('Step 6: Dealer Receipt Confirmation');
            $xpath = $this->xpath($response);
            $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]')->length);
            $this->assertGreaterThan(0, $xpath->query('//a[@href="'.route('lto.show', $record).'#dealer-receipt-confirmation"]')->length);
        }
    }

    public function test_done_keeps_receipt_print_available_and_requires_undo_before_uploading_without_authorization(): void
    {
        [$record, $request] = $this->registration();
        $workflow = app(LtoRequestWorkflow::class);
        $this->confirm($record, false);
        $this->assertNotSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));
        $this->assertSame('Transmitted', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $this->undo($record);
        $this->confirm($record, true);
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));
        $this->assertSame('COMPLETED', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $vehicle = $this->get(route('lto.show', $record))->assertOk()->assertSee('All Received');
        $this->assertSame(3, $this->xpath($vehicle)->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @checked]')->length);
        foreach ([route('rfp.show', $request), route('rfp.timeline')] as $url) {
            $response = $this->get($url)->assertOk()->assertSee('All Received');
            $this->assertSame(0, $this->xpath($response)->query('//form[@data-dealer-receipt-form]')->length);
        }
        $this->get(route('lto.receipt', $record))->assertOk();
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed-receipt.pdf', "%PDF-1.4\nSigned receipt"),
        ])->assertConflict();
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->undo($record);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed-receipt.pdf', "%PDF-1.4\nSigned receipt"),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('dealer_receipt_documents', 1);
        $this->assertDatabaseMissing('dealer_receipt_documents', ['document_type' => DealerReceiptDocument::AUTHORIZATION_LETTER]);
        $this->confirm($record, true);

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record->update(['created_by' => $staff->id]);
        $this->actingAs($staff);
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertSame('COMPLETED', $workflow->requestDisplayStatus($request->fresh(), $staff));
        foreach ([route('lto.show', $record), route('rfp.show', $request), route('rfp.timeline')] as $url) {
            $this->get($url)->assertOk()->assertDontSee('data-dealer-receipt-form', false)->assertDontSee('Dealer Receipt Confirmation');
        }
    }

    public function test_imported_registration_also_uses_step_six_and_incomplete_registration_disables_receiving(): void
    {
        [$record] = $this->registration();
        $record->update(['imported_closed_at' => now()]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $this->dealer);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($steps, 'step_number'));
        $this->assertSame('current', $steps[5]['status']);
        $record->update(['has_physical_plate' => false, 'customer_transmittal_includes_plate' => true]);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $this->dealer);
        $this->assertSame('pending', $steps[5]['status']);
        $response = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($response);
        $this->assertSame(1, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="dealer-receipt-documents"]//div[contains(concat(" ", normalize-space(@class), " "), " dealer-receipt-lock-overlay ") and @role="status"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="dealer-receipt-lock-description" and text()="Physical checklist is locked. Complete the LTO registration before confirming receipt."]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="dealer-receipt-documents"]//div[@inert]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="dealer-receipt-documents" and contains(concat(" ", normalize-space(@class), " "), " is-dealer-receipt ")]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-dealer-receipt-actions]//button[@form="dealer-receiving-form-'.$record->id.'" and @disabled and contains(concat(" ", normalize-space(@class), " "), " is-step-1-locked ") and .//*[local-name()="svg"]]')->length);
    }

    public function test_transfer_preserves_receiving_as_step_six_and_pauses_receiving_controls(): void
    {
        [$record, $request] = $this->registration();
        $request->transferRequests()->create([
            'from_area' => 'NCR', 'to_area' => 'CEBU', 'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $this->dealer->id,
        ]);
        $service = app(RequestTimelineService::class);
        foreach ([$service->getVehicleTimelineSteps($record->fresh(), $this->dealer), $service->getTimelineSteps($request->fresh(), $this->dealer)] as $steps) {
            $this->assertSame([1, 2, 3, 4, 5, 6], array_column($steps, 'step_number'));
            $this->assertSame('Dealer Receipt Confirmation', $steps[5]['title']);
            $this->assertSame('current', $steps[1]['status']);
            $this->assertSame('pending', $steps[5]['status']);
            $this->assertFalse($steps[5]['dealer_receipts'][0]['can_confirm']);
            $this->assertArrayHasKey('dealer_transfer', $steps[1]);
        }
    }

    public function test_batch_status_waits_for_every_vehicle_and_reopens_when_receiving_is_undone(): void
    {
        [$first, $request] = $this->registration();
        [$second, $other] = $this->registration();
        $other->items()->update(['payment_request_id' => $request->id]);
        $other->delete();
        $workflow = app(LtoRequestWorkflow::class);
        $this->confirm($first, true);
        $this->assertSame('Transmitted', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $this->confirm($second, true);
        $this->assertSame('COMPLETED', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $this->assertSame('completed', app(RequestTimelineService::class)->getTimelineSteps($request->fresh(), $this->dealer)[5]['status']);
        $this->undo($first);
        $this->assertSame('Transmitted', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $this->assertSame('current', app(RequestTimelineService::class)->getTimelineSteps($request->fresh(), $this->dealer)[5]['status']);
    }

    public function test_saved_receiving_locks_checkboxes_save_and_both_document_uploads_until_undo_is_used(): void
    {
        [$record] = $this->registration();
        foreach (DealerReceiptDocument::TYPES as $type => $label) {
            $record->dealerReceiptDocuments()->create($this->document($type));
        }
        $savedDocumentIds = $record->dealerReceiptDocuments()->pluck('id')->all();
        $this->confirm($record, false);
        $response = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($response);
        $this->assertSame(1, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-dealer-receipt-actions]//button[@type="submit" and @form="dealer-receiving-form-'.$record->id.'" and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-dealer-receipt-undo]')->length);
        $this->assertSame(2, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @checked]')->length);
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]//fieldset[@disabled]')->length);
        $this->assertSame(0, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]//input[@type="file" and not(@disabled) and not(ancestor::fieldset[@disabled])]')->length);
        $this->assertSame(0, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]//button[@type="submit" and not(@disabled) and not(ancestor::fieldset[@disabled])]')->length);
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//a[contains(concat(" ",normalize-space(@class)," ")," dealer-receipt-doc-preview-trigger ") and not(ancestor::fieldset[@disabled])]')->length);

        $this->undo($record);
        $response = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($response);
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-dealer-receipt-actions]//button[@type="submit" and @form="dealer-receiving-form-'.$record->id.'" and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-undo]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @checked]')->length);
        $this->assertSame(0, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]//fieldset[@disabled]')->length);
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]//input[@type="file" and not(@disabled) and not(ancestor::fieldset[@disabled])]')->length);
        $this->assertSame($savedDocumentIds, $record->dealerReceiptDocuments()->pluck('id')->all());
        $this->assertNull($record->fresh()->dealer_receipt_saved_at);
        $this->confirm($record, true);
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
    }

    public function test_uploaded_receipt_links_open_the_dealer_document_modal(): void
    {
        [$record] = $this->registration();
        foreach (DealerReceiptDocument::TYPES as $type => $label) {
            $document = $record->dealerReceiptDocuments()->create($this->document($type));
            $response = $this->get(route('lto.show', $record))->assertOk();
            $xpath = $this->xpath($response);
            $links = $xpath->query('//section[@id="dealer-receipt-documents"]//a[contains(concat(" ",normalize-space(@class)," ")," dealer-receipt-doc-preview-trigger ") and @data-preview-url="'.route('lto.receipt-documents.preview', [$record, $document]).'"]');
            $this->assertSame(1, $links->length);
            $this->assertSame(route('lto.receipt-documents.download', [$record, $document]), $links->item(0)->getAttribute('data-download-url'));
            $this->assertSame($document->original_name, $links->item(0)->getAttribute('data-filename'));
            $this->assertSame(1, $xpath->query('//*[@data-document-viewer="dealer-receipt" and @role="dialog"]')->length);
        }
    }

    public function test_legacy_short_payment_after_a_transfer_uses_the_dealer_milestone_anchor(): void
    {
        [$record, $request] = $this->registration();
        $request->update(['status' => 'Cancelled', 'closed_at' => null]);
        $request->items->each(fn ($item) => $item->registrationDocuments()->delete());
        $request->transferRequests()->create([
            'from_area' => 'NCR', 'to_area' => 'CEBU', 'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $this->dealer->id, 'requested_at' => now()->subMinutes(2), 'responded_at' => now()->subMinute(),
        ]);
        $short = $request->replicate();
        $short->fill(['rfp_number' => 'SHORT-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $request->id, 'status' => 'Approved'])->save();
        $short->items()->create(['lto_record_id' => $record->id, 'amount' => 500]);
        $service = app(RequestTimelineService::class);
        $requestSteps = $service->getTimelineSteps($request->fresh(), $this->dealer);
        $vehicleSteps = $service->getVehicleTimelineSteps($record->fresh(), $this->dealer);
        $this->assertNotEmpty($requestSteps[1]['short_payments']);
        $this->assertNotEmpty($vehicleSteps[1]['short_payments']);
        $this->assertSame('Dealer Receipt Confirmation', $vehicleSteps[5]['title']);
    }

    public function test_recipient_selection_can_be_updated_and_representative_requires_authorization_letter_to_set_to_done(): void
    {
        [$record, $request] = $this->registration();
        $workflow = app(LtoRequestWorkflow::class);

        // Update recipient to representative
        $this->patch(route('lto.receipt-recipient.update', $record), [
            'dealer_received_by' => 'representative',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('representative', $record->fresh()->dealerReceivedBy());
        $this->assertTrue($record->fresh()->isReceivedByRepresentative());

        // Upload only signed receipt
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::SIGNED_RECEIPT));
        $this->assertFalse($record->fresh()->hasRequiredReceiptDocuments());

        // Confirming all three items cannot mark as Done for representative without authorization letter
        $this->confirm($record, true);
        $this->assertFalse($record->fresh()->dealerReceiptComplete());
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
        $this->assertNotSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));

        // Undo receiving, then upload authorization letter
        $this->undo($record);
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::AUTHORIZATION_LETTER));
        $this->assertTrue($record->fresh()->hasRequiredReceiptDocuments());

        // Now confirming all three items successfully marks as Done
        $this->confirm($record, true);
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));
    }

    public function test_customer_recipient_only_requires_signed_receipt_to_set_to_done(): void
    {
        [$record, $request] = $this->registration();
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertSame('customer', $record->dealerReceivedBy());
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::SIGNED_RECEIPT));
        $this->assertTrue($record->fresh()->hasRequiredReceiptDocuments());

        $this->confirm($record, true);
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));
        $this->assertDatabaseMissing('dealer_receipt_documents', ['lto_record_id' => $record->id, 'document_type' => DealerReceiptDocument::AUTHORIZATION_LETTER]);
    }

    private function registration(): array
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'Dealer Customer', 'cs_no' => 'TIMELINE-'.Str::uuid(),
            'engine_no' => 'ENGINE-123', 'chassis_no' => 'CHASSIS-123',
            'status' => 'Closed', 'yana_status' => 'Closed', 'has_physical_plate' => true,
        ]);
        $request = PaymentRequest::create([
            'rfp_number' => 'TIMELINE-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'status' => 'Closed',
            'requested_by' => $this->dealer->id, 'requested_date' => now()->toDateString(), 'closed_at' => now(),
        ]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create($this->document($type));
        }

        $this->transmitCustomerRecord($record);

        return [$record, $request];
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
    }

    private function confirm(LtoRecord $record, bool $plate): void
    {
        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => (int) $plate,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function undo(LtoRecord $record): void
    {
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors()->assertRedirect();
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
