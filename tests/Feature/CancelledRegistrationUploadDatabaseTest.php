<?php

namespace Tests\Feature;

use App\Models\CancelledRegistrationUploadRecord;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelledRegistrationUploadDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_store_and_retrieve_cancelled_history(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI PASIG',
            'region' => 'NCR',
            'model' => 'MONTERO',
            'customer' => 'Juan Dela Cruz',
            'cs_no' => 'CS463',
            'created_by' => $user->id,
            'lto_fee' => 7500,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-0001',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Paid',
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'requested_by' => $user->id,
            'total_amount' => 7500,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 7500,
        ]);

        $payload = [
            'item_id' => (string) $item->id,
            'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            'payment_request_id' => $rfp->id,
            'vehicle_label' => 'Vehicle 1 · CS CS463',
            'doc_type' => 'official_receipt',
            'filename' => 'bad_or_file.pdf',
            'mismatches' => [
                [
                    'field' => 'customer',
                    'label' => 'Customer',
                    'current' => 'Juan Dela Cruz',
                    'proposed' => 'John Doe',
                ],
            ],
            'errors' => ['OR file mismatch detected.'],
            'timestamp' => now()->toISOString(),
        ];

        $response = $this->actingAs($user)
            ->postJson(route('registration.cancelled-history.store'), $payload);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('record.itemId', (string) $item->id);
        $response->assertJsonPath('record.rfpId', (string) $rfp->id);
        $response->assertJsonPath('record.subjectType', CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM);
        $response->assertJsonPath('record.docType', 'official_receipt');
        $response->assertJsonPath('record.filename', 'bad_or_file.pdf');

        $this->assertDatabaseHas('cancelled_registration_upload_records', [
            'item_id' => (string) $item->id,
            'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            'payment_request_id' => $rfp->id,
            'doc_type' => 'official_receipt',
            'filename' => 'bad_or_file.pdf',
            'user_id' => $user->id,
        ]);

        $getResponse = $this->actingAs($user)
            ->getJson(route('registration.cancelled-history.index', [
                'item_id' => (string) $item->id,
                'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            ]));

        $getResponse->assertOk();
        $getResponse->assertJsonCount(1, 'records');
        $getResponse->assertJsonPath('records.0.itemId', (string) $item->id);
        $getResponse->assertJsonPath('records.0.filename', 'bad_or_file.pdf');
        $getResponse->assertJsonPath('records.0.mismatches.0.field', 'customer');
    }

    public function test_it_admin_can_view_and_clear_cancelled_history_on_rfp_while_other_roles_cannot_clear(): void
    {
        $itAdmin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
            'must_change_password' => false,
        ]);
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'must_change_password' => false,
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Maria Clara',
            'cs_no' => 'CS900',
            'created_by' => $staff->id,
            'lto_fee' => 8000,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-0002',
            'request_series_code' => 'Hon NCR 12 001 26',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Paid',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_by' => $staff->id,
            'total_amount' => 8000,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 8000,
        ]);

        CancelledRegistrationUploadRecord::create([
            'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            'payment_request_id' => $rfp->id,
            'item_id' => (string) $item->id,
            'vehicle_label' => 'Vehicle 1 · CS CS900',
            'doc_type' => 'official_receipt',
            'filename' => 'wrong_customer_or.pdf',
            'mismatches' => [
                ['field' => 'customer', 'label' => 'Customer', 'current' => 'Maria Clara', 'proposed' => 'Other Person'],
            ],
            'errors' => [],
            'user_id' => $staff->id,
            'occurred_at' => now(),
        ]);

        // IT Admin views RFP page: sees database-seeded cancelled upload history & clear controls
        $this->followingRedirects()
            ->actingAs($itAdmin)
            ->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('rfp-cancelled-upload-history-data', false)
            ->assertSee('wrong_customer_or.pdf', false)
            ->assertSee('View cancelled upload history')
            ->assertSee('Clear Cancelled History')
            ->assertSee('"canClear":true', false);

        // Staff and Supervisor cannot clear cancelled upload history
        $this->actingAs($staff)
            ->deleteJson(route('registration.cancelled-history.destroy'), ['item_id' => (string) $item->id])
            ->assertForbidden();

        $this->actingAs($supervisor)
            ->deleteJson(route('registration.cancelled-history.destroy'), ['item_id' => (string) $item->id])
            ->assertForbidden();

        $this->assertDatabaseCount('cancelled_registration_upload_records', 1);

        // IT Admin clears cancelled upload history for the vehicle item
        $this->actingAs($itAdmin)
            ->deleteJson(route('registration.cancelled-history.destroy'), [
                'item_id' => (string) $item->id,
                'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deleted', 1);

        $this->assertDatabaseEmpty('cancelled_registration_upload_records');

        // Re-visiting the RFP shows empty records in the bootstrap payload
        $this->followingRedirects()
            ->actingAs($itAdmin)
            ->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertDontSee('wrong_customer_or.pdf', false)
            ->assertSee('"records":[]', false);
    }

    public function test_reset_lto_data_cancelled_uploads_target_and_full_reset_clear_cancelled_history(): void
    {
        $itAdmin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'status' => 'active',
            'must_change_password' => false,
        ]);

        CancelledRegistrationUploadRecord::create([
            'subject_type' => CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            'payment_request_id' => 1,
            'item_id' => '1',
            'vehicle_label' => 'Vehicle 1',
            'doc_type' => 'certificate_of_registration',
            'filename' => 'old_cr.pdf',
            'user_id' => $itAdmin->id,
            'occurred_at' => now(),
        ]);

        $this->assertDatabaseCount('cancelled_registration_upload_records', 1);

        // Standalone cancelled_uploads target clears only cancelled upload history
        app(ResetLtoData::class)->reset([ResetLtoData::TARGET_CANCELLED_UPLOADS]);
        $this->assertDatabaseEmpty('cancelled_registration_upload_records');
    }
}
