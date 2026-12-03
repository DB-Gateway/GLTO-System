<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\ProcessingNotifications;
use App\Support\VehicleBranches;
use Database\Seeders\RegionalDealerAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DealerAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_95_seeded_dealers_see_only_their_exact_assigned_branch_records(): void
    {
        $this->seed(RegionalDealerAccountsSeeder::class);

        $dealers = User::query()
            ->where('role', User::ROLE_DEALERS)
            ->orderBy('id')
            ->get();
        $this->assertCount(95, $dealers);

        $recordIdByDealerId = [];
        foreach ($dealers as $index => $dealer) {
            $record = $this->createRecord([
                'cs_no' => 'DL'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                'brand' => $dealer->brand,
                'branch' => $dealer->branch,
                'region' => $dealer->region,
                'customer' => 'CUSTOMER '.($index + 1),
            ]);
            $recordIdByDealerId[$dealer->id] = $record->id;
        }

        $workflow = app(LtoRequestWorkflow::class);
        foreach ($dealers as $dealer) {
            $visibleIds = $workflow->visibleRecords($dealer)->pluck('id')->all();
            $this->assertSame(
                [$recordIdByDealerId[$dealer->id]],
                $visibleIds,
                "Dealer {$dealer->username} ({$dealer->branch} / {$dealer->region}) leaked or missed records."
            );
        }
    }

    public function test_dealer_cannot_access_or_mutate_other_dealers_records_documents_or_receipts(): void
    {
        Storage::fake('registration_documents');
        Storage::fake('local');

        $dealerA = $this->makeDealer('HONDA', 'Honda Makati', 'NCR');
        $dealerB = $this->makeDealer('HONDA', 'Honda Alabang', 'NCR');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $recordA = $this->createRecord([
            'cs_no' => 'DLRA0001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'customer' => 'CUSTOMER ALPHA',
            'imported_closed_at' => now(),
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'manual_source_disk' => 'local',
            'manual_source_path' => 'manual/a.pdf',
            'manual_source_name' => 'source-a.pdf',
            'manual_source_mime' => 'application/pdf',
        ]);
        $recordB = $this->createRecord([
            'cs_no' => 'DLRB0001',
            'brand' => 'HONDA',
            'branch' => 'HONDA ALABANG',
            'region' => 'NCR',
            'customer' => 'CUSTOMER BETA',
            'imported_closed_at' => now(),
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'manual_source_disk' => 'local',
            'manual_source_path' => 'manual/b.pdf',
            'manual_source_name' => 'source-b.pdf',
            'manual_source_mime' => 'application/pdf',
        ]);
        Storage::disk('local')->put('manual/a.pdf', '%PDF-1.4 a');
        Storage::disk('local')->put('manual/b.pdf', '%PDF-1.4 b');
        Storage::disk('registration_documents')->put('or-b.pdf', '%PDF-1.4 or-b');
        Storage::disk('registration_documents')->put('receipt-b.pdf', '%PDF-1.4 receipt-b');
        Storage::disk('registration_documents')->put('transmittal-b.pdf', '%PDF-1.4 transmittal-b');
        Storage::disk('registration_documents')->put('rfp-or-b.pdf', '%PDF-1.4 rfp-or-b');

        $importedDocB = ImportedRegistrationDocument::create([
            'lto_record_id' => $recordB->id,
            'document_type' => ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'or-b.pdf',
            'original_name' => 'or-b.pdf',
            'mime_type' => 'application/pdf',
            'size' => 14,
            'uploaded_by' => $staff->id,
        ]);

        $transmittalB = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => 'Transmitted',
            'records_count' => 1,
            'vehicles' => [['cs_no' => $recordB->cs_no, 'customer' => $recordB->customer]],
            'prepared_by' => $staff->id,
            'prepared_by_name' => $staff->name,
            'uploaded_by' => $staff->id,
            'disk' => 'registration_documents',
            'path' => 'transmittal-b.pdf',
            'original_name' => 'transmittal-b.pdf',
            'mime_type' => 'application/pdf',
            'size' => 23,
            'transmitted_at' => now(),
        ]);
        $recordB->forceFill(['customer_transmittal_id' => $transmittalB->id])->save();

        $receiptDocB = DealerReceiptDocument::create([
            'lto_record_id' => $recordB->id,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'receipt-b.pdf',
            'original_name' => 'receipt-b.pdf',
            'mime_type' => 'application/pdf',
            'size' => 19,
            'uploaded_by' => $dealerB->id,
        ]);

        $rfpB = $this->createRfp($staff, [$recordB], ['rfp_number' => 'RFP-DLR-B-01', 'request_series_code' => 'SER-DLR-B-01']);
        $itemB = $rfpB->items()->firstOrFail();
        $regDocB = VehicleRegistrationDocument::create([
            'payment_request_item_id' => $itemB->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'rfp-or-b.pdf',
            'original_name' => 'rfp-or-b.pdf',
            'mime_type' => 'application/pdf',
            'size' => 18,
            'uploaded_by' => $staff->id,
        ]);

        $this->actingAs($dealerA);

        // Own record is accessible, sibling branch record is 404.
        $this->get(route('lto.show', $recordA))->assertOk();
        $this->get(route('lto.show', $recordB))->assertNotFound();

        // Live search and tampered query filters never return Dealer B's record.
        $this->getJson(route('lto.search', ['search' => 'DLRB0001']))
            ->assertOk()
            ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
        $this->get(route('lto.index', ['branch' => 'HONDA ALABANG', 'area' => 'NCR']))
            ->assertOk()
            ->assertViewHas('totalUnits', 0);

        // All document, receipt, confirmation, and transmittal endpoints block Dealer A on Dealer B's record.
        $this->get(route('lto.receipt', $recordB))->assertNotFound();
        $this->get(route('lto.receipt.pdf', $recordB))->assertNotFound();
        $this->patch(route('lto.receipt-confirmation.update', $recordB), ['received_or' => 1])->assertNotFound();
        $this->post(route('lto.receipt-confirmation.undo', $recordB))->assertNotFound();
        $this->patch(route('lto.receipt-recipient.update', $recordB), ['dealer_received_by' => 'customer'])->assertNotFound();
        $this->post(route('lto.cr-reminder.acknowledge', $recordB), ['acknowledged' => 1, 'photocopy' => 0])->assertNotFound();
        $this->post(route('lto.receipt-documents.upload', $recordB), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->create('hack.pdf', 10, 'application/pdf'),
        ])->assertNotFound();
        $this->get(route('lto.receipt-documents.download', [$recordB, $receiptDocB]))->assertNotFound();
        $this->get(route('lto.receipt-documents.preview', [$recordB, $receiptDocB]))->assertNotFound();
        $this->post(route('lto.receipt-documents.undo', [$recordB, $receiptDocB]))->assertNotFound();
        $this->get(route('lto.imported-registration.download', [$recordB, $importedDocB]))->assertForbidden();
        $this->get(route('lto.imported-registration.preview', [$recordB, $importedDocB]))->assertForbidden();
        $this->get(route('lto.manual-source.preview', $recordB))->assertNotFound();
        $this->get(route('customer-transmittals.show', $transmittalB))->assertNotFound();
        $this->get(route('customer-transmittals.preview', $transmittalB))->assertNotFound();
        $this->get(route('rfp.show', $rfpB))->assertForbidden();
        $this->get(route('rfp.registration.download', [$rfpB, $itemB, $regDocB]))->assertForbidden();
        $this->get(route('rfp.registration.preview', [$rfpB, $itemB, $regDocB]))->assertForbidden();
        $this->get(route('rfp.activity', $rfpB))->assertForbidden();

        // LTO-only operational JSON endpoints stay forbidden for Dealers.
        $this->get(route('registration.cancelled-history.index'))->assertForbidden();
        $this->get(route('lto.import.activity'))->assertForbidden();
    }

    public function test_mixed_branch_rfp_and_short_payment_do_not_leak_on_show_transmittals_or_export_queue(): void
    {
        $dealerA = $this->makeDealer('HONDA', 'Honda Makati', 'NCR');
        $dealerB = $this->makeDealer('HONDA', 'Honda Alabang', 'NCR');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $recordA = $this->createRecord(['cs_no' => 'MIXA0001', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'has_physical_plate' => true, 'has_original_cr' => true]);
        $recordB = $this->createRecord(['cs_no' => 'MIXB0001', 'brand' => 'HONDA', 'branch' => 'HONDA ALABANG', 'region' => 'NCR', 'has_physical_plate' => true, 'has_original_cr' => true]);

        // Mixed-branch RFP linking both Dealer A and Dealer B (invisible to both dealers).
        $mixedRfp = $this->createRfp($staff, [$recordA, $recordB], [
            'rfp_number' => 'RFP-MIXED-LEAK-99',
            'request_series_code' => 'SER-MIXED-LEAK-99',
            'status' => 'Registered',
        ]);
        $mixedRfp->items()->where('lto_record_id', $recordA->id)->update([
            'unit_snapshot' => [
                'cs_no' => $recordA->cs_no,
                'additional_fees' => [[
                    'item_name' => 'Regular Plate Request',
                    'plate_number' => 'SECRETPLATE9',
                    'amount' => 1500,
                ]],
            ],
        ]);

        // Visible single-branch RFP for Dealer A with an invisible mixed-branch child short-payment RFP.
        $recordA2 = $this->createRecord(['cs_no' => 'OWN20001', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR']);
        $visibleSourceRfp = $this->createRfp($staff, [$recordA2], [
            'rfp_number' => 'RFP-OWN-SRC-01',
            'request_series_code' => 'SER-OWN-SRC-01',
            'status' => 'Processing',
        ]);
        $invisibleChildSp = $this->createRfp($staff, [$recordA2, $recordB], [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $visibleSourceRfp->id,
            'rfp_number' => 'RFP-HIDDEN-SP-88',
            'request_series_code' => 'SER-HIDDEN-SP-88',
            'status' => 'For Approval',
        ]);

        // Dealer A opens lto.show on recordA: primaryRfp must be null and hidden RFP plate/number must not leak.
        $this->actingAs($dealerA)
            ->get(route('lto.show', $recordA))
            ->assertOk()
            ->assertViewHas('primaryRfp', null)
            ->assertDontSee('RFP-MIXED-LEAK-99')
            ->assertDontSee('SER-MIXED-LEAK-99')
            ->assertDontSee('SECRETPLATE9');

        // Dealer A searching customer-transmittals by invisible mixed RFP number must return 0 units.
        $this->actingAs($dealerA)
            ->get(route('customer-transmittals.index', ['search' => 'RFP-MIXED-LEAK-99']))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->total() === 0);

        // Dealer A live-searching lto.search by invisible child short-payment RFP number must return 0 matches.
        $this->actingAs($dealerA)
            ->getJson(route('lto.search', ['search' => $invisibleChildSp->rfp_number]))
            ->assertOk()
            ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);

        // Dealer A exporting RFP queue filtered by invisible child short-payment RFP number must return 0 data rows.
        $exportResponse = $this->actingAs($dealerA)
            ->get(route('rfp.export.list', ['search' => $invisibleChildSp->rfp_number]))
            ->assertOk();
        $rows = $this->xlsxRows($exportResponse->streamedContent());
        $this->assertCount(1, $rows, 'Search for invisible child short-payment RFP must not match parent RFP in exportQueue.');

        // Dealer A exporting RFP queue filtered by invisible child short-payment status must also not match parent RFP.
        $statusExportResponse = $this->actingAs($dealerA)
            ->get(route('rfp.export.list', ['status' => 'For Approval']))
            ->assertOk();
        $statusRows = $this->xlsxRows($statusExportResponse->streamedContent());
        $this->assertCount(1, $statusRows, 'Status filter must not match invisible child short-payment RFP in exportQueue.');
    }

    public function test_mixed_branch_transmittal_does_not_leak_reference_or_link_on_vehicle_show(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('mixed-transmittal.pdf', '%PDF-1.4 mixed');

        $dealerA = $this->makeDealer('HONDA', 'Honda Makati', 'NCR');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $recordA = $this->createRecord([
            'cs_no' => 'TRMA0001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => false,
            'customer_transmittal_includes_plate' => false,
        ]);
        $recordB = $this->createRecord([
            'cs_no' => 'TRMB0001',
            'brand' => 'HONDA',
            'branch' => 'HONDA ALABANG',
            'region' => 'NCR',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'has_physical_plate' => false,
            'customer_transmittal_includes_plate' => false,
        ]);

        $mixedTransmittal = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => 'Transmitted',
            'records_count' => 2,
            'vehicles' => [
                ['cs_no' => $recordA->cs_no, 'customer' => $recordA->customer],
                ['cs_no' => $recordB->cs_no, 'customer' => $recordB->customer],
            ],
            'prepared_by' => $staff->id,
            'prepared_by_name' => $staff->name,
            'uploaded_by' => $staff->id,
            'disk' => 'registration_documents',
            'path' => 'mixed-transmittal.pdf',
            'original_name' => 'mixed-transmittal.pdf',
            'mime_type' => 'application/pdf',
            'size' => 14,
            'transmitted_at' => now(),
        ]);
        $recordA->forceFill(['customer_transmittal_id' => $mixedTransmittal->id])->save();
        $recordB->forceFill(['customer_transmittal_id' => $mixedTransmittal->id])->save();

        $this->actingAs($dealerA);
        $this->get(route('customer-transmittals.show', $mixedTransmittal))->assertNotFound();
        $this->get(route('customer-transmittals.preview', $mixedTransmittal))->assertNotFound();
        $this->get(route('lto.show', $recordA))
            ->assertOk()
            ->assertDontSee($mixedTransmittal->reference())
            ->assertDontSee(route('customer-transmittals.show', $mixedTransmittal));
    }

    public function test_dealer_gm_is_strictly_brand_scoped_and_cannot_fall_through_to_global_access(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('mitsu-or.pdf', '%PDF-1.4 mitsu');

        $hondaDealerGm = User::factory()->create([
            'role' => User::ROLE_DEALER_GM,
            'status' => 'active',
            'brand' => 'HONDA',
            'region' => null,
            'branch' => null,
        ]);
        $unassignedDealerGm = User::factory()->create([
            'role' => User::ROLE_DEALER_GM,
            'status' => 'active',
            'brand' => null,
            'region' => null,
            'branch' => null,
        ]);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $hondaRecord = $this->createRecord(['cs_no' => 'DGMH0001', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR']);
        $mitsuRecord = $this->createRecord(['cs_no' => 'DGMM0001', 'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI MAKATI', 'region' => 'NCR']);

        $hondaRfp = $this->createRfp($staff, [$hondaRecord], ['brand' => 'HONDA', 'rfp_number' => 'RFP-DGM-H1']);
        $mitsuRfp = $this->createRfp($staff, [$mitsuRecord], ['brand' => 'MITSUBISHI', 'rfp_number' => 'RFP-DGM-M1']);
        $mitsuItem = $mitsuRfp->items()->firstOrFail();
        $mitsuDoc = VehicleRegistrationDocument::create([
            'payment_request_item_id' => $mitsuItem->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'mitsu-or.pdf',
            'original_name' => 'mitsu-or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 14,
            'uploaded_by' => $staff->id,
        ]);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame([$hondaRecord->id], $workflow->visibleRecords($hondaDealerGm)->pluck('id')->all());
        $this->assertSame([$hondaRfp->id], $workflow->visibleRequests($hondaDealerGm)->pluck('id')->all());
        $this->assertSame([], $workflow->visibleRecords($unassignedDealerGm)->pluck('id')->all());
        $this->assertSame([], $workflow->visibleRequests($unassignedDealerGm)->pluck('id')->all());

        $this->actingAs($hondaDealerGm);
        $this->get(route('lto.show', $hondaRecord))->assertOk();
        $this->get(route('lto.show', $mitsuRecord))->assertNotFound();
        $this->get(route('rfp.show', $mitsuRfp))->assertForbidden();
        $this->get(route('rfp.registration.download', [$mitsuRfp, $mitsuItem, $mitsuDoc]))->assertForbidden();
        $this->get(route('rfp.registration.preview', [$mitsuRfp, $mitsuItem, $mitsuDoc]))->assertForbidden();
        $this->get(route('rfp.activity', $mitsuRfp))->assertForbidden();
    }

    public function test_misconfigured_dealers_and_branch_gm_isolation_and_notifications(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $recordA = $this->createRecord(['cs_no' => 'CFGA0001', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR']);
        $recordB = $this->createRecord(['cs_no' => 'CFGB0001', 'brand' => 'HONDA', 'branch' => 'HONDA ALABANG', 'region' => 'NCR']);
        $this->createRfp($staff, [$recordA], ['rfp_number' => 'RFP-CFG-A']);
        $this->createRfp($staff, [$recordA, $recordB], ['rfp_number' => 'RFP-CFG-MIXED']);

        $misconfiguredDealers = [
            'missing_branch' => User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => null, 'brand' => 'HONDA']),
            'unknown_branch' => User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'UNKNOWN DEALER', 'brand' => 'HONDA']),
            'region_mismatch' => User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'CEBU', 'branch' => 'Honda Makati', 'brand' => 'HONDA']),
            'brand_mismatch' => User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'Honda Makati', 'brand' => 'MITSUBISHI']),
            'unassigned_gm' => User::factory()->create(['role' => User::ROLE_GM, 'status' => 'active', 'region' => null, 'branch' => null, 'brand' => null]),
        ];

        $workflow = app(LtoRequestWorkflow::class);
        $transmittals = app(CustomerTransmittalWorkflow::class);
        foreach ($misconfiguredDealers as $label => $account) {
            $this->assertSame([], $workflow->visibleRecords($account)->pluck('id')->all(), "Account {$label} must see 0 records.");
            $this->assertSame([], $workflow->visibleRequests($account)->pluck('id')->all(), "Account {$label} must see 0 requests.");
            $this->assertSame([], $transmittals->visibleTransmittals($account)->pluck('id')->all(), "Account {$label} must see 0 transmittals.");
        }

        // Branch-scoped GM only sees own branch and must not receive vehicle notifications for mixed-branch RFPs.
        $gmA = User::factory()->create([
            'role' => User::ROLE_GM,
            'status' => 'active',
            'region' => 'NCR',
            'brand' => 'HONDA',
            'branch' => 'Honda Makati',
        ]);
        $this->assertSame([$recordA->id], $workflow->visibleRecords($gmA)->pluck('id')->all());

        app(ProcessingNotifications::class)->sendToVehicles(
            collect([$recordA]),
            'vehicle.test_mixed',
            fn (LtoRecord $r) => 'Vehicle update: '.$r->cs_no,
            fn (LtoRecord $r) => 'Test vehicle update on mixed RFP for '.$r->cs_no,
            'NCR',
            fn (User $u) => $u->id === $gmA->id,
            $staff->id
        );
        $this->assertSame(0, LtoNotification::query()->where('user_id', $gmA->id)->count());
    }

    private function makeDealer(string $brand, string $branch, string $region): User
    {
        return User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'brand' => $brand,
            'branch' => $branch,
            'region' => $region,
        ]);
    }

    private function createRecord(array $attributes = []): LtoRecord
    {
        static $counter = 0;
        $counter++;
        $branch = $attributes['branch'] ?? 'HONDA MAKATI';
        $entry = VehicleBranches::find($branch);

        return LtoRecord::create([
            'brand' => $attributes['brand'] ?? ($entry['brand'] ?? 'HONDA'),
            'branch' => $branch,
            'region' => $attributes['region'] ?? ($entry['region'] ?? 'NCR'),
            'business_unit' => $attributes['business_unit'] ?? $branch,
            'model' => 'CITY',
            'cs_no' => $attributes['cs_no'] ?? 'TST'.str_pad((string) $counter, 5, '0', STR_PAD_LEFT),
            'customer' => $attributes['customer'] ?? 'TEST CUSTOMER '.$counter,
            'status' => $attributes['status'] ?? 'For Request',
            'yana_status' => $attributes['yana_status'] ?? 'For Request',
            'outstanding_balance' => $attributes['outstanding_balance'] ?? 0,
            ...$attributes,
        ]);
    }

    /** @param array<int, LtoRecord> $records */
    private function createRfp(User $requester, array $records, array $attributes = []): PaymentRequest
    {
        static $rfpCounter = 0;
        $rfpCounter++;
        $first = $records[0];

        $rfp = PaymentRequest::create([
            'rfp_number' => $attributes['rfp_number'] ?? 'RFP-ISO-'.$rfpCounter,
            'request_series_code' => $attributes['request_series_code'] ?? 'SER-ISO-'.$rfpCounter,
            'request_type' => $attributes['request_type'] ?? LtoRequestWorkflow::REGISTRATION,
            'from_region' => $attributes['from_region'] ?? $first->region,
            'brand' => $attributes['brand'] ?? $first->brand,
            'requested_date' => now()->toDateString(),
            'requested_by' => $requester->id,
            'check_pay_to' => 'LTO LIAISON',
            'purpose' => 'LTO Registration',
            'total_amount' => 5000 * count($records),
            'status' => $attributes['status'] ?? 'Processing',
            ...$attributes,
        ]);

        foreach ($records as $record) {
            $rfp->items()->create([
                'lto_record_id' => $record->id,
                'item_description' => $record->cs_no.' - '.$record->customer,
                'amount' => 5000,
                'unit_snapshot' => [
                    'cs_no' => $record->cs_no,
                    'customer' => $record->customer,
                    'branch' => $record->branch,
                    'model' => $record->model,
                ],
            ]);
        }

        return $rfp;
    }

    /** @return list<list<string>> */
    private function xlsxRows(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'rfp-export-');
        file_put_contents($path, $binary);
        try {
            $book = IOFactory::load($path);
            $rows = $book->getActiveSheet()->toArray(null, false, false, false);
            $book->disconnectWorksheets();

            return array_values(array_map(
                fn (array $row) => array_map(fn ($cell) => (string) ($cell ?? ''), $row),
                $rows
            ));
        } finally {
            @unlink($path);
        }
    }
}
