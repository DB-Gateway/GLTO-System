<?php

namespace Tests\Feature;

use App\Models\CancelledRegistrationUploadRecord;
use App\Models\DealershipBranch;
use App\Models\User;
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
            'region' => 'ncr',
        ]);

        $payload = [
            'item_id' => '463',
            'vehicle_label' => 'Vehicle 463',
            'doc_type' => 'official_receipt',
            'filename' => 'bad_or_file.pdf',
            'mismatches' => [
                [
                    'field' => 'customer_name',
                    'label' => 'Customer Name',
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
        $response->assertJsonPath('record.itemId', '463');
        $response->assertJsonPath('record.docType', 'official_receipt');
        $response->assertJsonPath('record.filename', 'bad_or_file.pdf');

        $this->assertDatabaseHas('cancelled_registration_upload_records', [
            'item_id' => '463',
            'doc_type' => 'official_receipt',
            'filename' => 'bad_or_file.pdf',
            'user_id' => $user->id,
        ]);

        // Test retrieval via GET
        $getResponse = $this->actingAs($user)
            ->getJson(route('registration.cancelled-history.index', ['item_id' => '463']));

        $getResponse->assertOk();
        $getResponse->assertJsonCount(1, 'records');
        $getResponse->assertJsonPath('records.0.itemId', '463');
        $getResponse->assertJsonPath('records.0.filename', 'bad_or_file.pdf');
        $getResponse->assertJsonPath('records.0.mismatches.0.field', 'customer_name');
    }
}
