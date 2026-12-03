<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Services\RfpRates;
use App\Services\ThirdPartyFeeSchedule;
use App\Services\VehicleFeeCatalog;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferReviewFeesCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RfpRates::flushCache();
        VehicleFeeCatalog::flushCache();
    }

    public function test_transfer_review_card_shows_in_house_and_third_party_fee_breakdowns_and_totals_for_destination_area(): void
    {
        $ncrStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $slSupervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'SOUTH LUZON', 'status' => 'active']);

        FeePayee::firstOrCreate(
            ['area' => 'SOUTH LUZON', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'REHISTRO PH'],
            ['sort_order' => 1]
        );
        FeePayee::firstOrCreate(
            ['area' => 'SOUTH LUZON', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'SOUTH LUZON EXPRESS'],
            ['sort_order' => 2]
        );

        $feeRef = ModelFeeReference::create([
            'brand' => 'HONDA',
            'model' => 'CITY 1.5 S CVT',
            'region' => 'SOUTH LUZON',
            'lto_fee' => 5817.18,
            'pnp_fee' => 225.00,
            'misc_fee' => 120.00,
            'pnp_sop' => 175.00,
            'lto_sop' => 625.00,
            'lto_convenience_fee' => 75.00,
            'convenience_fee' => 60.00,
            'service_fee' => 1399.00,
            'lto_payee' => 'YSMAEL GUERRERO',
            'third_party_payee' => 'REHISTRO PH',
            'has_row_pnp_misc_override' => true,
            'use_sop_model_fees' => true,
            'use_model_fees' => true,
            'is_custom_imported' => true,
        ]);

        ThirdPartyFeeSchedule::save($feeRef, 'REHISTRO PH', [
            'lto_fee' => 5850.00,
            'service_fee' => 1399.00,
            'convenience_fee' => 60.00,
        ]);
        ThirdPartyFeeSchedule::save($feeRef, 'SOUTH LUZON EXPRESS', [
            'lto_fee' => 5900.00,
            'service_fee' => 1550.00,
            'convenience_fee' => 85.00,
        ]);

        RfpRates::flushCache();
        VehicleFeeCatalog::flushCache();

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY 1.5 S CVT',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'cs_no' => 'TR-FEE-REVIEW-01',
            'customer' => 'FEE REVIEW CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $ncrStaff->id,
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'SOUTH LUZON',
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'from_area' => 'NCR',
            'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrStaff->id,
            'request_series_code' => 'Hon SL 12 001 26',
        ]);

        // Expected In-House total: 5817.18 + 225.00 + 120.00 + 175.00 + 625.00 + 75.00 = 7037.18
        // Expected 3rd-Party REHISTRO PH total: 5850.00 + 1399.00 + 60.00 = 7309.00
        // Expected 3rd-Party SOUTH LUZON EXPRESS total: 5900.00 + 1550.00 + 85.00 = 7535.00
        $peso = html_entity_decode('&#8369;');

        foreach ([
            route('transfers.show', $transfer),
            route('lto.show', [$record, 'section' => 'transfer', 'transfer_id' => $transfer->id]),
        ] as $url) {
            $response = $this->actingAs($slSupervisor)->get($url)->assertOk();
            $dom = new DOMDocument;
            @$dom->loadHTML($response->getContent());
            $xpath = new DOMXPath($dom);

            $reviewCard = $xpath->query('//section[contains(@class,"transfer-review-card")]')->item(0);
            $this->assertNotNull($reviewCard, "Expected transfer-review-card on {$url}");

            // Summary pills show both In-House and 3rd-Party totals
            $this->assertSame($peso.'7,037.18', trim($xpath->evaluate('string(.//*[@data-summary-total="in_house"])', $reviewCard)));
            $this->assertSame($peso.'7,309.00', trim($xpath->evaluate('string(.//*[@data-channel-summary="third_party" and @data-provider="REHISTRO PH"]//*[@data-summary-total="third_party"])', $reviewCard)));
            $this->assertSame($peso.'7,535.00', trim($xpath->evaluate('string(.//*[@data-channel-summary="third_party" and @data-provider="SOUTH LUZON EXPRESS"]//*[@data-summary-total="third_party"])', $reviewCard)));

            // In-House table shows all LTO fee columns including PNP(SOP), LTO(SOP), Convenience, and Total
            $inHouseTable = $xpath->query('.//table[@data-fee-channel="in_house"]', $reviewCard)->item(0);
            $this->assertNotNull($inHouseTable);
            $expectedInHouse = [
                'lto_fee' => '5,817.18',
                'pnp_fee' => '225.00',
                'misc_fee' => '120.00',
                'pnp_sop' => '175.00',
                'lto_sop' => '625.00',
                'convenience_fee' => '75.00',
                'total' => '7,037.18',
            ];
            foreach ($expectedInHouse as $field => $formatted) {
                $this->assertSame(
                    $peso.$formatted,
                    trim($xpath->evaluate('string(.//td[@data-fee-field="'.$field.'"])', $inHouseTable)),
                    "Mismatch for In-House field {$field}"
                );
            }
            $this->assertStringContainsString('YSMAEL GUERRERO', $inHouseTable->textContent);

            // 3rd-Party table shows every configured 3rd-party provider for South Luzon
            $tpTable = $xpath->query('.//table[@data-fee-channel="third_party"]', $reviewCard)->item(0);
            $this->assertNotNull($tpTable);
            $this->assertSame(2, $xpath->query('./tbody/tr', $tpTable)->length);

            $rehistroRow = $xpath->query('./tbody/tr[@data-tp-provider="REHISTRO PH"]', $tpTable)->item(0);
            $this->assertNotNull($rehistroRow);
            $this->assertSame($peso.'5,850.00', trim($xpath->evaluate('string(./td[@data-tp-field="lto_fee"])', $rehistroRow)));
            $this->assertSame($peso.'1,399.00', trim($xpath->evaluate('string(./td[@data-tp-field="service_fee"])', $rehistroRow)));
            $this->assertSame($peso.'60.00', trim($xpath->evaluate('string(./td[@data-tp-field="convenience_fee"])', $rehistroRow)));
            $this->assertSame($peso.'7,309.00', trim($xpath->evaluate('string(./td[@data-tp-field="total"])', $rehistroRow)));

            $expressRow = $xpath->query('./tbody/tr[@data-tp-provider="SOUTH LUZON EXPRESS"]', $tpTable)->item(0);
            $this->assertNotNull($expressRow);
            $this->assertSame($peso.'5,900.00', trim($xpath->evaluate('string(./td[@data-tp-field="lto_fee"])', $expressRow)));
            $this->assertSame($peso.'1,550.00', trim($xpath->evaluate('string(./td[@data-tp-field="service_fee"])', $expressRow)));
            $this->assertSame($peso.'85.00', trim($xpath->evaluate('string(./td[@data-tp-field="convenience_fee"])', $expressRow)));
            $this->assertSame($peso.'7,535.00', trim($xpath->evaluate('string(./td[@data-tp-field="total"])', $expressRow)));
        }
    }

    public function test_transfer_review_card_falls_back_to_destination_area_presets_when_no_destination_model_row_exists(): void
    {
        $ncrStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $slSupervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'SOUTH LUZON', 'status' => 'active']);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'cs_no' => 'TR-FEE-FALLBACK-01',
            'customer' => 'FALLBACK CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $ncrStaff->id,
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'SOUTH LUZON',
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'from_area' => 'NCR',
            'to_area' => 'SOUTH LUZON',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrStaff->id,
            'request_series_code' => 'Hon SL 12 002 26',
        ]);

        $summary = RfpRates::transferAreaFeeSummary('SOUTH LUZON', $record);
        $slRates = RfpRates::forArea('SOUTH LUZON');
        $peso = html_entity_decode('&#8369;');

        $this->assertSame((float) $slRates['pnp_sop'], $summary['in_house']['pnp_sop']);
        $this->assertSame((float) $slRates['lto_sop'], $summary['in_house']['lto_sop']);
        $this->assertGreaterThan(0, $summary['in_house']['lto_fee']);
        $this->assertNotEmpty($summary['third_party']);

        $response = $this->actingAs($slSupervisor)->get(route('transfers.show', $transfer))->assertOk();
        $response
            ->assertSee('In-House (LTO) Total')
            ->assertSee('3rd-Party Total')
            ->assertSee('PNP (SOP)')
            ->assertSee('LTO (SOP)')
            ->assertSee('Service Fee')
            ->assertSee('Convenience')
            ->assertSee('&#8369;'.number_format($summary['in_house']['total'], 2), false)
            ->assertSee('&#8369;'.number_format($summary['third_party'][0]['total'], 2), false);
    }
}
