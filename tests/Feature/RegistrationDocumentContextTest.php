<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RegistrationDocumentContext;
use App\Services\RegistrationPlateRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationDocumentContextTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
        $this->actingAs($this->staff);
    }

    #[DataProvider('plateTypes')]
    public function test_an_explicit_blank_plate_fee_never_revives_an_older_ending(string $type): void
    {
        $vehicle = [...$this->vehicle(), 'plate_ending_request' => '9', 'additional_fees' => [
            ['item_name' => $type, 'plate_number' => '   ', 'amount' => '100.00'],
        ]];
        $before = $vehicle;
        $this->assertNull($this->plate($this->context()->forValues($vehicle)));
        $this->assertSame($before, $vehicle);
    }

    public static function plateTypes(): array
    {
        return [
            'regular' => ['Regular Plate Request'], 'special' => ['Special Plate Request'], 'legacy' => ['Plate Ending'],
        ];
    }

    #[DataProvider('inactiveStatuses')]
    public function test_rejected_or_cancelled_registration_history_does_not_revive_record_ending(string $status): void
    {
        $record = $this->record(['plate_ending_request' => '9']);
        $request = $this->request(LtoRequestWorkflow::REGISTRATION, $status);
        $this->item($request, $record, ['additional_fees' => [
            ['item_name' => 'Regular Plate Request', 'plate_number' => '9', 'amount' => '100.00'],
        ]]);

        $this->assertNull($this->plate($this->context()->forRecord($record)));
        $this->assertSame('9', $record->fresh()->plate_ending_request);
    }

    public static function inactiveStatuses(): array
    {
        return ['cancelled' => ['Cancelled'], 'rejected' => ['Rejected']];
    }

    public function test_a_new_ordinary_registration_cannot_inherit_a_rejected_requests_ending(): void
    {
        $record = $this->record(['plate_ending_request' => '9']);
        $old = $this->request(LtoRequestWorkflow::REGISTRATION, 'Rejected');
        $this->item($old, $record, ['additional_fees' => [
            ['item_name' => 'Regular Plate Request', 'plate_number' => '9', 'amount' => '100.00'],
        ]]);
        $current = $this->request(LtoRequestWorkflow::REGISTRATION, 'Approved');
        $item = $this->item($current, $record, ['plate_ending_request' => '9']);

        $this->assertNull($this->plate($this->context()->forItem($item, $record)));
        $this->assertNull($this->plate($this->context()->forRecord($record)));
        $this->assertSame('9', $item->fresh()->unit_snapshot['plate_ending_request']);
    }

    #[DataProvider('directRequestStatuses')]
    public function test_imported_vehicle_uses_only_its_active_direct_plate_request(string $status, bool $expected): void
    {
        $record = $this->record(['plate_ending_request' => '9']);
        $other = $this->record();
        $request = $this->request(LtoRequestWorkflow::SHORT_PAYMENT, $status);
        $this->item($request, $record, [], ['short_type' => 'Plate Ending', 'plate_number' => 'ABC 1234']);
        // A later item in the same request belongs to a different vehicle.
        $this->item($request, $other, [], ['short_type' => 'Plate Ending', 'plate_number' => 'XYZ 9876']);

        $this->assertSame($expected ? ['type' => 'ending', 'value' => '4'] : null,
            $this->plate($this->context()->forRecord($record)));
        $this->assertSame('9', $record->fresh()->plate_ending_request);
        $this->assertSame('NAA 1234', $record->fresh()->plate_assignment);
    }

    public static function directRequestStatuses(): array
    {
        return [
            'paid request' => ['Paid', true], 'finished request' => ['Finished', true],
            'cancelled request' => ['Cancelled', false], 'rejected request' => ['Rejected', false],
        ];
    }

    public function test_cancelled_later_direct_request_does_not_replace_an_earlier_paid_request(): void
    {
        $record = $this->record();
        $paid = $this->request(LtoRequestWorkflow::SHORT_PAYMENT, 'Paid');
        $this->item($paid, $record, [], ['short_type' => 'Plate Ending', 'plate_number' => 'ABC 1234']);
        $cancelled = $this->request(LtoRequestWorkflow::SHORT_PAYMENT, 'Cancelled');
        $this->item($cancelled, $record, [], ['short_type' => 'Plate Ending', 'plate_number' => 'XYZ 9876']);

        $this->assertSame(['type' => 'ending', 'value' => '4'], $this->plate($this->context()->forRecord($record)));
    }

    public function test_import_context_keeps_record_and_staged_values_unchanged_and_resolves_the_same_request(): void
    {
        $record = $this->record();
        $request = $this->request(LtoRequestWorkflow::SHORT_PAYMENT, 'Paid');
        $this->item($request, $record, [], ['short_type' => 'Plate Ending', 'plate_number' => 'ABC 1234']);
        $row = [...$this->vehicle(), 'cs_no' => strtolower($record->cs_no), 'color' => 'BLUE'];
        $rowBefore = $row;
        $recordBefore = $record->fresh()->getAttributes();

        $result = $this->context()->forImportValues($row);

        $this->assertSame($this->plate($this->context()->forRecord($record)), $this->plate($result));
        $this->assertSame($rowBefore, $row);
        $this->assertSame($rowBefore, array_diff_key($result, ['_plate_request' => true]));
        $this->assertSame($recordBefore, $record->fresh()->getAttributes());
    }

    public function test_import_context_cannot_borrow_a_plate_request_from_another_area(): void
    {
        $record = $this->record(['region' => 'CEBU', 'branch' => 'MG CEBU']);
        $request = $this->request(LtoRequestWorkflow::SHORT_PAYMENT, 'Paid');
        $this->item($request, $record, [], ['short_type' => 'Plate Ending', 'plate_number' => 'ABC 1234']);

        $this->assertNull($this->plate($this->context()->forImportValues([...$this->vehicle(), 'cs_no' => $record->cs_no])));
    }

    public function test_standalone_legacy_endings_remain_available_without_request_history(): void
    {
        $record = $this->record(['plate_ending_request' => '0']);
        $this->assertSame(['type' => 'ending', 'value' => '0'], $this->plate($this->context()->forRecord($record)));
        $request = $this->request(LtoRequestWorkflow::REGISTRATION, 'Approved');
        $item = $this->item($request, null, ['plate_ending_request' => '0']);
        $this->assertSame(['type' => 'ending', 'value' => '0'], $this->plate($this->context()->forItem($item)));
    }

    private function context(): RegistrationDocumentContext
    {
        return app(RegistrationDocumentContext::class);
    }

    private function plate(array $vehicle): ?array
    {
        return app(RegistrationPlateRequest::class)->forVehicle($vehicle);
    }

    private function record(array $changes = []): LtoRecord
    {
        return LtoRecord::create([
            ...$this->vehicle(), 'cs_no' => 'CONTEXT-'.Str::uuid(), 'status' => 'Closed',
            'yana_status' => 'Closed', 'imported_closed_at' => now(), 'has_physical_plate' => true,
            'created_by' => $this->staff->id, ...$changes,
        ]);
    }

    private function request(string $type, string $status): PaymentRequest
    {
        return PaymentRequest::create([
            'rfp_number' => 'CONTEXT-'.Str::uuid(), 'request_type' => $type, 'request_series_code' => 'MG NCR 11 001 26',
            'brand' => 'MG', 'from_region' => 'NCR', 'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR',
            'requested_date' => '2026-11-04', 'requested_by' => $this->staff->id, 'status' => $status,
            'total_amount' => 1000,
        ]);
    }

    private function item(PaymentRequest $request, ?LtoRecord $record, array $snapshot = [], array $changes = []): PaymentRequestItem
    {
        return $request->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => [...$this->vehicle(), 'cs_no' => $record?->cs_no ?? 'SNAPSHOT-CONTEXT', ...$snapshot],
            'item_description' => 'Registration document context', 'amount' => 1000, ...$changes,
        ]);
    }

    private function vehicle(): array
    {
        return [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'color' => 'White', 'customer' => 'SAMPLE CUSTOMER', 'cs_no' => 'CONTEXT-001',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001', 'mv_file_no' => '00123456789',
            'plate_assignment' => 'NAA 1234', 'address' => '123 SYSTEM STREET, MAKATI CITY',
        ];
    }
}
