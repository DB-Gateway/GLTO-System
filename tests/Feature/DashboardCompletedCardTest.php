<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardCompletedCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_completed_card_matches_the_lto_completed_vehicle_filter(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        foreach (['Registered', 'Encoded'] as $status) {
            $record = LtoRecord::create([
                'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
                'model' => 'CITY', 'customer' => 'Customer', 'cs_no' => 'CARD-'.$status,
                'status' => $status,
                'has_physical_plate' => $status === 'Registered',
                'imported_closed_at' => $status === 'Registered' ? now() : null,
            ]);
            if ($status === 'Registered') {
                foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                    $record->importedRegistrationDocuments()->create([
                        'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                        'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100,
                    ]);
                }
            }
        }

        $dashboard = $this->actingAs($user)->get(route('dashboard'));
        $dashboard->assertOk()->assertViewHas('closedUnitCount', 1);
        $dom = new \DOMDocument;
        @$dom->loadHTML($dashboard->getContent());
        $xpath = new \DOMXPath($dom);
        $cards = $xpath->query('//section[@aria-labelledby="dashboardRequestPaymentTitle"]//a[.//span[contains(@class,"dashboard-ongoing-status-label") and normalize-space(.)="Completed Registration"]]');
        $this->assertCount(1, $cards);
        $this->assertSame('1', trim($xpath->evaluate('string(.//span[contains(@class,"dashboard-ongoing-status-count")])', $cards->item(0))));
        $this->assertSame(0, $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//div[contains(@class,"stat-label") and normalize-space(.)="Payment Requests"]')->length);
        $this->get($cards->item(0)->getAttribute('href'))->assertOk()
            ->assertViewHas('unitStatus', 'registered')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->cs_no === 'CARD-Registered');
    }
}
