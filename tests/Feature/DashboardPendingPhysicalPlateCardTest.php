<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DashboardPendingPhysicalPlateCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_documents_card_includes_the_pending_physical_plate_filter(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'status' => 'active',
        ]);

        // 1. Closed vehicle with no physical plate is included in the
        // registration-documents dashboard filter.
        $pendingVehicle = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'PENDING CUSTOMER',
            'cs_no' => 'PENDING-PLATE-1',
            'status' => 'Closed',
            'has_physical_plate' => false,
        ]);

        // 2. Closed vehicle with physical plate already available.
        $withPlateVehicle = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'WITH PLATE CUSTOMER',
            'cs_no' => 'WITH-PLATE-1',
            'status' => 'Closed',
            'has_physical_plate' => true,
        ]);

        // 3. Encoded vehicle (not completed registration) with no physical plate.
        $encodedVehicle = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'ENCODED CUSTOMER',
            'cs_no' => 'ENCODED-1',
            'status' => 'Encoded',
            'has_physical_plate' => false,
        ]);

        // Verify dashboard
        $dashboardResponse = $this->actingAs($supervisor)->get(route('dashboard'))->assertOk();
        $dashboardResponse->assertViewHas('pendingPhysicalPlateCount', 1);

        $xpath = $this->xpath($dashboardResponse);
        $ongoingCard = '//section[@aria-labelledby="dashboardOngoingRegistrationTitle"]';
        $statusLinks = $xpath->query($ongoingCard.'//a[contains(@class,"dashboard-ongoing-status")]');
        $this->assertSame('Registration Documents', trim($xpath->evaluate('string('.$ongoingCard.'//div[contains(@class,"dashboard-ongoing-heading")])')));
        $this->assertSame(3, $statusLinks->length);
        $this->assertSame([
            'In progress OR(LTO)',
            'Pending CR',
            'Pending Physical Plate',
        ], array_map(
            fn ($link) => trim($xpath->evaluate('string(.//span[contains(@class,"dashboard-ongoing-status-label")])', $link)),
            iterator_to_array($statusLinks)
        ));
        $pendingPlateLink = $xpath->query($ongoingCard.'//a[contains(@class,"dashboard-ongoing-status") and .//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Pending Physical Plate"]]')->item(0);
        $this->assertNotNull($pendingPlateLink);
        $this->assertSame(route('lto.index', ['scope' => 'units', 'unit_status' => 'no_physical_plate']), $pendingPlateLink->getAttribute('href'));

        $tableResponse = $this->get($pendingPlateLink->getAttribute('href'))->assertOk();
        $tableResponse->assertViewHas('unitStatus', 'no_physical_plate');
        $tableResponse->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->cs_no === 'PENDING-PLATE-1');
    }

    public function test_updating_physical_plate_removes_vehicle_from_pending_filter_and_decrements_dashboard_count(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'PLATE TEST',
            'cs_no' => 'PLATE-TOGGLE-1',
            'status' => 'Closed',
            'has_physical_plate' => false,
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff);

        // Before update: 1 pending
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingPhysicalPlateCount', 1);
        $this->get(route('lto.index', ['unit_status' => 'no_physical_plate']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);

        // Toggle physical plate to true
        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true,
            'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_physical_plate', true)->assertJsonStructure(['display_status', 'request_statuses']);

        // After update: 0 pending
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingPhysicalPlateCount', 0);
        $this->get(route('lto.index', ['unit_status' => 'no_physical_plate']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
    }

    public function test_accepts_typo_alias_in_query_parameter(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'ALIAS CUSTOMER',
            'cs_no' => 'ALIAS-1',
            'status' => 'Closed',
            'has_physical_plate' => false,
        ]);

        $response = $this->actingAs($user)->get(route('lto.index', ['unit_status' => 'no_phyisical_plate']))->assertOk();
        $response->assertViewHas('rows', fn ($rows) => $rows->total() === 1);

        $xpath = $this->xpath($response);
        $this->assertSame('no_phyisical_plate', $xpath->evaluate('string(//form[@data-processing-filters]/input[@type="hidden" and @name="unit_status"]/@value)'));
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
