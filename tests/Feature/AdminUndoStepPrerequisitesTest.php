<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AdminRecordMaintenance;
use App\Services\AdminUndoPrerequisiteService;
use App\Services\UserActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUndoStepPrerequisitesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $this->staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
    }

    public function test_it_admin_sees_step_numbering_and_can_undo_all_five_steps_without_errors(): void
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY', 'customer' => 'JOHN DOE', 'cs_no' => 'STEP-CS-001',
            'status' => 'Funds Requested', 'yana_status' => 'For Request',
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-STEP-001',
            'request_series_code' => 'Hon NCR 12 001 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'status' => 'For Approval',
            'total_amount' => 1500,
            'requested_by' => $this->staff->id,
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration',
            'amount' => 1500,
        ]);

        // Simulate 5 sequential user actions on this specific request.
        $log1 = UserActivityLogger::record(
            module: 'RFP', action: 'rfp.created',
            description: 'Created request Hon NCR 12 001 26.',
            subject: $rfp, subjectLabel: 'Hon NCR 12 001 26',
            undoHandler: 'undo_rfp_created',
            undoPayload: ['rfp_id' => $rfp->id, 'vehicles' => [$record->id => ['status' => 'Encoded', 'request_series_code' => null]]],
            actor: $this->staff, paymentRequestId: $rfp->id,
        );
        $rfp->update(['status' => 'Approved', 'approved_by' => $this->staff->id, 'approved_date' => '2026-12-16']);
        $log2 = UserActivityLogger::record(
            module: 'RFP', action: 'rfp.approved',
            description: 'Approved request Hon NCR 12 001 26.',
            subject: $rfp, subjectLabel: 'Hon NCR 12 001 26',
            beforeState: ['status' => 'For Approval'], afterState: ['status' => 'Approved'],
            undoHandler: 'undo_rfp_state',
            undoPayload: ['rfp_id' => $rfp->id, 'before' => ['status' => 'For Approval', 'approved_by' => null, 'approved_date' => null]],
            actor: $this->staff, paymentRequestId: $rfp->id,
        );
        $rfp->update(['status' => 'Processing']);
        $log3 = UserActivityLogger::record(
            module: 'RFP', action: 'rfp.paid',
            description: 'Marked Hon NCR 12 001 26 as Processing.',
            subject: $rfp, subjectLabel: 'Hon NCR 12 001 26',
            beforeState: ['status' => 'Approved'], afterState: ['status' => 'Processing'],
            undoHandler: 'undo_rfp_state',
            undoPayload: ['rfp_id' => $rfp->id, 'before' => ['status' => 'Approved']],
            actor: $this->staff, paymentRequestId: $rfp->id,
        );
        $item->update(['has_physical_plate' => true]);
        $record->update(['has_physical_plate' => true]);
        $log4 = UserActivityLogger::record(
            module: 'Registration', action: 'registration.physical_plate.updated',
            description: 'Confirmed physical plate on Hon NCR 12 001 26.',
            subject: $record, subjectLabel: 'STEP-CS-001',
            beforeState: ['has_physical_plate' => false], afterState: ['has_physical_plate' => true],
            undoHandler: 'undo_registration_item_state',
            undoPayload: ['item_id' => $item->id, 'item_before' => ['has_physical_plate' => false], 'record_id' => $record->id, 'record_before' => ['has_physical_plate' => false], 'rfp_id' => $rfp->id],
            actor: $this->staff, paymentRequestId: $rfp->id,
        );
        $rfp->update(['status' => 'Registered', 'closed_by' => $this->staff->id, 'closed_at' => now()]);
        $log5 = UserActivityLogger::record(
            module: 'Registration', action: 'registration.closed',
            description: 'Marked Hon NCR 12 001 26 as REGISTERED.',
            subject: $rfp, subjectLabel: 'Hon NCR 12 001 26',
            beforeState: ['status' => 'Processing'], afterState: ['status' => 'Registered'],
            undoHandler: 'undo_rfp_state',
            undoPayload: ['rfp_id' => $rfp->id, 'before' => ['status' => 'Processing', 'closed_by' => null, 'closed_at' => null]],
            actor: $this->staff, paymentRequestId: $rfp->id,
        );

        // Non-admin staff never sees IT Admin undo controls or step badges.
        $showUrl = route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $rfp->id]);
        $this->actingAs($this->staff)->get($showUrl)
            ->assertOk()
            ->assertDontSee('Undo Last Step')
            ->assertDontSee('5/5');

        // IT Admin sees the current request step on the request page and one grouped row in Activity Logs.
        $this->actingAs($this->admin)->get($showUrl)
            ->assertOk()
            ->assertSee('Undo Last Step')
            ->assertSee('5/5');

        $this->actingAs($this->admin)->get(route('admin.activity-logs.index', ['request_id' => $rfp->id]))
            ->assertOk()
            ->assertSee('Request action group (5 actions)')
            ->assertSee('5 actions')
            ->assertSee('Undo next');

        // Step 3/5 reports prerequisite notice for 5/5, while remaining seamlessly undoable.
        $prereq = app(AdminUndoPrerequisiteService::class);
        $eval3 = $prereq->evaluateLogUndo($log3, $this->admin);
        $this->assertFalse($eval3['allowed']);
        $this->assertSame('3/5', $eval3['step_label']);
        $this->assertStringContainsString('5/5', (string) $eval3['blocker_summary']);

        // Step backwards cleanly: 5/5 -> 4/5 -> 3/5 -> 2/5 -> 1/5 with zero errors!
        foreach ([[$log5, '5/5'], [$log4, '4/5'], [$log3, '3/5'], [$log2, '2/5']] as [$expectedLog, $expectedBadge]) {
            $plan = $prereq->forRequest($rfp->fresh(), $this->admin);
            $this->assertTrue($plan['allowed'], "Step {$expectedBadge} should be unlocked.");
            $this->assertSame($expectedBadge, $plan['step_label']);
            $this->assertSame($expectedLog->id, $plan['log_id']);

            $token = app(AdminRecordMaintenance::class)->stateToken($rfp->fresh());
            $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), [
                'state_token' => $token,
                'activity_log_id' => $expectedLog->id,
                'password' => 'password',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        // Now at step 1/5 (rfp.created): undoing removes the RFP cleanly and redirects to lto.index (no 404).
        $plan1 = $prereq->forRequest($rfp->fresh(), $this->admin);
        $this->assertTrue($plan1['allowed']);
        $this->assertSame('1/5', $plan1['step_label']);
        $this->assertTrue($plan1['will_delete_request']);

        $token1 = app(AdminRecordMaintenance::class)->stateToken($rfp->fresh());
        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), [
            'state_token' => $token1,
            'activity_log_id' => $log1->id,
            'password' => 'password',
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $this->assertModelMissing($rfp);
        $this->assertSame('Encoded', $record->fresh()->status);
    }

    public function test_cross_entity_prerequisites_lock_undo_until_resolved(): void
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY', 'customer' => 'JANE DOE', 'cs_no' => 'PREREQ-CS-002',
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-PREREQ-001',
            'request_series_code' => 'Hon NCR 12 009 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'status' => 'Registered',
            'approved_by' => $this->staff->id,
            'approved_date' => '2026-12-16',
            'closed_by' => $this->staff->id,
            'closed_at' => now(),
            'total_amount' => 1500,
            'requested_by' => $this->staff->id,
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1500]);

        $sp = PaymentRequest::create([
            'rfp_number' => 'RFP-SP-001',
            'request_series_code' => 'Hon NCR 12 010 26',
            'request_type' => 'LTO Fees - Short Payment',
            'source_rfp_id' => $rfp->id,
            'from_region' => 'NCR',
            'status' => 'For Approval',
            'total_amount' => 500,
            'requested_by' => $this->staff->id,
        ]);

        $transmittal = CustomerTransmittal::create([
            'reference_number' => 'TR-2026-0099',
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => CustomerTransmittal::STATUS_PENDING,
            'records_count' => 1,
            'vehicles' => [['cs_no' => 'PREREQ-CS-002']],
            'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name,
        ]);
        $record->update(['customer_transmittal_id' => $transmittal->id]);

        $prereq = app(AdminUndoPrerequisiteService::class);
        $plan = $prereq->forRequest($rfp, $this->admin);
        $this->assertTrue($plan['can_undo']);
        $this->assertFalse($plan['allowed']);
        $this->assertFalse($plan['remove_allowed']);
        $this->assertStringContainsString('Hon NCR 12 010 26', (string) $plan['blocker_summary']);

        // UI renders enabled Undo Last Step alongside the Prerequisite notice, and clicking seamlessly resolves prerequisites!
        $showUrl = route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $rfp->id]);
        $this->actingAs($this->admin)->get($showUrl)
            ->assertOk()
            ->assertSee('Prerequisite:')
            ->assertSee('Hon NCR 12 010 26');

        // Seamlessly undo with resolve_prerequisites=1 -> auto-resolves Short Payment + Transmittal with zero errors!
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp->fresh());
        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), [
            'state_token' => $token,
            'resolve_prerequisites' => 1,
            'password' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertModelMissing($sp);
        $this->assertModelMissing($transmittal);
        $this->assertNull($record->fresh()->customer_transmittal_id);
    }

    public function test_activity_log_undo_is_blocked_until_the_later_request_action_is_undone(): void
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-ACTIVITY-GATE',
            'request_series_code' => 'Hon NCR 12 011 26',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'status' => 'Approved',
            'total_amount' => 1,
            'requested_by' => $this->staff->id,
        ]);

        $first = UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.created',
            description: 'Created request Hon NCR 12 011 26.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code,
            undoHandler: 'undo_rfp_created',
            undoPayload: ['rfp_id' => $rfp->id, 'vehicles' => []],
            actor: $this->staff,
            paymentRequestId: $rfp->id,
        );
        $second = UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.approved',
            description: 'Approved request Hon NCR 12 011 26.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code,
            beforeState: ['status' => 'For Approval'],
            afterState: ['status' => 'Approved'],
            undoHandler: 'undo_rfp_state',
            undoPayload: ['rfp_id' => $rfp->id, 'before' => ['status' => 'For Approval']],
            actor: $this->staff,
            paymentRequestId: $rfp->id,
        );

        $this->actingAs($this->admin)->get(route('admin.activity-logs.index', ['request_id' => $rfp->id]))
            ->assertOk()
            ->assertSee('Request action group (2 actions)')
            ->assertSee('Undo next');

        $this->actingAs($this->admin)->post(route('admin.activity-logs.undo', $first), [
            'password' => 'password',
        ])->assertSessionHasErrors('undo');

        $this->assertNull($first->fresh()->undone_at);
        $this->assertNull($second->fresh()->undone_at);
        $this->assertSame('Approved', $rfp->fresh()->status);

        $this->actingAs($this->admin)->post(route('admin.activity-logs.undo', $second), [
            'password' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($second->fresh()->undone_at);
        $this->assertSame('For Approval', $rfp->fresh()->status);
    }

    public function test_it_admin_can_undo_uploaded_dealer_receipt_bank_receipt_and_signed_transmittal_step_by_step(): void
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY', 'customer' => 'STEP UPLOAD TEST', 'cs_no' => 'UPLOAD-UNDO-001',
            'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'has_original_cr' => true,
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
            'dealer_received_or_at' => now(),
            'bank_transmittal_completed_at' => now(),
        ]);

        $transmittal = CustomerTransmittal::create([
            'reference_number' => 'TR-2026-0777',
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => CustomerTransmittal::STATUS_TRANSMITTED,
            'records_count' => 1,
            'vehicles' => [['cs_no' => 'UPLOAD-UNDO-001']],
            'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name,
            'disk' => 'registration_documents',
            'path' => 'signed/tr-777.pdf',
            'original_name' => 'signed-tr-777.pdf',
            'transmitted_at' => now(),
            'bank_receipt_disk' => 'registration_documents',
            'bank_receipt_path' => 'bank/bank-777.pdf',
            'bank_receipt_original_name' => 'bank-777.pdf',
            'bank_receipt_uploaded_at' => now(),
        ]);
        $record->update(['customer_transmittal_id' => $transmittal->id]);

        $dealerDoc = DealerReceiptDocument::create([
            'lto_record_id' => $record->id,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'dealer/receipt-777.pdf',
            'original_name' => 'receipt-777.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $this->staff->id,
        ]);

        $prereq = app(AdminUndoPrerequisiteService::class);

        // Step 1: Signed scan is locked while Bank Receipt & Dealer Receipt exist; Dealer Receipt doc is locked while confirmation is saved.
        $this->assertFalse($prereq->forTransmittal($transmittal)['undo_scan']['allowed']);
        $this->assertFalse($prereq->forDealerReceipt($record)['undo_document']['allowed']);

        // Undo Dealer Receipt Confirmation first.
        $this->actingAs($this->admin)->post(route('lto.admin.undo-dealer-receipt', $record), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($record->fresh()->dealer_receipt_saved_at);

        // Step 2: Now Dealer Receipt Document undo unlocks and succeeds.
        $this->assertTrue($prereq->forDealerReceipt($record->fresh())['undo_document']['allowed']);
        $this->actingAs($this->admin)->post(route('lto.admin.undo-dealer-receipt-document', [$record, $dealerDoc]), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($dealerDoc);

        // Step 3: Undo Bank Receipt (also clears vehicle bank_transmittal_completed_at).
        $this->actingAs($this->admin)->post(route('customer-transmittals.admin.undo-bank-receipt', $transmittal), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($transmittal->fresh()->bank_receipt_path);
        $this->assertNull($record->fresh()->bank_transmittal_completed_at);

        // Step 4: Now Signed Transmittal Scan unlocks and succeeds cleanly!
        $this->assertTrue($prereq->forTransmittal($transmittal->fresh())['undo_scan']['allowed']);
        $this->actingAs($this->admin)->post(route('customer-transmittals.admin.undo-scan', $transmittal), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($transmittal->fresh()->path);
        $this->assertSame(CustomerTransmittal::STATUS_PENDING, $transmittal->fresh()->status);

        // Step 5: Delete Transmittal unlocks and succeeds cleanly!
        $this->assertTrue($prereq->forTransmittal($transmittal->fresh())['delete']['allowed']);
        $this->actingAs($this->admin)->delete(route('customer-transmittals.admin.destroy', $transmittal), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($transmittal);
        $this->assertNull($record->fresh()->customer_transmittal_id);
    }
}
