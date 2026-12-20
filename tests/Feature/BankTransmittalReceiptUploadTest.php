<?php

namespace Tests\Feature;

use App\Models\AccountAreaAccess;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\RoleAccessManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BankTransmittalReceiptUploadTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'bank_receipt_test_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_cnc_can_upload_preview_and_undo_bank_transmittal_receipt_and_sync_completion(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => null]);
        $itAdmin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'region' => null]);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record1 = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-RCPT-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 250000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
        ]);
        $record2 = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-RCPT-02',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $workflow->create($staff, [$record1->id, $record2->id], CustomerTransmittal::TYPE_FINANCING);

        // Before LTO uploads the signed transmittal scan, Bank Transmittal Receipt upload is locked.
        $this->actingAs($cnc)->followingRedirects()->get(route('customer-transmittals.show', $cncForm))
            ->assertOk()
            ->assertSeeText('Bank/Company Transmittal')
            ->assertSeeText('Locked');

        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('bank-receipt.pdf', '%PDF-1.4 receipt'),
        ])->assertSessionHasErrors('bank_receipt');

        // LTO uploads signed transmittal scan.
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 cnc'));
        $cncForm->refresh();

        // Non-CNC users cannot upload the Bank Transmittal Receipt.
        $this->actingAs($staff)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('bank-receipt.pdf', '%PDF-1.4 receipt'),
        ])->assertForbidden();
        $this->actingAs($dealer)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('bank-receipt.pdf', '%PDF-1.4 receipt'),
        ])->assertForbidden();

        // Invalid file type is rejected.
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('notes.txt', 'plain text'),
        ])->assertSessionHasErrors('bank_receipt');

        // CNC sees the upload form and uploads the Bank Transmittal Receipt.
        $this->actingAs($cnc)->followingRedirects()->get(route('customer-transmittals.show', $cncForm))
            ->assertOk()
            ->assertSeeText('Upload Transmittal Receipt');

        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('bdo-transmittal-receipt.pdf', '%PDF-1.4 bank receipt'),
        ])->assertRedirect(route('lto.show', [
            'record' => $record1,
            'section' => 'transmittal',
            'transmittal_id' => $cncForm->id,
            'from' => 'transmittals',
        ]).'#bankTransmittalReceipt')
            ->assertSessionHas('success');

        $cncForm->refresh();
        $record1->refresh();
        $record2->refresh();

        $this->assertTrue($cncForm->hasBankReceipt());
        $this->assertSame('bdo-transmittal-receipt.pdf', $cncForm->bank_receipt_original_name);
        $this->assertSame($cnc->id, $cncForm->bank_receipt_uploaded_by);
        Storage::disk($this->disk)->assertExists($cncForm->bank_receipt_path);

        // Both linked vehicles are automatically marked Bank Transmittal Completed.
        $this->assertTrue($record1->hasBankTransmittalCompleted());
        $this->assertTrue($record2->hasBankTransmittalCompleted());
        $this->assertSame($cnc->id, $record1->bank_transmittal_completed_by);
        $this->assertSame($cnc->id, $record2->bank_transmittal_completed_by);

        // Duplicate upload is rejected with 409.
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('second.pdf', '%PDF-1.4 second'),
        ])->assertStatus(409);

        // Only CNC can preview and download the Bank Transmittal Receipt.
        $this->actingAs($cnc)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($cnc)->get(route('customer-transmittals.bank-receipt.preview', [$cncForm, 'download' => 1]))
            ->assertOk();

        // Non-CNC roles (LTO Staff, LTO Admin, IT Admin, Dealer) cannot preview/download the Bank Transmittal Receipt.
        foreach ([$staff, $ltoAdmin, $itAdmin, $dealer] as $nonCnc) {
            $this->actingAs($nonCnc)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))
                ->assertForbidden();
        }

        // LTO Staff does NOT see the Bank Transmittal Receipt card on the transmittal page, and still cannot undo the signed scan while receipt exists.
        $this->actingAs($staff)->followingRedirects()->get(route('customer-transmittals.show', $cncForm))
            ->assertOk()
            ->assertDontSeeText('bdo-transmittal-receipt.pdf')
            ->assertDontSeeText('Bank Transmittal Receipt')
            ->assertDontSeeText('Upload Bank Transmittal Receipt');

        $this->actingAs($staff)->post(route('customer-transmittals.undo', $cncForm))
            ->assertSessionHasErrors('document');

        // CNC vehicle show page exposes the View Bank Transmittal Receipt button.
        $this->actingAs($cnc)->get(route('lto.show', $record1))
            ->assertOk()
            ->assertSeeText('Transmittal to Bank/Company');

        // Non-CNC cannot undo the Bank Transmittal Receipt.
        $this->actingAs($staff)->post(route('customer-transmittals.bank-receipt.undo', $cncForm))
            ->assertForbidden();

        // CNC undoes the Bank Transmittal Receipt upload -> file removed and completion reverted.
        $oldPath = $cncForm->bank_receipt_path;
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.undo', $cncForm))
            ->assertRedirect(route('lto.show', [
                'record' => $record1,
                'section' => 'transmittal',
                'transmittal_id' => $cncForm->id,
                'from' => 'transmittals',
            ]).'#bankTransmittalReceipt')
            ->assertSessionHas('success');

        $cncForm->refresh();
        $record1->refresh();
        $record2->refresh();

        $this->assertFalse($cncForm->hasBankReceipt());
        $this->assertNull($cncForm->bank_receipt_path);
        Storage::disk($this->disk)->assertMissing($oldPath);
        $this->assertFalse($record1->hasBankTransmittalCompleted());
        $this->assertFalse($record2->hasBankTransmittalCompleted());
        $this->assertNull($record1->bank_transmittal_completed_at);
        $this->assertNull($record2->bank_transmittal_completed_at);

        // Preview now returns 404.
        $this->actingAs($cnc)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))
            ->assertNotFound();
    }

    public function test_cnc_can_upload_bank_receipt_on_document_scoped_original_cr_transmittal(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-DOC-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 420000,
            'financing_company' => 'BPI',
            'has_original_cr' => true,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $workflow->create(
            $staff,
            [$record->id],
            CustomerTransmittal::TYPE_ORIGINAL_CR,
            null,
            null,
            ['destination' => 'cnc', 'original_cr' => true, 'physical_plate' => false]
        );
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('orig-cr-cnc.pdf', '%PDF-1.4 cnc'));
        $cncForm->refresh();

        $this->assertTrue($cncForm->isDocumentScoped());
        $this->assertTrue($cncForm->isCncDestination());

        // Upload a PNG image receipt.
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->image('receipt-scan.png', 600, 400),
            'return_record_id' => $record->id,
        ])->assertRedirect(route('lto.show', [
            'record' => $record,
            'section' => 'transmittal',
            'transmittal_id' => $cncForm->id,
        ]).'#section-transmittal');

        $cncForm->refresh();
        $record->refresh();

        $this->assertTrue($cncForm->hasBankReceipt());
        $this->assertTrue($record->hasBankTransmittalCompleted());

        $this->actingAs($cnc)->followingRedirects()->get(route('customer-transmittals.show', $cncForm))
            ->assertOk()
            ->assertSeeText('Transmittal Receipt')
            ->assertSeeText('receipt-scan.png');
    }

    public function test_dealer_transmittal_rejects_bank_receipt_upload(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $cashRecord = $this->readyImportedRecord($staff, [
            'cs_no' => 'DEALER-ONLY-01',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => false,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $dealerForm = $workflow->create($staff, [$cashRecord->id], CustomerTransmittal::TYPE_CASH);
        $workflow->upload($dealerForm, $staff, UploadedFile::fake()->createWithContent('dealer.pdf', '%PDF-1.4 dealer'));

        // CNC cannot see or upload a bank receipt to a Dealer transmittal (404 from visibleTransmittals).
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-receipt.upload', $dealerForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 receipt'),
        ])->assertNotFound();
    }

    public function test_bank_transmittal_receipt_respects_cnc_area_access_configured_in_fees(): void
    {
        AccountAreaAccess::flush();

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cncLuzon = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $cncVismin = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_VISMIN]);

        $ncrRecord = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-AREA-NCR-01',
            'region' => 'NCR',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 350000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cncForm = $workflow->create($staff, [$ncrRecord->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('ncr-cnc.pdf', '%PDF-1.4 ncr'));
        $cncForm->refresh();

        // By default in Fees > Role Access, NCR is assigned to LUZON (not VISMIN).
        $this->actingAs($cncVismin)->get(route('customer-transmittals.show', $cncForm))->assertNotFound();
        $this->actingAs($cncVismin)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('vismin-attempt.pdf', '%PDF-1.4 attempt'),
        ])->assertNotFound();

        // Reassign NCR in Fees > Role Access (account_area_access) from LUZON to VISMIN.
        RoleAccessManager::saveAccountRow('NCR', true, true, [User::CNC_VISMIN]);

        // CNC Luzon can no longer access, upload, or preview the NCR Bank Transmittal Receipt.
        $this->assertFalse($workflow->canAccessBankTransmittal($cncLuzon, $cncForm));
        $this->actingAs($cncLuzon)->get(route('customer-transmittals.show', $cncForm))->assertNotFound();
        $this->actingAs($cncLuzon)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('luzon-blocked.pdf', '%PDF-1.4 blocked'),
        ])->assertNotFound();

        // CNC VisMin now has access to NCR and can upload, preview, and undo the Bank Transmittal Receipt.
        $this->assertTrue($workflow->canAccessBankTransmittal($cncVismin, $cncForm));
        $this->actingAs($cncVismin)->followingRedirects()->get(route('customer-transmittals.show', $cncForm))
            ->assertOk()
            ->assertSeeText('Transmittal Receipt')
            ->assertSeeText('Upload Transmittal Receipt');

        $this->actingAs($cncVismin)->post(route('customer-transmittals.bank-receipt.upload', $cncForm), [
            'bank_receipt' => UploadedFile::fake()->createWithContent('vismin-ncr-receipt.pdf', '%PDF-1.4 vismin'),
        ])->assertRedirect(route('lto.show', [
            'record' => $ncrRecord,
            'section' => 'transmittal',
            'transmittal_id' => $cncForm->id,
            'from' => 'transmittals',
        ]).'#bankTransmittalReceipt');

        $cncForm->refresh();
        $this->assertTrue($cncForm->hasBankReceipt());
        $this->actingAs($cncVismin)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))->assertOk();
        $this->actingAs($cncLuzon)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))->assertNotFound();

        // Revoking VISMIN access to NCR blocks preview and undo immediately.
        RoleAccessManager::saveAccountRow('NCR', true, true, []);
        $this->assertFalse($workflow->canAccessBankTransmittal($cncVismin, $cncForm));
        $this->actingAs($cncVismin)->get(route('customer-transmittals.bank-receipt.preview', $cncForm))->assertNotFound();
        $this->actingAs($cncVismin)->post(route('customer-transmittals.bank-receipt.undo', $cncForm))->assertNotFound();
    }

    public function test_cnc_table_modal_and_grouped_batch_bank_transmittal_requires_and_stores_receipt(): void
    {
        AccountAreaAccess::flush();

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $cncVismin = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_VISMIN]);

        $record1 = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-GRP-01',
            'region' => 'NCR',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'financing_company' => 'BDO',
            'has_original_cr' => true,
        ]);
        $record2 = $this->readyImportedRecord($staff, [
            'cs_no' => 'CNC-GRP-02',
            'region' => 'NCR',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 400000,
            'financing_company' => 'BPI',
            'has_original_cr' => true,
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form1 = $workflow->create($staff, [$record1->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($form1, $staff, UploadedFile::fake()->createWithContent('signed-1.pdf', '%PDF-1.4 form1'));
        $form2 = $workflow->create($staff, [$record2->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($form2, $staff, UploadedFile::fake()->createWithContent('signed-2.pdf', '%PDF-1.4 form2'));

        // CNC transmittals table renders the Bank Transmittal Receipt modal with .rfp-registration-file upload container.
        $this->actingAs($cnc)->get(route('customer-transmittals.index'))
            ->assertOk()
            ->assertSee('id="bank-transmittal-receipt-modal"', false)
            ->assertSee('class="bank-receipt-upload-card"', false)
            ->assertSee('name="bank_receipt"', false)
            ->assertSee('data-bank-transmittal-batch-url="'.route('customer-transmittals.bank-transmittal.batch').'"', false);

        // Non-CNC table does NOT render the Bank Transmittal Receipt modal.
        $this->actingAs($staff)->get(route('customer-transmittals.index'))
            ->assertOk()
            ->assertDontSee('id="bank-transmittal-receipt-modal"', false);

        // Confirming Bank Transmittal without uploading a receipt file is rejected with 422.
        $this->actingAs($cnc)->patchJson(route('customer-transmittals.bank-transmittal.batch'), [
            'record_ids' => [$record1->id, $record2->id],
            'completed' => true,
            'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('bank_receipt');

        // CNC VisMin (no NCR area access in Fees > Role Access) cannot confirm NCR vehicles.
        $this->actingAs($cncVismin)->post(route('customer-transmittals.bank-transmittal.batch'), [
            '_method' => 'PATCH',
            'record_ids' => [$record1->id],
            'completed' => 1,
            'confirmed' => 1,
            'bank_receipt' => UploadedFile::fake()->createWithContent('vismin.pdf', '%PDF-1.4 vismin'),
        ], ['Accept' => 'application/json'])->assertNotFound();

        // Grouped upload via POST + _method=PATCH confirms BOTH vehicles across BOTH CNC transmittal forms.
        $this->actingAs($cnc)->post(route('customer-transmittals.bank-transmittal.batch'), [
            '_method' => 'PATCH',
            'record_ids' => [$record1->id, $record2->id],
            'completed' => 1,
            'confirmed' => 1,
            'bank_receipt' => UploadedFile::fake()->createWithContent('grouped-receipt.pdf', '%PDF-1.4 grouped'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('uploaded_forms', 2);

        $form1->refresh();
        $form2->refresh();
        $record1->refresh();
        $record2->refresh();

        $this->assertTrue($record1->hasBankTransmittalCompleted());
        $this->assertTrue($record2->hasBankTransmittalCompleted());
        $this->assertTrue($form1->hasBankReceipt());
        $this->assertTrue($form2->hasBankReceipt());
        $this->assertSame('grouped-receipt.pdf', $form1->bank_receipt_original_name);
        $this->assertSame('grouped-receipt.pdf', $form2->bank_receipt_original_name);
        $this->assertNotSame($form1->bank_receipt_path, $form2->bank_receipt_path);
        Storage::disk($this->disk)->assertExists($form1->bank_receipt_path);
        Storage::disk($this->disk)->assertExists($form2->bank_receipt_path);

        // Batch undo reverts completion AND cleans up the receipt files on both forms.
        $path1 = $form1->bank_receipt_path;
        $path2 = $form2->bank_receipt_path;
        $this->actingAs($cnc)->patchJson(route('customer-transmittals.bank-transmittal.batch'), [
            'record_ids' => [$record1->id, $record2->id],
            'completed' => false,
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('completed', false);

        $form1->refresh();
        $form2->refresh();
        $record1->refresh();
        $record2->refresh();

        $this->assertFalse($record1->hasBankTransmittalCompleted());
        $this->assertFalse($record2->hasBankTransmittalCompleted());
        $this->assertFalse($form1->hasBankReceipt());
        $this->assertFalse($form2->hasBankReceipt());
        Storage::disk($this->disk)->assertMissing($path1);
        Storage::disk($this->disk)->assertMissing($path2);
    }

    private function readyImportedRecord(User $staff, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_merge([
            'cs_no' => 'CS-'.Str::upper(Str::random(6)),
            'customer' => 'TEST CUSTOMER',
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
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
            'created_by' => $staff->id,
            'updated_by' => $staff->id,
        ], $overrides));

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

        return $record;
    }
}
