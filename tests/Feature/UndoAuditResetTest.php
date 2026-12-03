<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UndoAuditResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_removes_undo_history_and_archived_documents(): void
    {
        Storage::fake('registration_documents');
        $user = User::factory()->create();
        $record = LtoRecord::create(['branch' => 'HONDA MAKATI', 'region' => 'NCR', 'brand' => 'HONDA',
            'model' => 'CITY', 'customer' => 'TEST CUSTOMER', 'cs_no' => 'RESET-AUDIT', 'status' => 'Encoded']);
        $rfp = PaymentRequest::create(['rfp_number' => 'RESET-AUDIT-RFP', 'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR', 'status' => 'For Approval', 'total_amount' => 1]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1]);
        $document = ['disk' => 'registration_documents', 'path' => 'archived/custom-file.pdf'];
        Storage::disk('registration_documents')->put($document['path'], 'test');
        DB::table('imported_timeline_undo_audits')->insert(['lto_record_id' => $record->id, 'user_id' => $user->id,
            'action' => 'official_receipt', 'previous_state' => json_encode(['document' => $document]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_timeline_undo_audits')->insert(['payment_request_id' => $rfp->id, 'payment_request_item_id' => $item->id,
            'user_id' => $user->id, 'action' => 'document', 'previous_state' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        app(ResetLtoData::class)->reset();

        $this->assertDatabaseEmpty('admin_timeline_undo_audits');
        $this->assertDatabaseEmpty('imported_timeline_undo_audits');
        Storage::disk('registration_documents')->assertMissing($document['path']);
        $this->assertModelExists($user);
    }
}
