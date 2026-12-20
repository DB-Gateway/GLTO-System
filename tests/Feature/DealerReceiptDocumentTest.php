<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\ResetLtoData;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerReceiptDocumentTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'brand' => null, 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    public function test_dealer_can_upload_both_documents_independently_and_download_them(): void
    {
        $record = $this->record();
        $signedReceiptInput = '//form[@data-dealer-receipt-auto-upload]//input[@type="file"]';
        $page = $this->get(route('lto.show', $record))->assertOk();
        $this->assertSame(1, $this->xpath($page->getContent())->query($signedReceiptInput.'[not(@disabled)]')->length);
        $before = $record->fresh()->getAttributes();
        $registrationDocuments = $record->importedRegistrationDocuments()->get()->toArray();
        foreach (DealerReceiptDocument::TYPES as $type => $label) {
            $contents = "%PDF-1.4\n{$label} signed by customer";
            $this->post(route('lto.receipt-documents.upload', $record), [
                'document_type' => $type, 'document' => UploadedFile::fake()->createWithContent($type.'.pdf', $contents),
            ])->assertRedirect(route('lto.show', $record).'#dealer-receipt-documents')
                ->assertSessionHas('success', $label.' uploaded successfully.');

            $document = $record->dealerReceiptDocuments()->where('document_type', $type)->sole();
            $this->assertSame($this->dealer->id, $document->uploaded_by);
            $this->assertSame('application/pdf', $document->mime_type);
            $this->assertStringStartsWith('dealer-receipts/'.$record->id.'/', $document->path);
            Storage::disk('registration_documents')->assertExists($document->path);
            $response = $this->get(route('lto.receipt-documents.download', [$record, $document]))
                ->assertOk()->assertDownload($type.'.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame($contents, $response->streamedContent());
            $page = $this->get(route('lto.show', $record))->assertOk()->assertSee($type.'.pdf');
            if ($type === DealerReceiptDocument::SIGNED_RECEIPT) {
                $xpath = $this->xpath($page->getContent());
                $this->assertSame(0, $xpath->query($signedReceiptInput)->length);
                $this->assertSame(1, $xpath->query('//form[@id="undo-dealer-receipt-document-'.$document->id.'"]')->length);
            }
        }
        $this->assertDatabaseCount('dealer_receipt_documents', 2);
        $this->assertSame($before, $record->fresh()->getAttributes());
        $this->assertSame($registrationDocuments, $record->importedRegistrationDocuments()->get()->toArray());
    }

    public function test_dealer_page_has_separate_uploads_and_printed_boxes_stay_empty_when_plate_is_available(): void
    {
        $record = $this->record(['has_physical_plate' => true]);
        $page = $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('Transmittal to Customer')->assertSee('Authorization letter');
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]')->length);
        $this->assertSame(2, $xpath->query('//section[@id="dealer-receipt-documents"]//input[@type="file" and @required]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-receipt-documents-url="'.route('lto.show', $record).'#dealer-receipt-documents"]')->length);

        $receipt = $this->get(route('lto.receipt', $record))->assertOk();
        $xpath = $this->xpath($receipt->getContent());
        $this->assertSame(4, $xpath->query('//span[@class="paper-checkbox"]')->length);
        $this->assertSame(1, $xpath->query('//div[@class="receipt-remarks-text" and not(text())]')->length);
        $this->assertSame(0, $xpath->query('//input | //*[@checked]')->length);
        $receipt->assertSee('Received by:')->assertSee('Name and signature')->assertSee($record->customer);
    }

    #[DataProvider('documentTypes')]
    public function test_document_must_be_undone_before_replacement_and_other_documents_are_kept(string $type): void
    {
        $record = $this->record();
        $original = $this->upload($record, $type);
        $otherType = $type === DealerReceiptDocument::SIGNED_RECEIPT
            ? DealerReceiptDocument::AUTHORIZATION_LETTER : DealerReceiptDocument::SIGNED_RECEIPT;
        $other = $this->upload($record, $otherType);
        $recordBefore = $record->fresh()->getAttributes();
        $documentsBefore = $record->dealerReceiptDocuments()->orderBy('id')->get()->toArray();
        $pathsBefore = Storage::disk('registration_documents')->allFiles('dealer-receipts');

        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => $type, 'document' => $this->file(),
        ])->assertConflict();
        $this->assertSame($documentsBefore, $record->dealerReceiptDocuments()->orderBy('id')->get()->toArray());
        $this->assertSame($pathsBefore, Storage::disk('registration_documents')->allFiles('dealer-receipts'));

        $this->post(route('lto.receipt-documents.undo', [$record, $original]))
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-documents')->assertSessionHasNoErrors();
        $this->assertModelMissing($original);
        $this->assertSame($other->getAttributes(), $other->fresh()->getAttributes());
        $this->assertSame($recordBefore, $record->fresh()->getAttributes());
        Storage::disk('registration_documents')->assertMissing($original->path);
        Storage::disk('registration_documents')->assertExists($other->path);
        $this->post(route('lto.receipt-documents.undo', [$record, $original]))->assertNotFound();

        $replacement = $this->upload($record, $type);
        $this->assertNotSame($original->id, $replacement->id);
        $this->assertNotSame($original->path, $replacement->path);
        Storage::disk('registration_documents')->assertExists([$replacement->path, $other->path]);
        $this->assertDatabaseCount('dealer_receipt_documents', 2);
    }

    #[DataProvider('documentTypes')]
    public function test_saved_receiving_blocks_new_document_uploads_until_undo(string $type): void
    {
        $record = $this->record();
        $this->saveReceiving($record);
        $savedState = $record->fresh()->getAttributes();

        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => $type, 'document' => $this->file(),
        ])->assertConflict();
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles('dealer-receipts'));
        $this->assertSame($savedState, $record->fresh()->getAttributes());

        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors()->assertRedirect();
        $document = $this->upload($record, $type);
        Storage::disk('registration_documents')->assertExists($document->path);
    }

    #[DataProvider('documentTypes')]
    public function test_saved_receiving_blocks_document_undo_until_global_undo_and_preserves_documents(string $type): void
    {
        $record = $this->record();
        $original = $this->upload($record, $type);
        $otherType = $type === DealerReceiptDocument::SIGNED_RECEIPT
            ? DealerReceiptDocument::AUTHORIZATION_LETTER : DealerReceiptDocument::SIGNED_RECEIPT;
        $other = $this->upload($record, $otherType);
        $this->saveReceiving($record);
        $documentsBefore = $record->dealerReceiptDocuments()->orderBy('id')->get()->toArray();
        $filesBefore = Storage::disk('registration_documents')->allFiles('dealer-receipts');

        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => $type, 'document' => UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.4\nReplacement"),
        ])->assertConflict();
        $this->post(route('lto.receipt-documents.undo', [$record, $original]))->assertConflict();
        $this->assertSame($documentsBefore, $record->dealerReceiptDocuments()->orderBy('id')->get()->toArray());
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles('dealer-receipts'));
        $this->assertSame("%PDF-1.4\nSigned printed receipt", $this->get(route('lto.receipt-documents.preview', [$record, $original]))
            ->assertOk()->streamedContent());
        $this->assertSame("%PDF-1.4\nSigned printed receipt", $this->get(route('lto.receipt-documents.download', [$record, $original]))
            ->assertOk()->assertDownload('signed-receipt.pdf')->streamedContent());

        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($documentsBefore, $record->dealerReceiptDocuments()->orderBy('id')->get()->toArray());
        Storage::disk('registration_documents')->assertExists([$original->path, $other->path]);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => $type, 'document' => $this->file(),
        ])->assertConflict();
        $this->post(route('lto.receipt-documents.undo', [$record, $original]))->assertSessionHasNoErrors()->assertRedirect();
        $replacement = $this->upload($record, $type);
        $this->assertNotSame($original->id, $replacement->id);
        $this->assertNotSame($original->path, $replacement->path);
        Storage::disk('registration_documents')->assertMissing($original->path);
        Storage::disk('registration_documents')->assertExists([$replacement->path, $other->path]);
    }

    public function test_receiving_lock_is_checked_before_document_validation(): void
    {
        $record = $this->record();
        $this->saveReceiving($record);
        $this->post(route('lto.receipt-documents.upload', $record))->assertConflict();
        $this->assertDatabaseEmpty('dealer_receipt_documents');
    }

    public static function documentTypes(): array
    {
        return [[DealerReceiptDocument::SIGNED_RECEIPT], [DealerReceiptDocument::AUTHORIZATION_LETTER]];
    }

    public function test_failed_upload_preserves_the_other_document_and_cleans_the_new_file(): void
    {
        $record = $this->record();
        $original = $this->upload($record);
        $paths = Storage::disk('registration_documents')->allFiles('dealer-receipts');
        DB::unprepared("CREATE TRIGGER reject_dealer_document_insert BEFORE INSERT ON dealer_receipt_documents BEGIN SELECT RAISE(ABORT, 'Simulated save failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->upload($record, DealerReceiptDocument::AUTHORIZATION_LETTER);
            $this->fail('A failed upload must roll back.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Simulated save failure', $exception->getMessage());
        }
        $this->assertSame($original->path, $original->fresh()->path);
        $this->assertSame($paths, Storage::disk('registration_documents')->allFiles('dealer-receipts'));
    }

    public function test_failed_undo_keeps_the_document_and_file(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        DB::unprepared("CREATE TRIGGER reject_dealer_document_delete BEFORE DELETE ON dealer_receipt_documents BEGIN SELECT RAISE(ABORT, 'Simulated undo failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->post(route('lto.receipt-documents.undo', [$record, $document]));
            $this->fail('A failed undo must roll back.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Simulated undo failure', $exception->getMessage());
        }
        $this->assertModelExists($document);
        Storage::disk('registration_documents')->assertExists($document->path);
    }

    #[DataProvider('nonDealerRoles')]
    public function test_other_roles_cannot_see_upload_controls_or_upload_or_download_documents(string $role): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
        $record->update(['created_by' => $user->id]);
        $this->actingAs($user);
        $this->get(route('lto.show', $record))->assertOk()->assertDontSee('id="dealer-receipt-documents"', false);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertForbidden();
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertForbidden();
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertForbidden();
        $this->assertDatabaseCount('dealer_receipt_documents', 1);
    }

    public static function nonDealerRoles(): array
    {
        return array_map(fn ($role) => [$role], [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR,
        ]);
    }

    #[DataProvider('viewOnlyRoles')]
    public function test_view_only_roles_can_view_section_and_download_but_cannot_upload_or_undo(string $role): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $user = User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'region' => $role === User::ROLE_CNC ? User::CNC_LUZON : 'NCR',
            'brand' => $role === User::ROLE_DEALER_GM ? $record->brand : null,
        ]);
        $record->update(['created_by' => $user->id]);
        if ($role === User::ROLE_CNC) {
            $record->update(['outstanding_balance' => 100]);
        }
        $this->actingAs($user);
        $this->get(route('lto.show', $record))->assertOk()->assertSee('id="dealer-receipt-documents"', false);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertForbidden();
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertOk();
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertForbidden();
        $this->assertDatabaseCount('dealer_receipt_documents', 1);
    }

    public static function viewOnlyRoles(): array
    {
        return array_map(fn ($role) => [$role], [User::ROLE_LTO_ADMIN, User::ROLE_DEALER_GM]);
    }

    public function test_inactive_dealer_and_guests_cannot_access_uploads(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $this->dealer->update(['status' => 'inactive']);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($this->dealer)->get(route('lto.receipt-documents.download', [$record, $document]))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($this->dealer)->post(route('lto.receipt-documents.undo', [$record, $document]))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post(route('lto.receipt-documents.upload', $record))->assertRedirect(route('login'));
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertRedirect(route('login'));
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertRedirect(route('login'));
        $this->assertModelExists($document);
    }

    public function test_foreign_area_hidden_requests_and_mismatched_document_ids_are_rejected(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $other = $this->record();
        $this->get(route('lto.receipt-documents.download', [$other, $document]))->assertNotFound();
        $this->post(route('lto.receipt-documents.undo', [$other, $document]))->assertNotFound();
        $record->update(['branch' => 'HONDA PASIG']);
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertNotFound();
        $record->update(['branch' => 'HONDA MAKATI']);
        $record->update(['region' => 'CEBU']);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertNotFound();
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertNotFound();
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertNotFound();

        $record->update(['region' => 'NCR']);
        $request = PaymentRequest::create([
            'rfp_number' => 'FOREIGN-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'CEBU', 'brand' => 'HONDA', 'status' => 'Closed',
            'requested_by' => $this->dealer->id, 'requested_date' => now()->toDateString(),
        ]);
        $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertNotFound();
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertNotFound();
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))->assertNotFound();
        $this->assertModelExists($document);
        Storage::disk('registration_documents')->assertExists($document->path);
        $this->get(route('lto.show', $record))->assertOk()->assertDontSee('id="dealer-receipt-documents"', false);
    }

    public function test_unsigned_registration_without_or_cr_cannot_accept_receipt_uploads(): void
    {
        $record = $this->record();
        $record->importedRegistrationDocuments()->delete();
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file(),
        ])->assertNotFound();
        $page = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(0, $xpath->query('//section[@id="dealer-receipt-documents"]//form[@enctype="multipart/form-data"]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $this->assertDatabaseEmpty('dealer_receipt_documents');
    }

    public function test_receipt_document_undo_rechecks_registration_eligibility(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $record->update(['has_physical_plate' => false]);

        // Physical-plate confirmation is optional for a document-complete
        // closed registration, so the saved customer receipt document remains
        // undoable while the plate is still pending.
        $this->post(route('lto.receipt-documents.undo', [$record, $document]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        Storage::disk('registration_documents')->assertMissing($document->path);
    }

    #[DataProvider('invalidUploads')]
    public function test_invalid_uploads_do_not_save_documents(string $kind, string $errorField): void
    {
        $record = $this->record();
        $values = ['document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'document' => $this->file()];
        match ($kind) {
            'missing_file' => $values['document'] = null,
            'missing_type' => $values['document_type'] = null,
            'unknown_type' => $values['document_type'] = 'official_receipt',
            'text_disguised_as_pdf' => $values['document'] = UploadedFile::fake()->createWithContent('fake.pdf', 'plain text')->mimeType('text/plain'),
            'executable_extension' => $values['document'] = UploadedFile::fake()->createWithContent('document.php', "%PDF-1.4\nTest"),
            'too_large' => $values['document'] = UploadedFile::fake()->create('huge.pdf', 10241, 'application/pdf'),
        };
        $this->from(route('lto.show', $record))->post(route('lto.receipt-documents.upload', $record), $values)
            ->assertRedirect(route('lto.show', $record))->assertSessionHasErrorsIn('dealerReceiptDocuments', [$errorField]);
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles('dealer-receipts'));
    }

    public static function invalidUploads(): array
    {
        return [
            ['missing_file', 'document'], ['missing_type', 'document_type'], ['unknown_type', 'document_type'],
            ['text_disguised_as_pdf', 'document'], ['executable_extension', 'document'], ['too_large', 'document'],
        ];
    }

    #[DataProvider('imageTypes')]
    public function test_scanned_image_uploads_are_supported(string $extension, string $mime): void
    {
        $record = $this->record();
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->create('scan.'.$extension, 10, $mime),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($mime, $record->dealerReceiptDocuments()->sole()->mime_type);
    }

    public static function imageTypes(): array
    {
        return [['png', 'image/png'], ['jpg', 'image/jpeg'], ['jpeg', 'image/jpeg']];
    }

    public function test_missing_stored_file_returns_not_found(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        Storage::disk($document->disk)->delete($document->path);
        $this->get(route('lto.receipt-documents.download', [$record, $document]))->assertNotFound();
    }

    public function test_deleting_a_vehicle_and_resetting_lto_data_clean_up_dealer_documents(): void
    {
        $record = $this->record();
        $document = $this->upload($record);
        $other = $this->record();
        $kept = $this->upload($other);
        DB::transaction(fn () => $record->delete());
        $this->assertDatabaseMissing('dealer_receipt_documents', ['id' => $document->id]);
        Storage::disk('registration_documents')->assertMissing($document->path);
        Storage::disk('registration_documents')->assertExists($kept->path);
        Storage::disk('registration_documents')->put('dealer-receipts/orphan.pdf', 'orphan');
        Storage::disk('registration_documents')->put('unrelated/keep.pdf', 'keep');
        $counts = app(ResetLtoData::class)->reset([\App\Services\ResetLtoData::TARGET_ALL]);
        $this->assertSame(1, $counts['dealer_receipt_documents']);
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles('dealer-receipts'));
        Storage::disk('registration_documents')->assertExists('unrelated/keep.pdf');
    }

    private function record(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY RS',
            'customer' => 'Receipt Customer', 'cs_no' => 'DEALER-RECEIPT-'.Str::uuid(),
            'engine_no' => 'ENGINE-123', 'chassis_no' => 'CHASSIS-123',
            'status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true,
        ], $overrides));
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
            ]);
        }

        $this->transmitCustomerRecord($record);

        return $record;
    }

    private function upload(LtoRecord $record, string $type = DealerReceiptDocument::SIGNED_RECEIPT): DealerReceiptDocument
    {
        $this->post(route('lto.receipt-documents.upload', $record), [
            'document_type' => $type, 'document' => $this->file(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $record->dealerReceiptDocuments()->where('document_type', $type)->sole();
    }

    private function saveReceiving(LtoRecord $record): void
    {
        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function file(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('signed-receipt.pdf', "%PDF-1.4\nSigned printed receipt");
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
