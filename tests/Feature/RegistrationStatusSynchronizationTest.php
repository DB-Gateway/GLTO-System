<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationStatusSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('roles')]
    public function test_table_and_both_detail_pages_share_status_for_every_role(string $role): void
    {
        [$record, $rfp, $item] = $this->registration($role);
        $this->assertStatuses($record, $rfp, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, 0);

        // The current vehicle answer overrides the stale answer saved during upload.
        $record->update(['has_physical_plate' => true]);
        $this->assertStatuses($record, $rfp, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, 1);

        $item->registrationDocuments()->where('document_type', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION)->delete();
        $this->assertStatuses($record, $rfp, 'On Going', 'On Going', 0);
    }

    #[DataProvider('roles')]
    public function test_unrequested_vehicle_detail_uses_the_table_status(string $role): void
    {
        [$record, $rfp] = $this->registration($role);
        $rfp->delete();
        $record->update(['status' => 'Encoded', 'yana_status' => 'For Request']);

        $this->assertVehicleStatus($record, 'FOR REQUEST');
    }

    #[DataProvider('roles')]
    public function test_imported_registration_detail_uses_the_table_status(string $role): void
    {
        [$record, $rfp] = $this->registration($role);
        $rfp->delete();
        $record->update(['imported_closed_at' => now()]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }

        $this->assertVehicleStatus($record, null);
        $record->update(['has_physical_plate' => true]);
        $this->assertVehicleStatus($record, null);
    }

    #[DataProvider('roles')]
    public function test_short_payment_and_transfer_badges_match_the_table_for_every_role(string $role): void
    {
        [$record, $rfp] = $this->registration($role);
        $record->update(['has_physical_plate' => true, 'short_payment_status' => 'For Approval', 'status' => 'For Short Payment']);
        $this->assertVehicleStatus($record, LtoRequestWorkflow::FOR_SHORT_PAYMENT);

        $record->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU']);
        $this->assertVehicleStatus($record, 'For Transfer');
    }

    public function test_batch_status_stays_on_going_when_another_vehicle_has_no_plate(): void
    {
        [$record, $rfp] = $this->registration(User::ROLE_DEALERS);
        $record->update(['has_physical_plate' => true]);
        $other = $record->replicate();
        $other->cs_no = 'BATCH-INCOMPLETE-'.Str::uuid();
        $other->has_physical_plate = false;
        $other->save();
        $otherItem = $rfp->items()->create(['lto_record_id' => $other->id, 'amount' => 1, 'has_physical_plate' => true]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $otherItem->registrationDocuments()->create($this->document($type));
        }

        $this->assertStatuses($record, $rfp, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, 1);
        $this->get(route('lto.receipt', $record))->assertNotFound();
        $this->get(route('lto.receipt.pdf', $record))->assertNotFound();
    }

    public function test_plate_save_and_undo_update_table_and_details_together(): void
    {
        [$record, $rfp] = $this->registration(User::ROLE_LTO_STAFF);
        foreach ([true, false] as $available) {
            $this->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => $available, 'physical_plate_confirmed' => true,
            ])->assertOk()->assertJsonPath('display_status', LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO)
                ->assertJsonPath('request_statuses.'.$rfp->id, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO);
            $this->assertStatuses($record, $rfp, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO, $available ? 1 : 0);
        }
    }

    public static function roles(): array
    {
        return array_map(fn ($role) => [$role], [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR,
            User::ROLE_LTO_ADMIN, User::ROLE_IT_ADMIN, User::ROLE_DEALERS, User::ROLE_GM]);
    }

    private function registration(string $role): array
    {
        $viewer = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI']);
        $staff = $viewer->isLTOStaff() ? $viewer : User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $record = LtoRecord::create([
            'cs_no' => 'SYNC-'.Str::uuid(), 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'customer' => 'STATUS SYNC CUSTOMER', 'model' => 'CITY RS', 'status' => 'Closed',
            'yana_status' => 'Registered', 'has_physical_plate' => false, 'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'SYNC-RFP-'.Str::uuid(), 'request_series_code' => 'SYNC-SERIES-'.Str::uuid(),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'from_region' => 'NCR', 'brand' => 'HONDA',
            'status' => 'Closed', 'requested_by' => $staff->id, 'total_amount' => 1, 'payment_mode' => 'Check',
        ]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'amount' => 1, 'has_physical_plate' => true]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create($this->document($type));
        }
        $this->actingAs($viewer);

        return [$record, $rfp, $item];
    }

    private function assertVehicleStatus(LtoRecord $record, ?string $expected): TestResponse
    {
        $table = $this->get(route('lto.index', ['unit_search' => $record->cs_no]))->assertOk();
        $tableStatus = $this->xpath($table->getContent())->evaluate('string(//tr[@data-record-id="'.$record->id.'"]/@data-vehicle-display-status)');
        if ($expected !== null) {
            $this->assertSame($expected, $tableStatus);
        }
        $detail = $this->get(route('lto.show', $record))->assertOk()
            ->assertViewHas('vehicleDisplayStatus', $tableStatus)
            ->assertViewHas('isProcessedRequest', in_array(strtoupper($tableStatus), ['CLOSED', 'COMPLETED', 'REGISTERED', 'TRANSMITTED'], true));
        $this->assertSame($tableStatus, $this->xpath($detail->getContent())->evaluate('string(//*[@data-unified-show-page]/@data-vehicle-display-status)'));

        return $table;
    }

    private function assertStatuses(LtoRecord $record, PaymentRequest $rfp, string $vehicleStatus, string $requestStatus, int $completeCount): void
    {
        $table = $this->assertVehicleStatus($record, $vehicleStatus);
        $linkedRequests = json_decode($this->xpath($table->getContent())->evaluate('string(//tr[@data-record-id="'.$record->id.'"]/@data-linked-requests)'), true) ?: [];
        $linkedStatus = collect($linkedRequests)->firstWhere('id', $rfp->id)['status'] ?? '';
        $this->assertSame($requestStatus, $linkedStatus);
        $detail = $this->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
        $this->assertSame($linkedStatus, $this->xpath($detail->getContent())->evaluate('string(//*[@data-request-display-status]/@data-request-display-status)'));
        if ($requestStatus !== 'CLOSED') {
            $detail->assertDontSee('Marked CLOSED by');
        }
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => Str::uuid().'.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 10];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
