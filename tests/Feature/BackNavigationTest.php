<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehicle_and_request_pages_share_back_and_cancel_navigation(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);
        $record = $this->record($staff);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'BACK-NAVIGATION', 'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing',
            'requested_by' => $staff->id, 'total_amount' => 5000,
        ]);

        foreach ([
            [route('lto.create'), 2],
            [route('lto.edit', $record), 2],
            [route('lto.show', $record), 1],
            [route('rfp.create', ['record_ids' => [$record->id]]), 2],
            [route('rfp.import'), 1],
        ] as [$url, $count]) {
            $response = $this->get($url)->assertOk();
            $xpath = $this->xpath($response->getContent());
            $this->assertSame($count, $xpath->query('//main//a[@data-back-link]')->length, $url);
            $this->assertSame(1, $xpath->query('//script[contains(@src,"/js/back-navigation.js") and @defer and @data-request-method="GET" and @data-app-root]')->length);
            $this->assertSame('← Back', trim($xpath->evaluate('string((//main//a[@data-back-link])[1])')));
        }
    }

    public function test_registration_and_short_payment_details_always_link_directly_to_the_table(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);

        foreach (['LTO Registration Fees', 'LTO Fees - Short Payment'] as $index => $type) {
            $rfp = PaymentRequest::create([
                'rfp_number' => 'TABLE-BACK-'.$index, 'request_type' => $type,
                'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing',
                'requested_by' => $staff->id, 'total_amount' => 5000,
            ]);

            foreach ([null, route('transfers.index')] as $completedTable) {
                $this->withSession(['back_navigation_table' => $completedTable]);
                $response = $this->from(route('rfp.create', ['type' => $type, 'draft' => 'submitted-preview']))
                    ->get(route('rfp.show', $rfp))->assertOk();
                $links = $this->xpath($response->getContent())->query('//main//a[@data-rfp-table-back]');

                $this->assertCount(1, $links);
                $this->assertSame(route('lto.index'), $links->item(0)->getAttribute('href'));
                $this->assertSame('← Back', trim($links->item(0)->textContent));
                $this->assertFalse($links->item(0)->hasAttribute('data-back-link'));
                $this->assertFalse($links->item(0)->hasAttribute('data-back-return'));
            }
        }
    }

    public function test_selected_rfp_vehicle_edit_keeps_its_explicit_resume_destination(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);
        $record = $this->record($staff);
        $params = ['compose_type' => 'registration', 'record_ids' => [$record->id], 'composer_resume' => 'back-navigation-test'];
        $url = route('lto.index', $params);

        $response = $this->get(route('lto.edit', ['record' => $record->id, ...$params]))->assertOk();
        $links = $this->xpath($response->getContent())->query('//a[@data-back-link]');

        $this->assertCount(2, $links);
        foreach ($links as $link) {
            $this->assertSame($url, $link->getAttribute('href'));
            $this->assertSame($url, $link->getAttribute('data-back-return'));
        }
    }

    public function test_admin_cancel_uses_shared_navigation_with_a_dashboard_fallback(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $response = $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))->assertOk();
        $links = $this->xpath($response->getContent())->query('//a[@data-back-link]');

        $this->assertCount(1, $links);
        $this->assertSame(route('dashboard'), $links->item(0)->getAttribute('href'));
        $this->assertSame('Cancel', trim($links->item(0)->textContent));
    }

    private function record(User $staff): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'BACK-NAVIGATION', 'customer' => 'Navigation Customer',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $staff->id,
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
