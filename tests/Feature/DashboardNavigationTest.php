<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_vehicle_links_show_the_clicked_label_in_the_lto_filter_summary(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'region' => User::CNC_LUZON]);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'region' => 'NCR', 'branch' => 'Gateway NCR']);
        $eligible = LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => 'CITY',
            'customer' => 'Eligible Customer', 'cs_no' => 'DASHBOARD-FOR-RFP',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $staff->id,
        ]);
        LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => 'CITY',
            'customer' => 'Registered Customer', 'cs_no' => 'DASHBOARD-REGISTERED',
            'status' => 'Registered', 'created_by' => $staff->id,
        ]);

        $xpath = static function (string $html): DOMXPath {
            $document = new DOMDocument;
            @$document->loadHTML($html);

            return new DOMXPath($document);
        };
        $ltoPath = parse_url(route('lto.index'), PHP_URL_PATH);
        foreach ([$staff, $cnc, $dealer] as $user) {
            $dashboard = $xpath($this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent());
            $links = $dashboard->query('//a[@class="dashboard-status-card-primary-link" or @class="dashboard-ongoing-status"]');
            $this->assertGreaterThan(0, $links->length);

            foreach ($links as $link) {
                $href = $link->getAttribute('href');
                if (parse_url($href, PHP_URL_PATH) !== $ltoPath) {
                    continue;
                }

                $isOverview = $link->getAttribute('class') === 'dashboard-status-card-primary-link';
                $label = $dashboard->evaluate($isOverview
                    ? 'normalize-space(../div[@class="dashboard-ongoing-heading"])'
                    : 'normalize-space(span[@class="dashboard-ongoing-status-label"])', $link);
                $response = $this->get($href)->assertOk();
                $table = $xpath($response->getContent());
                $this->assertSame($label, $table->evaluate('string(//div[contains(@class,"unified-filter-summary")]/span/strong)'), $href);

                if ($label === 'For RFP Registration') {
                    $response->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->is($eligible));
                }
                if ($isOverview) {
                    parse_str(parse_url($href, PHP_URL_QUERY), $parameters);
                    $this->assertSame('units', $table->evaluate('string(//form[@data-processing-filters]/input[@name="scope"]/@value)'));
                    $this->assertSame($parameters['dashboard_card'], $table->evaluate('string(//form[@data-processing-filters]/input[@name="dashboard_card"]/@value)'));
                }
            }
        }
    }

    public function test_lto_staff_and_supervisors_open_closed_and_ongoing_dashboard_rows_in_the_rfp_view(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $closedUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY',
            'customer' => 'Closed Customer',
            'cs_no' => 'CS-CLOSED-1001',
            'status' => 'Closed',
            'has_physical_plate' => true,
            'imported_closed_at' => now(),
            'created_by' => $staff->id,
        ]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $closedUnit->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => 'registration_documents',
                'path' => $type.'.pdf',
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 100,
            ]);
        }

        $ongoingUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CIVIC',
            'customer' => 'Ongoing Customer',
            'cs_no' => 'CS-ONGOING-1002',
            'status' => 'Funds Requested',
            'created_by' => $staff->id,
        ]);
        $forRequestUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'BR-V',
            'customer' => 'For Request Customer',
            'cs_no' => 'CS-REQUEST-1003',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $createRequest = function (string $number, string $status) use ($staff): PaymentRequest {
            return PaymentRequest::create([
                'rfp_number' => $number,
                'request_series_code' => $number,
                'request_type' => 'LTO Registration Fees',
                'brand' => 'HONDA',
                'from_region' => 'NCR',
                'payment_mode' => 'Check',
                'check_pay_to' => RfpRates::forArea('NCR')['payee'],
                'requested_date' => '2026-10-19',
                'total_amount' => 6870.00,
                'amount_in_words' => 'SIX THOUSAND EIGHT HUNDRED SEVENTY PESOS ONLY',
                'purpose' => 'Registration fees for unit',
                'status' => $status,
                'requested_by' => $staff->id,
            ]);
        };

        $closedRequest = $createRequest('RFP-CLOSED-1001', 'Closed');
        $ongoingRequest = $createRequest('RFP-ONGOING-1002', 'Processing');
        foreach ([[$closedRequest, $closedUnit], [$ongoingRequest, $ongoingUnit]] as [$request, $unit]) {
            PaymentRequestItem::create([
                'payment_request_id' => $request->id,
                'lto_record_id' => $unit->id,
                'amount' => 6870.00,
                'item_description' => $unit->model,
            ]);
        }

        foreach ([$staff, $supervisor] as $user) {
            $content = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

            $this->assertStringContainsString('data-row-href="'.route('rfp.show', $closedRequest).'"', $content);
            $this->assertStringContainsString('data-row-href="'.route('rfp.show', $ongoingRequest).'"', $content);
            $this->assertStringContainsString('data-row-href="'.route('lto.show', $forRequestUnit).'"', $content);
        }
    }

    public function test_lto_supervisor_dashboard_navigates_to_lto_view_for_encoded_unit_and_rfp_view_for_funds_req_unit(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
        ]);

        $encodedUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Encoded Customer',
            'cs_no' => 'CS-ENC-1001',
            'status' => 'Encoded',
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $fundsReqUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CR-V 2.0 V',
            'customer' => 'Funds Req Customer',
            'cs_no' => 'CS-FR-2002',
            'status' => 'Funds Requested',
            'lto_fee' => 6000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-0999',
            'request_series_code' => 'Hon NCR 10 999 26',
            'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_date' => '2026-10-19',
            'total_amount' => 6870.00,
            'amount_in_words' => 'SIX THOUSAND EIGHT HUNDRED SEVENTY PESOS ONLY',
            'purpose' => 'Registration fees for unit',
            'status' => 'For Approval',
            'requested_by' => $supervisor->id,
        ]);

        PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $fundsReqUnit->id,
            'amount' => 6870.00,
            'item_description' => 'CR-V 2.0 V',
        ]);

        $fundsReqUnitShort = LtoRecord::create([
            'brand' => 'NISSAN',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'NAVARA 2.5',
            'customer' => 'Funds Req Short Customer',
            'cs_no' => 'CS-FR-3003',
            'status' => 'FUNDS REQ',
            'lto_fee' => 6500,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $rfp2 = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-1000',
            'request_series_code' => 'Nis NCR 10 001 26',
            'request_type' => 'LTO Registration Fees',
            'brand' => 'NISSAN',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_date' => '2026-10-19',
            'total_amount' => 7370.00,
            'amount_in_words' => 'SEVEN THOUSAND THREE HUNDRED SEVENTY PESOS ONLY',
            'purpose' => 'Registration fees for nissan unit',
            'status' => 'For Approval',
            'requested_by' => $supervisor->id,
        ]);

        PaymentRequestItem::create([
            'payment_request_id' => $rfp2->id,
            'lto_record_id' => $fundsReqUnitShort->id,
            'amount' => 7370.00,
            'item_description' => 'NAVARA 2.5',
        ]);

        $unlinkedFundsReqUnit = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'XPANDER 1.5 GLX',
            'customer' => 'Unlinked FR Customer',
            'cs_no' => 'CS-FR-4004',
            'status' => 'Funds Requested',
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $response = $this->actingAs($supervisor)->get(route('dashboard'));

        $response->assertOk();

        $content = $response->getContent();

        // 1. Encoded unit must navigate to LTO view (route('lto.show', $encodedUnit))
        $encodedLtoShowUrl = route('lto.show', $encodedUnit);
        $this->assertStringContainsString('data-row-href="'.$encodedLtoShowUrl.'"', $content);
        $this->assertStringContainsString('href="'.$encodedLtoShowUrl.'" class="btn btn-secondary btn-sm">View</a>', $content);

        // 2. Funds Requested unit must navigate to RFP view (route('rfp.show', $rfp))
        $rfpShowUrl = route('rfp.show', $rfp);
        $this->assertStringContainsString('data-row-href="'.$rfpShowUrl.'"', $content);
        $this->assertStringContainsString('href="'.$rfpShowUrl.'" class="btn btn-secondary btn-sm">View</a>', $content);

        // 3. FUNDS REQ unit must navigate to RFP view (route('rfp.show', $rfp2))
        $rfp2ShowUrl = route('rfp.show', $rfp2);
        $this->assertStringContainsString('data-row-href="'.$rfp2ShowUrl.'"', $content);
        $this->assertStringContainsString('href="'.$rfp2ShowUrl.'" class="btn btn-secondary btn-sm">View</a>', $content);

        // 4. Funds requested unit without an RFP falls back to RFP processing index
        $unlinkedUrl = route('lto.index', ['search' => $unlinkedFundsReqUnit->cs_no]);
        $this->assertStringContainsString('data-row-href="'.e($unlinkedUrl).'"', $content);
        $this->assertStringContainsString('href="'.e($unlinkedUrl).'" class="btn btn-secondary btn-sm">View</a>', $content);

        // 5. Removed Assigned Plate and Plate Ending columns
        $this->assertStringNotContainsString('<th>Plate Ending</th>', $content);
        $this->assertStringNotContainsString('<th>Assigned Plate</th>', $content);
    }

    public function test_dashboard_status_badges_match_lto_and_rfp_colors_including_for_short_payment(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $shortPaymentUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'SP Customer',
            'cs_no' => 'CS-SP-9001',
            'status' => 'For Short Payment',
            'created_by' => $staff->id,
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $forRequestUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'BR-V 1.5 S',
            'customer' => 'FR Customer',
            'cs_no' => 'CS-REQ-9002',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $dashboard = $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertSee('<span class="dashboard-ongoing-status-label">For RFP Registration</span>', false)
            ->assertSee('<span class="dashboard-ongoing-status-label">For RFP Short Payment</span>', false);
        $lto = $this->get(route('lto.index'))->assertOk();
        $rfp = $this->followingRedirects()->get(route('rfp.index', ['tab' => 'processing']))->assertOk();

        foreach ([$dashboard, $lto, $rfp] as $response) {
            $this->assertMatchesRegularExpression('/<span class="badge status-card-tone-badge tone-amber"[^>]*>For RFP Short Payment<\/span>/', $response->getContent());
            $this->assertMatchesRegularExpression('/<span class="badge status-card-tone-badge tone-teal"[^>]*>For RFP Registration<\/span>/', $response->getContent());
        }
    }

    public function test_regional_user_dashboard_is_synced_with_lto_and_rfp_table_scoping(): void
    {
        $cebuStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'CEBU',
        ]);

        $cebuUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'CEBU',
            'branch' => 'Gateway Cebu',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Cebu Customer',
            'cs_no' => 'CS-CEB-1001',
            'status' => 'Encoded',
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        $ncrUnit = LtoRecord::create([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'NCR Customer',
            'cs_no' => 'CS-NCR-2002',
            'status' => 'Encoded',
            'lto_fee' => 5000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
        ]);

        // Dashboard must only show Cebu unit for Cebu Staff
        $dashboardResponse = $this->actingAs($cebuStaff)->get(route('dashboard'))->assertOk();
        $dashboardHtml = $dashboardResponse->getContent();
        $this->assertStringContainsString('CS-CEB-1001', $dashboardHtml);
        $this->assertStringNotContainsString('CS-NCR-2002', $dashboardHtml);

        // LTO table must only show Cebu unit
        $ltoResponse = $this->actingAs($cebuStaff)->get(route('lto.index'))->assertOk();
        $ltoHtml = $ltoResponse->getContent();
        $this->assertStringContainsString('CS-CEB-1001', $ltoHtml);
        $this->assertStringNotContainsString('CS-NCR-2002', $ltoHtml);

        // RFP table must only show Cebu unit
        $rfpResponse = $this->actingAs($cebuStaff)->followingRedirects()->get(route('rfp.index', ['tab' => 'processing']))->assertOk();
        $rfpHtml = $rfpResponse->getContent();
        $this->assertStringContainsString('CS-CEB-1001', $rfpHtml);
        $this->assertStringNotContainsString('CS-NCR-2002', $rfpHtml);
    }
}
