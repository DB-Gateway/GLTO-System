<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DashboardDealerDocumentCardsTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    public static function portalRoles(): array
    {
        return [[User::ROLE_DEALERS], [User::ROLE_CENTRAL_ADMIN], [User::ROLE_GM]];
    }

    #[DataProvider('portalRoles')]
    public function test_document_cards_and_drilldowns_follow_transmitted_availability_and_completed_receipts(string $role): void
    {
        $user = User::factory()->create([
            'role' => $role, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'brand' => 'HONDA',
        ]);
        $cashAvailable = $this->record();
        $financingComplete = $this->record([
            'outstanding_balance' => 1000,
            'dealer_received_or_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
        ], 'financing', ['has_physical_plate' => false]);
        $cashComplete = $this->record([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $partial = $this->record(['dealer_received_or_at' => now()], 'cash', ['official_receipt' => false]);
        $this->record(['brand' => 'MG', 'branch' => 'MG OTIS']);
        $untransmitted = $this->record();
        $untransmitted->customerTransmittal->update(['status' => 'Pending Transit', 'transmitted_at' => null]);

        $dashboard = $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalUnits', 5)
            ->assertViewHas('registeredVehicleCount', 3)
            ->assertViewHas('completedVehicleCount', 2)
            ->assertViewHas('pendingTransitCount', 4)
            ->assertViewHas('transmittedCount', 1)
            ->assertViewHas('availableDocumentCounts', ['or' => 1, 'cr' => 2, 'plate' => 2])
            ->assertViewHas('customerReceivedCounts', ['or' => 2, 'cr' => 1, 'plate' => 2])
            ->assertSee('Registration Documents')->assertSee('Pending OR')->assertSee('Pending CR')->assertSee('Pending Physical Plate')
            ->assertDontSee('Available Documents')->assertDontSee('Customer Received')
            ->assertSee('Vehicles Uploaded')->assertDontSee('Total Vehicles')->assertDontSee('Completed Vehicles')
            ->assertDontSee('Registration Documents &amp; Receiving', false);

        $dom = new \DOMDocument;
        @$dom->loadHTML($dashboard->getContent());
        $xpath = new \DOMXPath($dom);
        $completedTransmittalBullet = $xpath->query('//section[@aria-labelledby="dashboardVehiclesTitle"]//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Completed Transmittal"]');
        $this->assertCount($user->isDealers() ? 1 : 0, $completedTransmittalBullet);
        $this->assertCount(0, $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//*[@class="dashboard-ongoing-heading" and normalize-space(.)="Request for Payment"]'));
        foreach ([
            'available_or' => [$cashAvailable->id],
            'available_cr' => [$cashAvailable->id, $partial->id],
            'available_plate' => [$cashAvailable->id, $partial->id],
            'customer_received_or' => [$financingComplete->id, $cashComplete->id],
            'customer_received_cr' => [$cashComplete->id],
            'customer_received_plate' => [$financingComplete->id, $cashComplete->id],
            'pending_transit' => [$cashAvailable->id, $financingComplete->id, $partial->id, $untransmitted->id],
            'transmitted' => [$cashComplete->id],
        ] as $filter => $expected) {
            sort($expected);
            $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => $filter]))->assertOk()
                ->assertViewHas('unitStatus', $filter)
                ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->sort()->values()->all() === $expected);
        }

        // Clearing the balance changes the completed counts immediately even
        // though the earlier receiving confirmation remains saved.
        $financingComplete->update(['outstanding_balance' => 0]);
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('registeredVehicleCount', 4)
            ->assertViewHas('completedVehicleCount', 1)
            ->assertViewHas('pendingTransitCount', 4)
            ->assertViewHas('transmittedCount', 1)
            ->assertViewHas('availableDocumentCounts', ['or' => 2, 'cr' => 2, 'plate' => 2])
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1]);
    }

    public function test_staff_vehicle_card_and_filters_match_their_processor_scope_without_dealer_cards(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $registered = $this->record(['created_by' => $staff->id]);
        $completed = $this->record([
            'created_by' => $staff->id, 'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $this->record();

        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalUnits', 2)->assertViewHas('registeredVehicleCount', 1)->assertViewHas('completedVehicleCount', 1)
            ->assertViewHas('completedRegistrationCount', 2)
            ->assertViewHas('pendingTransitCount', 1)
            ->assertViewHas('transmittedCount', 1)
            ->assertSee('Vehicles')->assertSee('Vehicles Uploaded')->assertSee('Completed Registration')->assertDontSee('Completed Vehicles')
            ->assertDontSee('Available Documents')->assertDontSee('id="dashboardCustomerReceivedTitle"', false);
        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'transmitted']))->assertOk()
            ->assertViewHas('unitStatus', 'transmitted')
            ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$completed->id]);
        $this->get(route('lto.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$completed->id]);
        $this->get(route('lto.index', ['transmittal_status' => 'pending_transit']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$registered->id]);
        $this->get(route('lto.index', ['unit_status' => 'registered']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$registered->id]);
        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'completed_registration']))->assertOk()
            ->assertViewHas('unitStatus', 'completed_registration')
            ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->sort()->values()->all() === collect([$registered, $completed])->pluck('id')->sort()->values()->all());
        foreach (['available_or', 'available_cr', 'available_plate', 'customer_received_or', 'customer_received_cr', 'customer_received_plate'] as $filter) {
            $this->get(route('lto.index', ['unit_status' => $filter]))->assertOk()->assertViewHas('unitStatus', '');
        }
    }

    private function record(array $attributes = [], string $type = 'cash', array $availability = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'Card customer', 'cs_no' => 'DOC-CARD-'.Str::uuid(),
            'status' => 'Registered', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true, 'outstanding_balance' => 0,
        ], $attributes));
        foreach (ImportedRegistrationDocument::TYPES as $document => $label) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $document, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                'original_name' => $document.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
            ]);
        }
        $transmittal = $this->transmitCustomerRecord($record);
        $transmittal->update(['type' => $type, 'vehicles' => [array_replace([
            'id' => $record->id, 'official_receipt' => true, 'has_physical_plate' => true,
        ], $availability)]]);

        return $record->unsetRelation('customerTransmittal');
    }
}
