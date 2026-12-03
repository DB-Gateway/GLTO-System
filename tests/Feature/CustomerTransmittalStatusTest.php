<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerTransmittalStatusTest extends TestCase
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

    public function test_completed_uploads_wait_for_a_signed_transmittal_and_are_selectable_once(): void
    {
        $record = $this->imported();
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('REGISTERED', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Pending Transmittal (LTO)', VehicleFields::exportRegistrationStatus($record->fresh()));
        $this->assertTrue($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $annotated = $workflow->annotate(collect([$record->fresh()]), user: $this->staff)->sole();
        $this->assertTrue($annotated->transmittal_selectable);

        $form = $this->form();
        $record->update(['customer_transmittal_id' => $form->id]);
        $this->assertSame('Pending Transmittal (LTO)', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $annotated = $workflow->annotate(collect([$record->fresh()]), user: $this->staff)->sole();
        $this->assertFalse($annotated->transmittal_selectable);

        $form->update(['status' => 'Transmitted', 'transmitted_at' => now(), 'path' => 'signed-transmittal.pdf']);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Pending Transmittal (Dealer)', VehicleFields::exportRegistrationStatus($record->fresh()));
        $this->assertSame('Registered', $record->fresh()->status);

        $record->update([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $this->assertSame('Transmitted', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertSame('Transmitted', VehicleFields::exportRegistrationStatus($record->fresh()));
        $this->assertSame('Registered', $record->fresh()->status);
    }

    public function test_status_filters_include_document_complete_vehicles_without_a_physical_plate(): void
    {
        $pending = $this->imported();
        $transmitted = $this->imported([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $incomplete = $this->imported(['has_physical_plate' => false]);
        $form = $this->form(['status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now()]);
        $transmitted->update(['customer_transmittal_id' => $form->id]);

        foreach (['pending_transit' => [$pending->id, $incomplete->id], 'transmitted' => [$transmitted->id]] as $filter => $expectedIds) {
            $response = $this->get(route('lto.index', ['unit_status' => $filter]))->assertOk();
            $this->assertEqualsCanonicalizing($expectedIds, $response->viewData('rows')->getCollection()->pluck('record.id')->all());
        }
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Pending Transmittal (LTO)', $incomplete->fresh()->customerTransmittalStatus());
        $this->assertSame('REGISTERED', $workflow->vehicleDisplayStatus($incomplete->fresh(), $this->staff));
    }

    public function test_physical_plate_is_optional_for_transmittal_selection(): void
    {
        $record = $this->imported(['has_physical_plate' => false]);
        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => false, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'REGISTERED')
            ->assertJsonPath('transmittal_selectable', true);

        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'REGISTERED')
            ->assertJsonPath('transmittal_selectable', true);
    }

    public function test_request_handoff_waits_until_every_vehicle_is_transmitted(): void
    {
        $first = $this->imported(['imported_closed_at' => null, 'has_original_cr' => true]);
        $second = $this->imported(['imported_closed_at' => null, 'has_original_cr' => true]);
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'status' => 'Registered', 'from_region' => 'NCR', 'brand' => 'HONDA',
            'requested_by' => $this->staff->id, 'requested_date' => now(),
        ]);
        foreach ([$first, $second] as $record) {
            $item = $request->items()->create(['lto_record_id' => $record->id, 'amount' => 100, 'has_physical_plate' => true, 'has_original_cr' => true]);
            foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
                $item->registrationDocuments()->create($this->document($type));
            }
        }
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('REGISTERED', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $form = $this->form(['status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now()]);
        $first->update(['customer_transmittal_id' => $form->id]);
        $this->assertSame('Pending Transmittal (LTO)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $second->update(['customer_transmittal_id' => $form->id]);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));

        $dealerDone = [
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ];
        $first->update($dealerDone);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $second->update($dealerDone);
        $this->assertSame('Transmitted', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $this->assertSame('Registered', $request->fresh()->status);
    }

    public function test_timeline_activates_transmittal_after_uploads_and_completes_it_after_the_signed_scan(): void
    {
        $record = $this->imported();
        $service = app(RequestTimelineService::class);
        $step = collect($service->getVehicleTimelineSteps($record->fresh(), $this->staff))->firstWhere('title', 'Dealer Transmittal');
        $this->assertSame('current', $step['status']);
        $this->assertSame('Pending Transmittal (LTO)', $step['role_label']);
        $form = $this->form(['status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now()]);
        $record->update(['customer_transmittal_id' => $form->id]);
        $step = collect($service->getVehicleTimelineSteps($record->fresh(), $this->staff))->firstWhere('title', 'Dealer Transmittal');
        $this->assertSame('completed', $step['status']);
        $this->assertSame('Pending Transmittal (Dealer)', $step['role_label']);
    }

    public function test_request_with_a_signed_or_cr_only_form_waits_for_the_signed_physical_plate_form(): void
    {
        $record = $this->imported(['has_physical_plate' => false, 'outstanding_balance' => 0]);
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-PARTIAL-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'status' => 'Registered', 'from_region' => 'NCR', 'brand' => 'HONDA',
            'requested_by' => $this->staff->id, 'requested_date' => now(),
        ]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'amount' => 100]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create($this->document($type));
        }
        $form = $this->form([
            'status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now(),
            'vehicles' => [['id' => $record->id, 'has_physical_plate' => false]],
        ]);
        $record->update(['customer_transmittal_id' => $form->id, 'customer_transmittal_includes_plate' => false]);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $this->get(route('rfp.show', $request))->assertOk()->assertSee('PENDING TRANSMITTAL (DEALER)');
        $this->get(route('lto.index', ['rfp_status' => 'Pending Transmittal']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $this->get(route('lto.index', ['rfp_status' => 'Incomplete Transmittal']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $this->get(route('lto.index', ['rfp_status' => 'Transmitted']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());

        $record->update(['has_physical_plate' => true, 'has_original_cr' => true, 'dealer_receipt_saved_at' => now()]);
        $plateForm = $this->form(['type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE]);
        $record->update(['physical_plate_transmittal_id' => $plateForm->id]);
        $this->assertSame('Pending Transmittal (LTO)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $plateForm->update(['status' => 'Transmitted', 'path' => 'signed-plate.pdf', 'transmitted_at' => now()]);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $this->get(route('lto.index', ['rfp_status' => 'Transmitted']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());

        $record->update([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $this->assertSame('Transmitted', $workflow->requestDisplayStatus($request->fresh(), $this->staff));
        $this->get(route('lto.index', ['rfp_status' => 'Transmitted']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
    }

    public function test_unsettled_vehicle_short_payment_prevents_pending_transit_selection(): void
    {
        $record = $this->imported(['short_payment_amount' => 500, 'short_payment_status' => 'None']);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertFalse($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertFalse($workflow->annotate(collect([$record->fresh()]), user: $this->staff)->sole()->transmittal_selectable);
        $this->assertSame('For Short Payment', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $record->update(['short_payment_status' => 'Accomplished']);
        $this->assertTrue($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertTrue($workflow->annotate(collect([$record->fresh()]), user: $this->staff)->sole()->transmittal_selectable);
    }

    public function test_dashboard_transmittal_counts_follow_staff_and_dealer_visibility(): void
    {
        $ready = $this->imported();
        $unsigned = $this->imported(['customer_transmittal_id' => $this->form()->id]);
        $transmitted = $this->imported();
        $receivingComplete = $this->imported([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $foreign = $this->imported(['region' => 'CEBU', 'branch' => 'HONDA CEBU']);
        $awaitingPlate = $this->imported(['has_physical_plate' => false, 'customer_transmittal_includes_plate' => false]);
        $receivedOrCr = $this->imported([
            'has_physical_plate' => false, 'customer_transmittal_includes_plate' => false,
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_receipt_saved_at' => now(),
        ]);
        $this->imported(['short_payment_amount' => 500, 'short_payment_status' => 'For Approval']);
        $this->imported(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL]);
        $missingOr = $this->imported();
        $missingOr->importedRegistrationDocuments()->where('document_type', ImportedRegistrationDocument::OFFICIAL_RECEIPT)->delete();
        $form = $this->form(['status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now()]);
        $transmitted->update(['customer_transmittal_id' => $form->id]);
        $receivingComplete->update(['customer_transmittal_id' => $form->id]);
        $awaitingPlate->update(['customer_transmittal_id' => $form->id]);
        $receivedOrCr->update(['customer_transmittal_id' => $form->id]);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $pendingUrl = route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']);
        $completedUrl = route('customer-transmittals.index', ['transmittal_status' => 'transmitted']);
        foreach ([$this->staff, $dealer] as $user) {
            $expected = [$ready->id, $unsigned->id, $transmitted->id, $awaitingPlate->id, $receivedOrCr->id];
            $dashboard = $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertViewHas('pendingTransitCount', count($expected))->assertViewHas('transmittedCount', 1)
                ->assertSee($user->transmittalLabel())->assertSee($pendingUrl)
                ->assertDontSee('Incomplete Transmittal')->assertDontSee('Partial Completed');
            $xpath = $this->xpath($dashboard->getContent());
            $bullet = $xpath->query('//section[@aria-labelledby="dashboardCustomerTransmittalTitle"]//a[.//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Completed Transmittal"]]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $bullet);
            $this->assertSame($completedUrl, $bullet->getAttribute('href'));
            $this->assertSame('1', $xpath->evaluate('normalize-space(.//span[contains(@class,"dashboard-ongoing-status-count")])', $bullet));
            $units = $this->get($pendingUrl)->assertOk()->viewData('units');
            $this->assertEqualsCanonicalizing($expected, $units->getCollection()->modelKeys());
            $units = $this->get($completedUrl)->assertOk()->viewData('units');
            $this->assertEqualsCanonicalizing([$receivingComplete->id], $units->getCollection()->modelKeys());
        }

        // CNC Bank Transmittal counts are driven by Original CR confirmation and CNC Confirm completion.
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 0)
            ->assertSee('Bank Transmittal');

        $ready->update(['has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'outstanding_balance' => 300000]);
        $foreign->update([
            'has_original_cr' => true, 'original_cr_confirmed_at' => now(), 'outstanding_balance' => 300000,
            'bank_transmittal_completed_at' => now(), 'bank_transmittal_completed_by' => $cnc->id,
        ]);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('originalCrAvailableCount', 1)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 0);
        $this->assertEqualsCanonicalizing([$ready->id], $this->get($pendingUrl)->assertOk()->viewData('units')->getCollection()->modelKeys());
        $this->assertSame([], $this->get($completedUrl)->assertOk()->viewData('units')->getCollection()->modelKeys());
    }

    public function test_only_dealers_can_click_transmitted_status_badges_to_open_receipt_confirmation(): void
    {
        $record = $this->imported([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $form = $this->form(['status' => 'Transmitted', 'path' => 'signed.pdf', 'transmitted_at' => now()]);
        $record->update(['customer_transmittal_id' => $form->id]);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $receiptUrl = route('lto.show', $record).'#dealer-receipt-confirmation';
        $transmittedTable = route('lto.index', ['scope' => 'units', 'transmittal_status' => 'transmitted']);

        foreach ([$this->staff, $dealer] as $user) {
            $this->actingAs($user);
            $dashboard = $this->get(route('dashboard'))->assertOk()->getContent();
            $dashboardRow = $this->xpath($dashboard)->query('//*[@data-table-row-key="'.$record->id.'"]')->item(0);
            $this->assertSame($user->isDealers() ? $receiptUrl : route('customer-transmittals.show', $form), $dashboardRow->getAttribute('data-row-href'));

            $table = $this->get($transmittedTable)->assertOk()->getContent();
            foreach ([$dashboard, $table] as $page) {
                $badge = $this->xpath($page)->query('//*[contains(@class, "status-card-tone-badge") and normalize-space()="Completed Transmittal"]')->item(0);
                $this->assertSame($user->isDealers() ? $receiptUrl : '', $badge->getAttribute('href'));
            }
            $viewLink = $this->xpath($table)->query('//a[@aria-label="View vehicle '.$record->cs_no.'"]')->item(0);
            $this->assertSame($user->isDealers() ? $receiptUrl : route('lto.show', $record), $viewLink->getAttribute('href'));
        }

        $this->get($receiptUrl)->assertOk()->assertSee('id="dealer-receipt-confirmation"', false);
    }

    public function test_detail_dropdowns_show_accessible_records_linked_to_the_current_record(): void
    {
        $first = $this->imported();
        $second = $this->imported();
        $unrelated = $this->imported();
        $form = $this->form(['records_count' => 2]);
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-RELATED-REQUEST', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'status' => 'Registered', 'from_region' => 'NCR', 'brand' => 'HONDA',
            'requested_by' => $this->staff->id, 'requested_date' => now(),
        ]);
        foreach ([$first, $second] as $record) {
            $record->update(['customer_transmittal_id' => $form->id]);
            $request->items()->create(['lto_record_id' => $record->id, 'amount' => 100]);
        }
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $first->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_CANCELLED, 'requested_by' => $this->staff->id,
        ]);

        $firstUrl = route('lto.show', $first);
        $secondUrl = route('lto.show', $second);
        $formUrl = route('customer-transmittals.show', $form);
        $requestUrl = route('rfp.show', $request);
        $transferUrl = route('transfers.show', $transfer);
        $expected = [
            $firstUrl => [$requestUrl, $transferUrl, $formUrl],
            $secondUrl => [$requestUrl, $formUrl],
            $formUrl => [$requestUrl, $transferUrl, $firstUrl, $secondUrl],
            $requestUrl => [$transferUrl, $formUrl, $firstUrl, $secondUrl],
            $transferUrl => [$requestUrl, $formUrl, $firstUrl],
            route('lto.show', $unrelated) => [],
        ];

        foreach ($expected as $url => $links) {
            $this->assertRelatedLinks($url, $links);
        }

        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
        $this->assertRelatedLinks($firstUrl, [$requestUrl, $formUrl]);
    }

    private function assertRelatedLinks(string $url, array $links): void
    {
        $xpath = $this->xpath($this->get($url)->assertOk()->getContent());
        $this->assertSame($links === [] ? 0 : 1, $xpath->query('//details[@data-related-records]')->length);
        $actual = [];
        foreach ($xpath->query('//details[@data-related-records]//a') as $link) {
            $actual[] = $link->getAttribute('href');
        }
        $this->assertEqualsCanonicalizing($links, $actual);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function imported(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'TRANSMITTAL CUSTOMER', 'cs_no' => 'CT-'.Str::uuid(),
            'status' => 'Registered', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true, 'created_by' => $this->staff->id, 'transmittal_type' => 'Cash',
        ], $overrides));
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }

        return $record;
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
    }

    private function form(array $overrides = []): CustomerTransmittal
    {
        return CustomerTransmittal::create(array_replace([
            'type' => 'cash', 'status' => 'Pending', 'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name, 'records_count' => 1, 'vehicles' => [],
        ], $overrides));
    }
}
