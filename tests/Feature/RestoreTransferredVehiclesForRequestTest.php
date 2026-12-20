<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RestoreTransferredVehiclesForRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_transfer_is_restored_in_the_database_and_the_destination_staff_request_queue(): void
    {
        [$record, $rfp, $staff] = $this->existingTransfer();
        $transfer = $record->transferRequests()->sole();
        $originalTransfer = $transfer->getAttributes();
        $originalItem = $rfp->items()->sole()->getAttributes();
        $unrelated = PaymentRequest::create(['rfp_number' => 'UNRELATED', 'status' => 'Processing']);

        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id]])->assertSuccessful();
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertEmpty(Storage::disk('local')->allFiles('maintenance/transfers-for-request'));

        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertSuccessful();
        $this->assertSame('For Request', $record->fresh()->status);
        $this->assertSame('SOUTH LUZON', $record->fresh()->region);
        $this->assertSame('Cancelled', $rfp->fresh()->status);
        $this->assertStringContainsString('destination-region resubmission', $rfp->fresh()->notes);
        $this->assertSame($originalItem, $rfp->items()->sole()->getAttributes());
        $this->assertSame($originalTransfer, $transfer->fresh()->getAttributes());
        $this->assertSame('Processing', $unrelated->fresh()->status);
        $backups = Storage::disk('local')->allFiles('maintenance/transfers-for-request');
        $this->assertCount(1, $backups);
        $backup = json_decode(Storage::disk('local')->get($backups[0]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Funds Requested', $backup['records'][0]['status']);
        $this->assertSame('Processing', $backup['requests'][0]['attributes']['status']);

        $this->actingAs($staff)->get(route('dashboard'))->assertOk()->assertViewHas('forRequestCount', 1)
            ->assertViewHas('fundsRequestedCount', 0)
            ->assertViewHas('recentRecords', fn ($records) => $records->sole()->rfp_status === 'FOR REQUEST');
        $this->get(route('lto.index', ['unit_status' => 'for_request']))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->count() === 1 && $records->first()->rfp_selectable);
        $this->get(route('lto.index', ['compose_record' => $record->id]))->assertOk();
        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertSuccessful();
        $this->assertCount(1, Storage::disk('local')->allFiles('maintenance/transfers-for-request'));

        RfpRates::ensureModelFeeReferences();
        $this->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'SOUTH LUZON',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('SOUTH LUZON')['payee'], 'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertSame('Cancelled', $rfp->fresh()->status);
        $this->assertSame('SOUTH LUZON', PaymentRequest::latest('id')->first()->from_region);
    }

    public function test_restoration_does_not_cancel_a_request_covering_an_unrelated_vehicle(): void
    {
        [$record, $rfp, $staff] = $this->existingTransfer();
        $other = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'OTHER CUSTOMER', 'cs_no' => 'UNRELATED-UNIT',
            'region' => 'SOUTH LUZON', 'created_by' => $staff->id,
        ]);
        $rfp->items()->create(['lto_record_id' => $other->id, 'item_description' => 'Other unit', 'amount' => 100]);

        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertFailed();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
    }

    public function test_backup_failure_leaves_the_existing_request_and_unit_unchanged(): void
    {
        [$record, $rfp] = $this->existingTransfer();
        Storage::shouldReceive('disk')->with('local')->once()->andReturn(new class
        {
            public function put(string $path, string $contents): bool
            {
                return false;
            }
        });

        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertFailed();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
    }

    public function test_normal_units_and_completed_requests_are_not_reset(): void
    {
        [$record, $rfp] = $this->existingTransfer();
        $rfp->update(['status' => 'Finished', 'finished_at' => now()]);
        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertFailed();
        $this->assertSame('Finished', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $record->update(['transfer_status' => null]);
        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertFailed();
        $this->assertSame('Funds Requested', $record->fresh()->status);
    }

    public function test_an_existing_registration_document_prevents_cancelling_the_request(): void
    {
        [$record, $rfp, $staff] = $this->existingTransfer();
        $rfp->items()->sole()->registrationDocuments()->create([
            'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'existing-receipt.pdf',
            'original_name' => 'existing-receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $staff->id,
        ]);

        $this->artisan('transfers:restore-for-request', ['record_ids' => [$record->id], '--apply' => true])->assertFailed();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertDatabaseCount('vehicle_registration_documents', 1);
    }

    private function existingTransfer(): array
    {
        $source = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'SOUTH LUZON', 'status' => 'active']);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'RESTORE-TRANSFER', 'customer' => 'TRANSFER CUSTOMER',
            'region' => 'SOUTH LUZON', 'branch' => 'SOUTH LUZON', 'status' => 'Funds Requested', 'yana_status' => 'For Request',
            'created_by' => $source->id, 'transfer_status' => 'Transferred', 'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'SOUTH LUZON', 'transferred_at' => now(),
        ]);
        $record->transferRequests()->create([
            'from_area' => 'NCR', 'to_area' => 'SOUTH LUZON', 'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $source->id, 'responded_at' => now(), 'assigned_to' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'EXISTING-TRANSFER-RFP', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'SOUTH LUZON', 'status' => 'Processing', 'requested_by' => $staff->id,
            'total_amount' => 100, 'notes' => 'Original request history.',
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 100]);

        return [$record, $rfp, $staff];
    }
}
