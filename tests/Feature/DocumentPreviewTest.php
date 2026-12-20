<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    public static function contexts(): array
    {
        return ['imported LTO record' => ['lto'], 'RFP registration' => ['rfp']];
    }

    public static function documentFormats(): array
    {
        return [
            'imported PNG' => ['lto', 'image/png'],
            'imported PDF' => ['lto', 'application/pdf'],
            'RFP PNG' => ['rfp', 'image/png'],
            'RFP PDF' => ['rfp', 'application/pdf'],
        ];
    }

    #[DataProvider('contexts')]
    public function test_show_page_connects_saved_documents_to_the_shared_viewer(string $context): void
    {
        $fixture = $this->document($context);

        $response = $this->actingAs($fixture['staff'])->followingRedirects()->get($fixture['show'])->assertOk()
            ->assertSee('data-document-viewer="'.$context.'"', false)
            ->assertSee('data-viewer-loading', false)
            ->assertSee('data-viewer-error', false)
            ->assertSee('data-viewer-retry', false)
            ->assertSee('data-viewer-image', false)
            ->assertSee('data-viewer-frame', false)
            ->assertSee($context.'-doc-preview-trigger', false)
            ->assertSee('data-preview-url="'.$fixture['preview'].'"', false)
            ->assertSee('data-download-url="'.$fixture['download'].'"', false)
            ->assertSee('css/document-viewer.css', false)
            ->assertSee('js/document-viewer.js', false);

        $this->assertSame(1, substr_count($response->getContent(), 'src="'.asset('js/document-viewer.js').'?'));
        $this->assertSame(1, substr_count($response->getContent(), 'data-document-viewer="'.$context.'"'));
    }

    #[DataProvider('documentFormats')]
    public function test_preview_streams_the_exact_saved_bytes_and_mime_for_an_authorized_owner(string $context, string $mime): void
    {
        $fixture = $this->document($context, $mime);

        $response = $this->actingAs($fixture['staff'])->get($fixture['preview'])
            ->assertOk()
            ->assertHeader('Content-Type', $mime)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'inline; filename="registration-document"');

        $this->assertSame($fixture['bytes'], $response->streamedContent());
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    #[DataProvider('contexts')]
    public function test_missing_saved_file_returns_404_instead_of_a_successful_empty_document(string $context): void
    {
        $fixture = $this->document($context);
        Storage::disk('registration_documents')->delete($fixture['document']->path);

        $this->actingAs($fixture['staff'])->get($fixture['preview'])->assertNotFound();
        $this->assertModelExists($fixture['document']);
    }

    #[DataProvider('contexts')]
    public function test_document_preview_requires_a_signed_in_user(string $context): void
    {
        $fixture = $this->document($context);

        $this->get($fixture['preview'])->assertRedirect(route('login'));
    }

    #[DataProvider('contexts')]
    public function test_another_staff_member_in_the_same_area_cannot_fetch_the_owners_document(string $context): void
    {
        $fixture = $this->document($context);
        $otherStaff = $this->staff();

        $this->actingAs($otherStaff)->get($fixture['preview'])->assertForbidden();
        Storage::disk('registration_documents')->assertExists($fixture['document']->path);
    }

    #[DataProvider('contexts')]
    public function test_supervisor_from_another_area_cannot_fetch_a_document(string $context): void
    {
        $fixture = $this->document($context);
        $otherArea = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'VISMIN',
        ]);

        $this->actingAs($otherArea)->get($fixture['preview'])->assertForbidden();
    }

    #[DataProvider('contexts')]
    public function test_inactive_document_owner_cannot_fetch_a_document(string $context): void
    {
        $fixture = $this->document($context);
        $fixture['staff']->update(['status' => 'inactive']);

        $this->actingAs($fixture['staff'])->get($fixture['preview'])->assertRedirect(route('login'));
    }

    #[DataProvider('contexts')]
    public function test_a_document_cannot_be_previewed_under_a_different_record_or_request(string $context): void
    {
        $fixture = $this->document($context);
        $other = $this->document($context, staff: $fixture['staff']);
        $parameters = $context === 'lto'
            ? [$other['record'], $fixture['document']]
            : [$other['rfp'], $other['item'], $fixture['document']];
        $route = $context === 'lto' ? 'lto.imported-registration.preview' : 'rfp.registration.preview';

        $this->actingAs($fixture['staff'])->get(route($route, $parameters))->assertNotFound();
    }

    #[DataProvider('contexts')]
    public function test_unsupported_document_types_are_rejected_before_streaming(string $context): void
    {
        $fixture = $this->document($context);
        $fixture['document']->update(['mime_type' => 'text/html']);

        $this->actingAs($fixture['staff'])->get($fixture['preview'])->assertStatus(415);
    }

    private function staff(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
    }

    private function document(string $context, string $mime = 'image/png', ?User $staff = null): array
    {
        $staff ??= $this->staff();
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'NCR', 'region' => 'NCR',
            'model' => 'CITY', 'color' => 'White', 'customer' => 'DOCUMENT OWNER',
            'cs_no' => 'PREVIEW-'.Str::uuid(), 'engine_no' => 'ENGINE-'.Str::uuid(),
            'chassis_no' => 'CHASSIS-'.Str::uuid(), 'created_by' => $staff->id,
            'status' => $context === 'lto' ? 'Closed' : 'Under Registration',
            'yana_status' => 'Registered',
            'imported_closed_at' => $context === 'lto' ? now() : null,
            'imported_closed_by' => $context === 'lto' ? $staff->id : null,
        ]);
        $bytes = $mime === 'application/pdf' ? self::PDF : base64_decode(self::PNG);
        $path = 'preview-tests/'.Str::uuid().($mime === 'application/pdf' ? '.pdf' : '.png');
        Storage::disk('registration_documents')->put($path, $bytes);
        $metadata = [
            'document_type' => ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents', 'path' => $path,
            'original_name' => $mime === 'application/pdf' ? 'DOCUMENT OWNER OR.pdf' : 'DOCUMENT OWNER OR.png',
            'mime_type' => $mime, 'size' => strlen($bytes), 'uploaded_by' => $staff->id,
        ];

        if ($context === 'lto') {
            $document = $record->importedRegistrationDocuments()->create($metadata);

            return compact('staff', 'record', 'document', 'bytes') + [
                'show' => route('lto.show', $record),
                'preview' => route('lto.imported-registration.preview', [$record, $document]),
                'download' => route('lto.imported-registration.download', [$record, $document]),
            ];
        }

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-PREVIEW-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR', 'brand' => 'HONDA', 'request_series_code' => 'PREVIEW-'.Str::uuid(),
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'total_amount' => 800,
            'status' => 'Processing', 'requested_by' => $staff->id, 'requested_date' => '2026-10-28',
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'amount' => 800, 'item_description' => 'LTO registration fees',
        ]);
        $document = $item->registrationDocuments()->create($metadata);

        return compact('staff', 'record', 'rfp', 'item', 'document', 'bytes') + [
            'show' => route('rfp.show', $rfp),
            'preview' => route('rfp.registration.preview', [$rfp, $item, $document]),
            'download' => route('rfp.registration.download', [$rfp, $item, $document]),
        ];
    }
}
