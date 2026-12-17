<?php

namespace Tests\Feature;

use App\Models\AccountAreaAccess;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BankTransmittalReceiptModalTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'bank_receipt_modal_test_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_pending_transit_modal_exposes_preview_urls_and_batch_upload_returns_clickable_receipt_metadata(): void
    {
        AccountAreaAccess::flush();

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = LtoRecord::create([
            'cs_no' => 'CNC-MODAL-01',
            'customer' => 'JANE DOE',
            'brand' => 'HONDA',
            'model' => 'CIVIC',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'engine_no' => 'ENG-'.Str::upper(Str::random(6)),
            'chassis_no' => 'CHS-'.Str::upper(Str::random(6)),
            'plate_assignment' => 'ABC 1234',
            'mv_file_no' => '1301-000001',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'financing_company' => 'BDO',
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
            'created_by' => $staff->id,
            'updated_by' => $staff->id,
        ]);

        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $docType) {
            $path = "imported-registrations/{$record->id}/{$docType}.pdf";
            Storage::disk($this->disk)->put($path, '%PDF-1.4 doc');
            ImportedRegistrationDocument::create([
                'lto_record_id' => $record->id,
                'document_type' => $docType,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($form, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));

        $expectedPreviewUrl = route('customer-transmittals.bank-receipt.preview', $form);
        $expectedDownloadUrl = route('customer-transmittals.bank-receipt.preview', [$form, 'download' => 1]);

        $this->actingAs($cnc)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertSee('class="modal-card bank-transmittal-receipt-modal-card"', false)
            ->assertSee('data-bank-receipt-modal-undo hidden disabled', false)
            ->assertSee('data-bank-receipt-modal-submit>Upload Transmittal Receipt</button>', false)
            ->assertSee('data-bank-receipt-preview-url="'.$expectedPreviewUrl.'"', false)
            ->assertSee('data-bank-receipt-download-url="'.$expectedDownloadUrl.'"', false);

        $uploadResponse = $this->actingAs($cnc)->post(route('customer-transmittals.bank-transmittal.batch'), [
            '_method' => 'PATCH',
            'record_ids' => [$record->id],
            'completed' => 1,
            'confirmed' => 1,
            'bank_receipt' => UploadedFile::fake()->createWithContent('bdo-receipt.pdf', '%PDF-1.4 receipt'),
        ], ['Accept' => 'application/json']);

        $uploadResponse->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('receipt.preview_url', $expectedPreviewUrl)
            ->assertJsonPath('receipt.download_url', $expectedDownloadUrl)
            ->assertJsonPath('receipt.filename', 'bdo-receipt.pdf')
            ->assertJsonPath('receipt.mime_type', 'application/pdf')
            ->assertJsonPath("receipts_by_record.{$record->id}.preview_url", $expectedPreviewUrl)
            ->assertJsonPath("receipts_by_record.{$record->id}.filename", 'bdo-receipt.pdf');

        // Preview URL returned in JSON is directly previewable by CNC.
        $this->actingAs($cnc)->get($expectedPreviewUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
