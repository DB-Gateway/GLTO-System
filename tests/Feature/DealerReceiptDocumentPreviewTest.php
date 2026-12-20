<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DealerReceiptDocumentPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    #[DataProvider('supportedDocuments')]
    public function test_dealer_can_preview_saved_documents_inline_with_exact_bytes_and_safe_headers(string $mime, string $bytes): void
    {
        [$record, $document] = $this->document($mime, $bytes);
        $response = $this->get(route('lto.receipt-documents.preview', [$record, $document]))
            ->assertOk()->assertHeader('Content-Type', $mime)
            ->assertHeader('Content-Disposition', 'inline; filename="dealer-receipt-document"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($bytes, $response->streamedContent());
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public static function supportedDocuments(): array
    {
        return [
            'PDF' => ['application/pdf', "%PDF-1.4\nSigned receipt\n%%EOF"],
            'JPEG' => ['image/jpeg', "\xFF\xD8\xFF\xE0signed receipt\xFF\xD9"],
            'PNG' => ['image/png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')],
        ];
    }

    #[DataProvider('nonDealerRoles')]
    public function test_other_roles_cannot_use_the_dealer_preview_endpoint(string $role): void
    {
        [$record, $document] = $this->document();
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($user)->get(route('lto.receipt-documents.preview', [$record, $document]))->assertForbidden();
    }

    public static function nonDealerRoles(): array
    {
        return array_map(fn (string $role) => [$role], [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR,
            User::ROLE_IT_ADMIN, User::ROLE_CNC]);
    }

    public function test_guests_and_inactive_dealers_cannot_preview_documents(): void
    {
        [$record, $document] = $this->document();
        $url = route('lto.receipt-documents.preview', [$record, $document]);
        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
        $this->dealer->update(['status' => 'inactive']);
        $this->actingAs($this->dealer)->get($url)->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_foreign_branch_foreign_area_and_hidden_linked_requests_cannot_be_previewed(): void
    {
        [$record, $document] = $this->document();
        $url = route('lto.receipt-documents.preview', [$record, $document]);
        $record->update(['branch' => 'HONDA PASIG']);
        $this->get($url)->assertNotFound();
        $record->update(['branch' => 'HONDA MAKATI', 'region' => 'CEBU']);
        $this->get($url)->assertNotFound();
        $record->update(['region' => 'NCR']);
        $request = PaymentRequest::create([
            'rfp_number' => 'HIDDEN-PREVIEW-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'CEBU', 'brand' => 'HONDA', 'status' => 'Closed',
            'requested_by' => $this->dealer->id, 'requested_date' => now()->toDateString(),
        ]);
        $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
        $this->get($url)->assertNotFound();
    }

    public function test_document_id_cannot_be_used_under_another_record(): void
    {
        [$record, $document] = $this->document();
        [$other] = $this->document();
        $this->get(route('lto.receipt-documents.preview', [$other, $document]))->assertNotFound();
        $this->get(route('lto.receipt-documents.preview', [$record, $document]))->assertOk();
    }

    public function test_missing_file_returns_not_found_and_unsupported_types_are_rejected(): void
    {
        [$record, $document] = $this->document();
        $url = route('lto.receipt-documents.preview', [$record, $document]);
        Storage::disk($document->disk)->delete($document->path);
        $this->get($url)->assertNotFound();
        $this->assertModelExists($document);
        $document->update(['mime_type' => 'text/html']);
        $this->get($url)->assertUnsupportedMediaType();
    }

    public function test_cnc_download_access_remains_available_without_dealer_preview_permission(): void
    {
        [$record, $document] = $this->document();
        $record->update(['outstanding_balance' => 100]);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $this->actingAs($cnc)->get(route('lto.receipt-documents.download', [$record, $document]))->assertOk()->assertDownload($document->original_name);
        $this->get(route('lto.receipt-documents.preview', [$record, $document]))->assertForbidden();
    }

    private function document(string $mime = 'application/pdf', string $bytes = "%PDF-1.4\nSigned receipt"): array
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Preview Customer', 'cs_no' => 'DEALER-PREVIEW-'.Str::uuid(), 'status' => 'Closed',
        ]);
        $path = 'dealer-receipts/'.$record->id.'/receipt';
        Storage::disk('registration_documents')->put($path, $bytes);
        $document = $record->dealerReceiptDocuments()->create([
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'registration_documents', 'path' => $path, 'original_name' => 'signed-receipt.pdf',
            'mime_type' => $mime, 'size' => strlen($bytes), 'uploaded_by' => $this->dealer->id,
        ]);

        return [$record, $document];
    }
}
