<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\AdminArchivedDocumentCleanup;
use App\Services\AdminRecordMaintenance;
use App\Services\AdminTransferUndo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminTimelineUndoTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_is_required_for_request_undo(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-UNDO', 'request_series_code' => 'UNDO-1',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'NCR', 'status' => 'Approved', 'total_amount' => 1]);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->actingAs($admin)->post(route('rfp.undo', $rfp), ['state_token' => $token, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->post(route('rfp.undo', $rfp), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('For Approval', $rfp->fresh()->status);
    }

    public function test_it_admin_can_undo_a_rejected_transfer_with_password(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'UNDO-001', 'status' => 'Encoded', 'yana_status' => 'For Request', 'transfer_status' => 'Rejected']);
        $transfer = AreaTransferRequest::create(['lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $admin->id, 'status' => 'Rejected', 'responded_at' => now(), 'response_notes' => 'Original decision']);
        $token = app(AdminTransferUndo::class)->stateToken($transfer);
        $this->actingAs($admin)->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertSame('Rejected', $transfer->fresh()->status);
        $this->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
        $this->assertSame('Awaiting Approval', $record->fresh()->transfer_status);
        $this->assertSame('Original decision', $transfer->fresh()->undo_history[0]['response_notes']);
    }

    public function test_older_accepted_transfer_without_snapshot_is_not_silently_rewritten(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'CEBU', 'region' => 'CEBU', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'UNDO-002', 'status' => 'For Request', 'yana_status' => 'For Request']);
        $transfer = AreaTransferRequest::create(['lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $admin->id, 'status' => 'Accepted', 'responded_at' => now()]);
        $token = app(AdminTransferUndo::class)->stateToken($transfer);
        $this->actingAs($admin)->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'password'])->assertSessionHasErrors('maintenance');
        $this->assertSame('Accepted', $transfer->fresh()->status);
        $this->assertSame('CEBU', $record->fresh()->region);
    }

    public function test_accepted_transfer_restores_its_saved_original_branch_and_area(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $origin = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'NCR']);
        $destination = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'CEBU']);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'UNDO-003', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => 'Awaiting Approval', 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU']);
        $transfer = AreaTransferRequest::create(['lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $origin->id, 'status' => 'Awaiting Approval']);
        $this->actingAs($destination)->post(route('transfers.accept', $transfer), ['assigned_to' => $destination->id])->assertSessionHas('success');
        $this->assertSame('CEBU', $record->fresh()->region);
        $token = app(AdminTransferUndo::class)->stateToken($transfer);
        $this->actingAs($admin)->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        // Acceptance now includes an initial assignment, which is undone before the acceptance itself.
        $this->assertNull($transfer->fresh()->assigned_to);
        $this->assertSame('CEBU', $record->fresh()->region);
        $token = app(AdminTransferUndo::class)->stateToken($transfer);
        $this->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertSame('HONDA MAKATI', $record->fresh()->branch);
        $this->assertSame('Awaiting Approval', $transfer->fresh()->status);
    }

    public function test_stale_transfer_undo_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'STALE-UNDO', 'status' => 'Encoded', 'yana_status' => 'For Request']);
        $transfer = AreaTransferRequest::create(['lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'requested_by' => $admin->id, 'status' => 'Rejected']);
        $token = app(AdminTransferUndo::class)->stateToken($transfer);
        $record->update(['branch' => 'HONDA ALABANG']);
        $this->actingAs($admin)->post(route('transfers.admin.undo', $transfer), ['state_token' => $token, 'password' => 'password'])->assertSessionHasErrors('maintenance');
        $this->assertSame('Rejected', $transfer->fresh()->status);
    }

    public function test_admin_can_undo_plate_and_document_without_deleting_uploaded_file(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('test-or.pdf', 'receipt');
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'DOC-UNDO', 'status' => 'Closed', 'yana_status' => 'Closed', 'has_physical_plate' => true]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-DOC-UNDO', 'request_series_code' => 'DOC-UNDO',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'NCR', 'status' => 'Closed', 'closed_at' => now(), 'total_amount' => 1]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1, 'has_physical_plate' => true]);
        $other = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'DOC-UNDO-OTHER', 'status' => 'Closed', 'yana_status' => 'Closed']);
        $rfp->items()->create(['lto_record_id' => $other->id, 'item_description' => 'Registration', 'amount' => 1]);
        $document = $item->registrationDocuments()->create(['document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'test-or.pdf', 'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 7, 'uploaded_by' => $admin->id]);
        $this->actingAs($admin)->get(route('rfp.show', $rfp))->assertOk()->assertSee('Undo Physical Plate')->assertSee('Undo Official Receipt');
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $other->update(['color' => 'BLUE']);
        $this->actingAs($admin)->post(route('rfp.admin-registration.undo', [$rfp, $item, 'plate']), ['state_token' => $token, 'password' => 'password'])->assertSessionHasErrors('maintenance');
        $this->assertTrue($record->fresh()->has_physical_plate);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->actingAs($admin)->post(route('rfp.admin-registration.undo', [$rfp, $item, 'plate']), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->has_physical_plate);
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame('Under Registration', $other->fresh()->status);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->post(route('rfp.admin-registration.undo', [$rfp, $item, 'document']), ['state_token' => $token, 'document_id' => $document->id, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        Storage::disk('registration_documents')->assertExists('test-or.pdf');
        $this->assertDatabaseCount('admin_timeline_undo_audits', 2);
        $auditId = DB::table('admin_timeline_undo_audits')->where('action', 'document')->value('id');
        $downloadUrl = route('rfp.admin-undo-archive.download', [$rfp, $auditId]);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Undone registration documents')->assertSee('or.pdf')->assertSee($downloadUrl);
        $this->assertSame('receipt', $this->get($downloadUrl)->assertOk()->streamedContent());
        $otherRfp = PaymentRequest::create(['rfp_number' => 'OTHER-RFP', 'request_series_code' => 'OTHER-UNDO',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'NCR', 'status' => 'For Approval', 'total_amount' => 1]);
        $this->get(route('rfp.admin-undo-archive.download', [$otherRfp, $auditId]))->assertNotFound();
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR']);
        $this->actingAs($staff)->get($downloadUrl)->assertForbidden();
        $this->actingAs($admin);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->delete(route('rfp.destroy', $rfp), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('admin_timeline_undo_audits', 0);
        Storage::disk('registration_documents')->assertMissing('test-or.pdf');
    }

    public function test_undoing_document_preserves_unpaid_request_status(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'UNPAID-UNDO', 'status' => 'Funds Requested', 'yana_status' => 'For Request']);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-UNPAID', 'request_series_code' => 'UNPAID',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'NCR', 'status' => 'For Approval', 'total_amount' => 1]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1]);
        $doc = $item->registrationDocuments()->create(['document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'unpaid.pdf', 'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 7, 'uploaded_by' => $admin->id]);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->actingAs($admin)->post(route('rfp.admin-registration.undo', [$rfp, $item, 'document']), ['state_token' => $token, 'document_id' => $doc->id, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('For Approval', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
    }

    public function test_archive_cleanup_keeps_files_referenced_by_other_documents_or_audits(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('shared.pdf', 'receipt');
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-SHARED', 'request_series_code' => 'SHARED',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'NCR', 'status' => 'For Approval', 'total_amount' => 1]);
        $item = $rfp->items()->create(['item_description' => 'Registration', 'amount' => 1]);
        $doc = $item->registrationDocuments()->create(['document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'shared.pdf', 'original_name' => 'shared.pdf', 'mime_type' => 'application/pdf', 'size' => 7, 'uploaded_by' => $admin->id]);
        $file = ['disk' => 'registration_documents', 'path' => 'shared.pdf'];
        $cleanup = app(AdminArchivedDocumentCleanup::class);
        $cleanup->cleanup([$file]);
        Storage::disk('registration_documents')->assertExists('shared.pdf');
        $audit = DB::table('admin_timeline_undo_audits')->insertGetId([
            'payment_request_id' => $rfp->id, 'payment_request_item_id' => $item->id, 'user_id' => $admin->id,
            'action' => 'document', 'previous_state' => json_encode(['document' => $file]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $doc->delete();
        $cleanup->cleanup([$file]);
        Storage::disk('registration_documents')->assertExists('shared.pdf');
        DB::table('admin_timeline_undo_audits')->where('id', $audit)->delete();
        $cleanup->cleanup([$file]);
        Storage::disk('registration_documents')->assertMissing('shared.pdf');
    }
}
