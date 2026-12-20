<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessingLiveSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_typing_a_vehicle_identifier_returns_its_request_and_uploaded_files(): void
    {
        $record = $this->record('LIVE-001', ['imported_closed_at' => now()]);
        $imported = $record->importedRegistrationDocuments()->create($this->document('imported-or.pdf'));
        $rfp = $this->paymentRequest($record, 'LIVE-RFP-001');
        $item = $rfp->items()->first();
        $uploaded = $item->registrationDocuments()->create($this->document('request-or.pdf'));

        $response = $this->getJson(route('lto.search', ['search' => $record->cs_no]))
            ->assertOk()->assertJsonCount(1, 'vehicles')->assertJsonCount(1, 'requests')->assertJsonCount(2, 'files')
            ->assertJsonPath('vehicles.0.url', route('lto.show', $record))
            ->assertJsonPath('requests.0.url', \App\Support\UnifiedShowUrl::forRfp($rfp, user: $this->staff));
        $this->assertEqualsCanonicalizing([
            route('lto.imported-registration.download', [$record, $imported]),
            route('rfp.registration.download', [$rfp, $item, $uploaded]),
        ], array_column($response->json('files'), 'url'));
        $this->assertStringNotContainsString('private/search/', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_document_names_and_labels_match_and_the_filter_can_find_the_same_vehicles(): void
    {
        $imported = $this->record('IMPORT-002', ['imported_closed_at' => now()]);
        $imported->importedRegistrationDocuments()->create($this->document('unique-import-scan.pdf'));
        $record = $this->record('REQUEST-002');
        $rfp = $this->paymentRequest($record, 'RFP-002');
        $rfp->items()->first()->registrationDocuments()->create($this->document('unique-request-scan.pdf'));

        foreach (['unique-import-scan' => $imported, 'unique-request-scan' => $record] as $search => $match) {
            $this->getJson(route('lto.search', ['search' => $search]))->assertOk()
                ->assertJsonCount(1, 'vehicles')->assertJsonCount(1, 'files')
                ->assertJsonPath('vehicles.0.title', $match->cs_no);
            $this->get(route('lto.index', ['search' => $search]))->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $match->id);
        }
        $this->getJson(route('lto.search', ['search' => 'Official Receipt']))->assertOk()->assertJsonCount(2, 'files');
        $this->getJson(route('lto.search', ['search' => $rfp->request_series_code]))->assertOk()
            ->assertJsonCount(1, 'requests')->assertJsonCount(1, 'files');
    }

    public function test_search_preserves_staff_ownership_and_area_visibility_in_all_groups(): void
    {
        $otherStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        foreach ([
            ['created_by' => $this->staff->id, 'region' => 'NCR'],
            ['created_by' => $otherStaff->id, 'region' => 'NCR'],
            ['created_by' => $this->staff->id, 'region' => 'CEBU'],
        ] as $index => $attributes) {
            $record = $this->record('SHARED-'.$index, [...$attributes, 'imported_closed_at' => now()]);
            $record->importedRegistrationDocuments()->create($this->document('shared-import-'.$index.'.pdf'));
            $rfp = $this->paymentRequest($record, 'SHARED-RFP-'.$index, [
                'requested_by' => $attributes['created_by'], 'from_region' => $attributes['region'],
            ]);
            $rfp->items()->first()->registrationDocuments()->create($this->document('shared-request-'.$index.'.pdf'));
        }

        $this->getJson(route('lto.search', ['search' => 'SHARED']))->assertOk()
            ->assertJsonCount(1, 'vehicles')->assertJsonCount(1, 'requests')->assertJsonCount(2, 'files')
            ->assertJsonPath('vehicles.0.title', 'SHARED-0')->assertJsonPath('requests.0.title', 'SHARED-RFP-0');
        $this->getJson(route('lto.search', ['search' => 'shared-request-1']))->assertOk()
            ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
    }

    public function test_live_search_honors_filters_and_request_document_status(): void
    {
        $record = $this->record('FILTER-001', ['release_date' => '2026-10-10']);
        $approved = $this->paymentRequest($record, 'FILTER-APPROVED', ['status' => 'Approved']);
        $rejected = $this->paymentRequest($record, 'FILTER-REJECTED', ['status' => 'Rejected']);
        foreach ([$approved, $rejected] as $rfp) {
            $rfp->items()->first()->registrationDocuments()->create($this->document($rfp->rfp_number.'.pdf'));
        }
        $this->getJson(route('lto.search', [
            'search' => 'FILTER', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'area' => 'NCR',
            'release_month' => '2026-10', 'scope' => 'requests', 'rfp_status' => 'Approved',
        ]))->assertOk()->assertJsonCount(1, 'vehicles')->assertJsonCount(1, 'requests')->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.title', 'FILTER-APPROVED.pdf');
        foreach ([['brand' => 'MG'], ['branch' => 'OTHER'], ['area' => 'CEBU'], ['release_month' => '2026-09'], ['unit_status' => 'completed'], ['scope' => 'unrequested']] as $filter) {
            $this->getJson(route('lto.search', ['search' => 'FILTER', ...$filter]))->assertOk()
                ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
        }
    }

    public function test_search_is_bounded_validated_and_available_to_read_only_viewers(): void
    {
        for ($index = 0; $index < 8; $index++) {
            $this->record('BOUNDED-'.$index);
        }
        $this->getJson(route('lto.search', ['search' => 'BOUNDED']))->assertOk()->assertJsonCount(6, 'vehicles');
        $this->getJson(route('lto.search', ['search' => '   ']))->assertOk()->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
        $this->getJson(route('lto.search', ['search' => str_repeat('a', 256)]))->assertUnprocessable();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_GM,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]))
            ->getJson(route('lto.search', ['search' => 'BOUNDED']))->assertOk()->assertJsonCount(6, 'vehicles');
        auth()->logout();
        $this->getJson(route('lto.search', ['search' => 'BOUNDED']))->assertUnauthorized();
    }

    public function test_live_search_supports_processing_statuses_and_requests_without_a_linked_vehicle(): void
    {
        $record = $this->record('STATUS-LIVE');
        $rfp = $this->paymentRequest($record, 'STATUS-RFP');
        $item = $rfp->items()->first();
        $item->registrationDocuments()->create($this->document('status-or.pdf'));
        foreach (['for_request', 'short_payment', 'ready_for_or_cr_upload', 'completed', 'registration_transfer'] as $status) {
            $this->getJson(route('lto.search', ['search' => 'STATUS', 'unit_status' => $status]))->assertOk();
        }
        $this->getJson(route('lto.search', ['search' => 'STATUS', 'unit_status' => 'ready_for_or_cr_upload']))
            ->assertOk()->assertJsonCount(1, 'vehicles')->assertJsonCount(1, 'requests')->assertJsonCount(1, 'files');

        $item->update(['lto_record_id' => null, 'unit_snapshot' => ['customer' => 'HISTORICAL CUSTOMER']]);
        $this->getJson(route('lto.search', ['search' => 'HISTORICAL CUSTOMER']))->assertOk()
            ->assertJsonCount(0, 'vehicles')->assertJsonCount(1, 'requests')->assertJsonCount(1, 'files');

        $this->staff->update(['region' => null]);
        $this->getJson(route('lto.search', ['search' => 'STATUS']))->assertOk()
            ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
    }

    private function record(string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Live Customer', 'cs_no' => $csNo, 'status' => 'Released', 'created_by' => $this->staff->id,
            ...$attributes,
        ]);
    }

    private function paymentRequest(LtoRecord $record, string $number, array $attributes = []): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => $number, 'request_series_code' => 'SERIES-'.$number, 'request_type' => 'LTO Registration Fees',
            'brand' => $record->brand, 'from_region' => $record->region, 'payment_mode' => 'Check',
            'check_pay_to' => 'Live Payee', 'total_amount' => 5000, 'status' => 'Processing',
            'requested_by' => $this->staff->id, 'requested_date' => '2026-10-27', ...$attributes,
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fee', 'amount' => 5000]);

        return $rfp;
    }

    private function document(string $name): array
    {
        return [
            'document_type' => 'official_receipt', 'disk' => 'local', 'path' => 'private/search/'.$name,
            'original_name' => $name, 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $this->staff->id,
        ];
    }
}
