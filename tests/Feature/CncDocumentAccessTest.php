<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CncDocumentAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nCNC document access fixture\n%%EOF\n";

    private User $cnc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('registration_documents');
        $this->cnc = User::factory()->create([
            'role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON,
        ]);
        $this->actingAs($this->cnc);
    }

    public static function documentContexts(): array
    {
        return ['dealer receipt' => ['dealer'], 'imported OR/CR' => ['imported'], 'request OR/CR' => ['registration']];
    }

    #[DataProvider('documentContexts')]
    public function test_cnc_can_view_and_download_only_its_areas_dealer_and_staff_uploads(string $context): void
    {
        $manila = $this->document($context, 'NCR');
        $cebu = $this->document($context, 'CEBU');
        $vismin = User::factory()->create(['role' => User::ROLE_CNC, 'region' => User::CNC_VISMIN]);

        foreach ([[$this->cnc, $manila, $cebu], [$vismin, $cebu, $manila]] as [$cnc, $fixture, $foreign]) {
            $response = $this->actingAs($cnc)->get($fixture['show'])->assertOk()
                ->assertSee($fixture['document']->original_name)
                ->assertSee($fixture['download'], false);
            $response->assertDontSee('type="file"', false)
                ->assertDontSee('action="'.$fixture['upload'].'"', false)
                ->assertDontSee('Choose a replacement');
            $download = $this->get($fixture['download'])->assertOk()
                ->assertDownload($fixture['document']->original_name);
            $this->assertSame(self::PDF, $download->streamedContent());
            if (isset($fixture['preview'])) {
                $response->assertSee($fixture['preview'], false);
                $preview = $this->get($fixture['preview'])->assertOk()
                    ->assertHeader('Content-Disposition', 'inline; filename="registration-document"');
                $this->assertSame(self::PDF, $preview->streamedContent());
                $this->get($foreign['preview'])->assertForbidden();
            }
            $this->get($foreign['show'])->assertStatus($context === 'registration' ? 403 : 404);
            $this->get($foreign['download'])->assertStatus($context === 'dealer' ? 404 : 403);
        }
    }

    #[DataProvider('documentContexts')]
    public function test_cnc_cannot_upload_replace_or_remove_documents(string $context): void
    {
        $fixture = $this->document($context, 'NCR');
        $before = $fixture['document']->fresh()->getAttributes();
        $this->post($fixture['upload'], [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('replacement.pdf', self::PDF),
            'official_receipt' => UploadedFile::fake()->createWithContent('replacement-or.pdf', self::PDF),
        ])->assertForbidden();
        if (isset($fixture['undo'])) {
            $this->post($fixture['undo'])->assertForbidden();
        }
        $this->assertSame($before, $fixture['document']->fresh()->getAttributes());
        $this->assertSame(self::PDF, Storage::disk('registration_documents')->get($fixture['document']->path));
    }

    #[DataProvider('documentContexts')]
    public function test_cnc_cannot_fetch_a_document_under_a_different_vehicle_or_item(string $context): void
    {
        $fixture = $this->document($context, 'NCR');
        $other = $this->document($context, 'PALAWAN');
        $parameters = match ($context) {
            'registration' => [$other['rfp'], $other['item'], $fixture['document']],
            default => [$other['record'], $fixture['document']],
        };
        $route = match ($context) {
            'dealer' => 'lto.receipt-documents.download',
            'imported' => 'lto.imported-registration.download',
            'registration' => 'rfp.registration.download',
        };
        $this->get(route($route, $parameters))->assertNotFound();
    }

    #[DataProvider('documentContexts')]
    public function test_inactive_cnc_cannot_download_documents(string $context): void
    {
        $fixture = $this->document($context, 'NCR');
        $this->cnc->update(['status' => 'inactive']);
        $this->get($fixture['download'])->assertRedirect(route('login'));
    }

    public function test_cnc_cannot_download_transfer_supporting_documents(): void
    {
        $fixture = $this->document('imported', 'CEBU');
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $fixture['record']->id, 'from_area' => 'CEBU', 'to_area' => 'DAVAO',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $fixture['uploader']->id,
        ]);
        $document = $transfer->documents()->create($this->metadata('transfer-support.pdf'));
        $this->get(route('transfers.documents.download', [$transfer, $document]))->assertForbidden();
        $this->get(route('transfers.documents.preview', [$transfer, $document]))->assertForbidden();
    }

    private function document(string $context, string $area): array
    {
        $uploader = User::factory()->create([
            'role' => $context === 'dealer' ? User::ROLE_DEALERS : User::ROLE_LTO_STAFF,
            'status' => 'active', 'region' => $area,
        ]);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => $area, 'region' => $area, 'model' => 'CITY',
            'customer' => 'CNC document customer', 'cs_no' => 'CNC-'.Str::uuid(),
            'engine_no' => 'ENGINE-'.Str::uuid(), 'chassis_no' => 'CHASSIS-'.Str::uuid(),
            'created_by' => $uploader->id, 'status' => $context === 'registration' ? 'Under Registration' : 'Closed',
            'yana_status' => $context === 'registration' ? 'For Request' : 'Closed',
            'imported_closed_at' => $context === 'registration' ? null : now(),
            'imported_closed_by' => $context === 'registration' ? null : $uploader->id,
            'has_physical_plate' => false,
        ]);
        $metadata = $this->metadata($context.'-'.$area.'.pdf') + [
            'uploaded_by' => $uploader->id,
            'document_type' => $context === 'dealer' ? DealerReceiptDocument::SIGNED_RECEIPT : ImportedRegistrationDocument::OFFICIAL_RECEIPT,
        ];

        if ($context === 'dealer') {
            $document = $record->dealerReceiptDocuments()->create($metadata);

            return compact('record', 'document', 'uploader') + [
                'show' => route('lto.show', $record),
                'download' => route('lto.receipt-documents.download', [$record, $document]),
                'upload' => route('lto.receipt-documents.upload', $record),
                'undo' => route('lto.receipt-documents.undo', [$record, $document]),
            ];
        }

        if ($context === 'imported') {
            $document = $record->importedRegistrationDocuments()->create($metadata);

            return compact('record', 'document', 'uploader') + [
                'show' => route('lto.show', $record),
                'download' => route('lto.imported-registration.download', [$record, $document]),
                'preview' => route('lto.imported-registration.preview', [$record, $document]),
                'upload' => route('lto.imported-registration.upload', $record),
                'undo' => route('lto.imported-registration.undo', [$record, $document]),
            ];
        }

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CNC-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'from_region' => $area, 'brand' => 'HONDA', 'request_series_code' => 'Hon '.$area.' 11 001 26',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO '.$area, 'total_amount' => 800,
            'status' => 'Processing', 'requested_by' => $uploader->id, 'requested_date' => '2026-11-04',
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id, 'amount' => 800, 'item_description' => 'LTO registration fees',
        ]);
        $document = $item->registrationDocuments()->create($metadata);

        return compact('record', 'rfp', 'item', 'document', 'uploader') + [
            'show' => route('rfp.show', $rfp),
            'download' => route('rfp.registration.download', [$rfp, $item, $document]),
            'preview' => route('rfp.registration.preview', [$rfp, $item, $document]),
            'upload' => route('rfp.registration.upload', [$rfp, $item]),
            'undo' => route('rfp.registration.undo', [$rfp, $item, $document]),
        ];
    }

    private function metadata(string $name): array
    {
        $path = 'cnc-tests/'.Str::uuid().'.pdf';
        Storage::disk('registration_documents')->put($path, self::PDF);

        return ['disk' => 'registration_documents', 'path' => $path, 'original_name' => $name,
            'mime_type' => 'application/pdf', 'size' => strlen(self::PDF)];
    }
}
