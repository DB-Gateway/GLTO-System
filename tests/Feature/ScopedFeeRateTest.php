<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RegistrationDocumentText;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScopedFeeRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs($this->user(User::ROLE_LTO_ADMIN));
        ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 1000,
            'pnp_fee' => 999, 'misc_fee' => 999, 'service_fee' => 888, 'use_model_fees' => true,
        ]);
    }

    public function test_area_and_area_brand_presets_are_distinct_across_lto_and_third_party_channels_and_zero_is_valid(): void
    {
        $makati = $this->record('HONDA', 'HONDA MAKATI', 'NCR');
        $alabang = $this->record('HONDA', 'HONDA ALABANG', 'NCR');
        $mg = $this->record('MG', 'MG OTIS', 'NCR');
        $cebu = $this->record('HONDA', 'HONDA CEBU CITY', 'CEBU');

        $this->saveLto('NCR', 'area_brand', 'HONDA', 250.25, 40.50, 150.00, 75.00, 20.00, 'HONDA NCR LIAISON');
        $this->saveLto('NCR', 'area_brand', 'MG', 0, 12.34, 0, 0, 0);
        $this->saveThirdParty('NCR', 'area_brand', 'HONDA', 85.00, 1550.00, 65.00, 'REHISTRO PH EXPRESS');

        // Both branches in NCR for HONDA share the Area + Brand preset (no branch-specific divergence).
        $this->assertLtoRates('NCR', 'HONDA', 250.25, 40.50, 150.00, 75.00, 20.00);
        $this->assertLtoRates('NCR', 'MG', 0.0, 12.34, 0.0, 0.0, 0.0);
        $this->assertLtoRates('CEBU', 'HONDA', 200.00, 280.00, 220.00, 300.00, 60.00);

        $hondaPreset = RfpRates::presetFor('NCR', 'HONDA');
        $this->assertSame(0.0, (float) $hondaPreset['third_party_pnp_fee']);
        $this->assertSame(1550.0, (float) $hondaPreset['service_fee']);
        $this->assertSame(65.0, (float) $hondaPreset['convenience_fee']);
        $this->assertSame('HONDA NCR LIAISON', RfpRates::ltoPayeeFor('NCR', 'HONDA'));
        $this->assertSame('REHISTRO PH EXPRESS', RfpRates::thirdPartyPayeeFor('NCR', 'HONDA'));

        $this->assertSame('250.25', $makati->fresh()->pnp_fee);
        $this->assertSame('40.50', $makati->fresh()->misc_fee);
        $this->assertSame('250.25', $alabang->fresh()->pnp_fee);
        $this->assertSame('0.00', $mg->fresh()->pnp_fee);
        $this->assertSame('12.34', $mg->fresh()->misc_fee);
        $this->assertSame('999.00', $cebu->fresh()->pnp_fee);

        $cityRef = ModelFeeReference::where('model', 'CITY')->firstOrFail();
        $this->assertSame('250.25', $cityRef->pnp_fee);
        $this->assertSame('150.00', $cityRef->pnp_sop);
        $this->assertSame('75.00', $cityRef->lto_sop);
        $this->assertSame('20.00', $cityRef->lto_convenience_fee);
        $this->assertSame('0.00', $cityRef->third_party_pnp_fee);
        $this->assertSame('1550.00', $cityRef->service_fee);
        $this->assertSame('65.00', $cityRef->third_party_convenience_fee);

        $this->assertSame(2, ScopedFeeRate::count());
        $this->assertSame(auth()->id(), ScopedFeeRate::where('area', 'NCR')->where('brand', 'HONDA')->first()->updated_by);
    }

    public function test_area_only_replaces_every_brand_preset_in_that_area_for_selected_channel(): void
    {
        $this->saveLto('NCR', 'area_brand', 'HONDA', 10, 20, 30, 40, 5, 'HONDA LIAISON');
        $this->saveLto('NCR', 'area_brand', 'MG', 50, 60, 0, 0, 0);
        $this->saveLto('CEBU', 'area_brand', 'HONDA', 11, 22, 0, 0, 0);
        $this->saveThirdParty('NCR', 'area_brand', 'HONDA', 90, 1600, 70, 'REHISTRO PH EXPRESS');

        // Saving LTO Area-only resets LTO across all brands in NCR, while preserving 3rd-Party HONDA override in NCR and CEBU overrides.
        $this->saveLto('NCR', 'area', '', 75.75, 15.15, 100.00, 50.00, 10.00, 'NCR PRIMARY LIAISON');

        $this->assertLtoRates('NCR', 'HONDA', 75.75, 15.15, 100.00, 50.00, 10.00);
        $this->assertLtoRates('NCR', 'MG', 75.75, 15.15, 100.00, 50.00, 10.00);
        $this->assertLtoRates('CEBU', 'HONDA', 11.0, 22.0, 0.0, 0.0, 0.0);
        $this->assertSame('NCR PRIMARY LIAISON', RfpRates::ltoPayeeFor('NCR', 'HONDA'));

        // MG had no 3rd-Party override, so its redundant ScopedFeeRate row in NCR is cleaned up; HONDA still has its 3rd-Party override.
        $this->assertSame(1, ScopedFeeRate::where('area', 'NCR')->count());
        $this->assertSame(1600.0, (float) RfpRates::presetFor('NCR', 'HONDA')['service_fee']);
        $this->assertSame('REHISTRO PH EXPRESS', RfpRates::thirdPartyPayeeFor('NCR', 'HONDA'));

        // Now saving 3rd-Party Area-only resets 3rd-Party across all brands in NCR and cleans up the last ScopedFeeRate in NCR.
        $this->saveThirdParty('NCR', 'area', '', 0.0, 1399.00, 60.00, 'REHISTRO PH');
        $this->assertSame(0, ScopedFeeRate::where('area', 'NCR')->count());
        $this->assertSame(1399.0, (float) RfpRates::presetFor('NCR', 'HONDA')['service_fee']);
        $this->assertSame('REHISTRO PH', RfpRates::thirdPartyPayeeFor('NCR', 'HONDA'));
    }

    public function test_area_brand_rates_apply_to_lookup_vehicle_creation_and_rfp_preview_and_saved_snapshots(): void
    {
        $this->saveLto('NCR', 'area_brand', 'HONDA', 25.25, 10.50, 0, 0, 0);
        $this->actingAs($this->user(User::ROLE_LTO_STAFF));
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']))
            ->assertOk()->assertJson(['pnp_fee' => 25.25, 'misc_fee' => 10.50, 'total_fee' => 1035.75]);
        $token = $this->stageManualEntry();
        $this->post(route('lto.store'), [
            'bu' => 'H001', 'site' => 'H001-Vehicle', 'release_date' => '2026-11-13', 'model' => 'CITY', 'color' => 'WHITE',
            'cs_no' => 'SCOPEDCREATE', 'engine_no' => 'ENG00123', 'chassis_no' => 'CHAS00123',
            'financing_company' => 'N/A', 'customer' => 'SCOPED FEES', 'business_unit' => 'HONDA MAKATI',
            'outstanding_balance' => '0.00', 'transmittal_type' => 'Cash', 'document_token' => $token, 'entry_reviewed' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $unit = LtoRecord::sole();
        $this->assertSame('25.25', $unit->pnp_fee);
        $this->assertSame('10.50', $unit->misc_fee);
        $unrequestedUnit = $this->record('HONDA', 'HONDA MAKATI', 'NCR');
        $params = ['brand' => 'HONDA', 'region' => 'NCR', 'record_ids' => [$unit->id]];
        $html = $this->get(route('rfp.create', $params))->assertOk()->getContent();
        $ajax = $this->getJson(route('rfp.create', $params))->assertOk();
        foreach ([$html, $ajax->json('units_html')] as $page) {
            $xpath = $this->xpath($page);
            $this->assertSame(25.25, (float) $xpath->evaluate('string(//input[@class="unit-checkbox"]/@data-pnp)'));
            $this->assertSame(10.50, (float) $xpath->evaluate('string(//input[@class="unit-checkbox"]/@data-misc)'));
            $this->assertSame(1035.75, (float) $xpath->evaluate('string(//input[@class="unit-checkbox"]/@data-amount)'));
        }
        $this->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::liaisonPayees()[0], 'record_ids' => [$unit->id],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame('1035.75', $rfp->total_amount);
        $this->assertSame(25.25, (float) $rfp->items()->sole()->unit_snapshot['pnp_fee']);
        $this->actingAs($this->user(User::ROLE_LTO_ADMIN));
        $this->saveLto('NCR', 'area_brand', 'HONDA', 99, 88, 0, 0, 0);
        $this->assertSame('1035.75', $rfp->fresh()->total_amount);
        $this->assertSame(25.25, (float) $rfp->items()->sole()->unit_snapshot['pnp_fee']);
        // Vehicle with ongoing registration RFP preserves its previous snapshot rate
        $this->assertSame('25.25', $unit->fresh()->pnp_fee);
        // Vehicle without ongoing registration RFP receives the updated preset rate
        $this->assertSame('99.00', $unrequestedUnit->fresh()->pnp_fee);
    }

    public function test_admin_filters_replace_the_preset_card_and_model_table_keeps_channel_rendering(): void
    {
        $this->saveLto('NCR', 'area_brand', 'HONDA', 25.25, 10.50, 150.00, 75.00, 15.00, 'AUGUSTO CEASAR CRUZ');
        $this->saveThirdParty('NCR', 'area_brand', 'HONDA', 45.00, 1499.00, 65.00, 'REHISTRO PH');

        $ltoHtml = $this->get(route('fees.index', [
            'brand' => 'HONDA', 'search' => 'CITY', 'region' => 'NCR',
            'rate_channel' => 'lto', 'rate_scope' => 'area_brand', 'rate_brand' => 'HONDA',
        ]))->assertOk()->getContent();
        $xpath = $this->xpath($ltoHtml);

        $this->assertSame(0, $xpath->query('//div[contains(@class,"area-fee-card") and contains(@class,"area-fee-card-horizontal")]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="feeModel"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="feePayee"]')->length);

        $row = '//tr[@data-preset-row and @data-fee-model="CITY"]';
        // Payee column is hidden on LTO tab
        $this->assertSame(1, $xpath->query('//th[@data-col-channel="third_party" and text()="Payee" and @hidden]')->length);
        $this->assertSame(1, $xpath->query($row.'/td[@data-preset-payee and @hidden]')->length);
        $this->assertSame('₱25.25', trim($xpath->evaluate('string('.$row.'/td[@data-preset-pnp])')));
        $this->assertSame('₱10.50', trim($xpath->evaluate('string('.$row.'/td[@data-preset-misc])')));
        $this->assertSame('₱150.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-pnp-sop])')));
        $this->assertSame('₱75.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-lto-sop])')));
        $this->assertSame('₱15.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-lto-conv])')));
        $this->assertSame('₱1,275.75', trim($xpath->evaluate('string('.$row.'//strong[@data-preset-total])')));

        // Switch to 3rd-Party channel via query parameter
        $tpHtml = $this->get(route('fees.index', [
            'brand' => 'HONDA', 'search' => 'CITY', 'region' => 'NCR',
            'rate_channel' => 'third_party', 'rate_scope' => 'area_brand', 'rate_brand' => 'HONDA',
        ]))->assertOk()->getContent();
        $tpXpath = $this->xpath($tpHtml);

        $this->assertSame(0, $tpXpath->query('//div[contains(@class,"area-fee-card") and contains(@class,"area-fee-card-horizontal")]')->length);

        // Payee column is visible on 3rd-Party tab and NO PNP column is rendered for 3rd-Party
        $this->assertSame(0, $tpXpath->query('//th[@data-col-channel="third_party" and @hidden]')->length);
        $this->assertSame(0, $tpXpath->query($row.'/td[@data-preset-payee and @hidden]')->length);
        $this->assertSame(0, $tpXpath->query($row.'/td[@data-preset-tp-pnp]')->length);
        $this->assertSame('REHISTRO PH', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-payee])')));
        $this->assertSame('₱1,499.00', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-tp-service])')));
        $this->assertSame('₱65.00', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-tp-conv])')));
        $this->assertSame('₱2,564.00', trim($tpXpath->evaluate('string('.$row.'//strong[@data-preset-total])')));
    }

    public function test_scope_area_and_brand_aliases_are_normalized(): void
    {
        $this->saveLto('NCR', 'area_brand', 'honda', 1.25, 2.50, 0, 0, 0);
        $this->assertDatabaseHas('scoped_fee_rates', ['area' => 'NCR', 'brand' => 'HONDA', 'branch' => '']);
        $this->assertLtoRates('NCR', 'honda', 1.25, 2.50, 0, 0, 0);
        $this->saveLto('CEB', 'area_brand', 'HONDA', 3.25, 4.50, 0, 0, 0);
        $this->assertLtoRates('CEBU', 'HONDA', 3.25, 4.50, 0, 0, 0);
    }

    #[DataProvider('invalidTargets')]
    public function test_invalid_scope_branch_or_cross_channel_fields_do_not_change_rates(array $changes, string $field): void
    {
        $this->patch(route('fees.area.update', 'NCR'), array_replace([
            'channel' => 'lto', 'scope' => 'area_brand', 'brand' => 'HONDA', 'pnp_fee' => 1, 'misc_fee' => 2,
        ], $changes))->assertSessionHasErrors($field);
        $this->assertDatabaseEmpty('scoped_fee_rates');
        $this->assertLtoRates('NCR', 'HONDA', 200, 150, 150, 450, 60);
    }

    public static function invalidTargets(): array
    {
        return [
            'unknown scope' => [['scope' => 'unknown'], 'scope'],
            'removed brand-only scope' => [['scope' => 'brand'], 'scope'],
            'missing brand on area_brand' => [['brand' => null], 'brand'],
            'invalid brand' => [['brand' => 'INVALID'], 'brand'],
            'branch prohibited even when valid branch name' => [['branch' => 'HONDA MAKATI'], 'branch'],
            'unknown branch prohibited' => [['branch' => 'UNKNOWN'], 'branch'],
            'service_fee prohibited on LTO channel' => [['service_fee' => 1399], 'service_fee'],
            'pnp_fee prohibited on 3rd-Party channel' => [[
                'channel' => 'third_party',
                'third_party_pnp_fee' => 0,
                'service_fee' => 1399,
                'convenience_fee' => 60,
                'pnp_fee' => 100,
            ], 'pnp_fee'],
        ];
    }

    public function test_dealers_cannot_view_or_edit_area_or_brand_presets(): void
    {
        $this->saveLto('NCR', 'area_brand', 'HONDA', 10, 20, 0, 0, 0);
        $this->actingAs($this->user(User::ROLE_DEALERS));
        $this->patch(route('fees.area.update', 'NCR'), ['channel' => 'lto', 'scope' => 'area_brand', 'brand' => 'HONDA', 'pnp_fee' => 1, 'misc_fee' => 2])->assertForbidden();
        $this->patch(route('fees.area.update', 'CEBU'), ['channel' => 'lto', 'scope' => 'area_brand', 'brand' => 'HONDA', 'pnp_fee' => 1, 'misc_fee' => 2])->assertForbidden();
        $this->assertLtoRates('NCR', 'HONDA', 10, 20, 0, 0, 0);
        $this->assertLtoRates('CEBU', 'HONDA', 200, 280, 220, 300, 60);
        $this->get(route('fees.index'))->assertForbidden();
    }

    private function saveLto(
        string $area,
        string $scope,
        string $brand,
        float $pnp,
        float $misc,
        float $pnpSop = 0.0,
        float $ltoSop = 0.0,
        float $ltoConv = 0.0,
        ?string $payee = null
    ): void {
        $payload = [
            'area' => $area,
            'channel' => 'lto',
            'scope' => $scope,
            'brand' => $brand,
            'pnp_fee' => $pnp,
            'misc_fee' => $misc,
            'pnp_sop' => $pnpSop,
            'lto_sop' => $ltoSop,
            'lto_convenience_fee' => $ltoConv,
        ];
        if ($payee !== null) {
            $payload['lto_payee'] = $payee;
        }

        $this->patch(route('fees.area.update', $area), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    private function saveThirdParty(
        string $area,
        string $scope,
        string $brand,
        float $tpPnp,
        float $serviceFee,
        float $convenienceFee,
        ?string $payee = null
    ): void {
        $payload = [
            'area' => $area,
            'channel' => 'third_party',
            'scope' => $scope,
            'brand' => $brand,
            'third_party_pnp_fee' => $tpPnp,
            'service_fee' => $serviceFee,
            'convenience_fee' => $convenienceFee,
        ];
        if ($payee !== null) {
            $payload['third_party_payee'] = $payee;
        }

        $this->patch(route('fees.area.update', $area), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    private function assertLtoRates(string $area, string $brand, float $pnp, float $misc, float $pnpSop, float $ltoSop, float $ltoConv): void
    {
        $rate = RfpRates::presetFor($area, $brand);
        $this->assertSame($pnp, (float) $rate['pnp_fee']);
        $this->assertSame($misc, (float) $rate['misc_fee']);
        $this->assertSame($pnpSop, (float) ($rate['pnp_sop'] ?? 0));
        $this->assertSame($ltoSop, (float) ($rate['lto_sop'] ?? 0));
        $this->assertSame($ltoConv, (float) ($rate['lto_convenience_fee'] ?? 0));
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
    }

    private function record(string $brand, string $branch, string $area): LtoRecord
    {
        return LtoRecord::create([
            'brand' => $brand, 'branch' => $branch, 'region' => $area, 'model' => $brand === 'HONDA' ? 'CITY' : 'MG5',
            'customer' => 'Scoped fee customer', 'cs_no' => Str::uuid(), 'status' => 'Encoded', 'pnp_fee' => 999, 'misc_fee' => 999,
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function stageManualEntry(): string
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()->andReturn(
            "OFFICIAL RECEIPT\nRECEIVED FROM: SCOPED FEES\nMV FILE NO.: SCOPEDMV\n",
            "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: SCOPED FEES\nMV FILE NO.: SCOPEDMV\n",
        );

        return $this->postJson(route('lto.manual-document.extract'), [
            'official_receipt' => UploadedFile::fake()->createWithContent('SCOPED FEES OR.pdf', '%PDF-1.4'),
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('SCOPED FEES CR.pdf', '%PDF-1.4'),
        ])->assertOk()->assertJsonPath('matched', true)->json('token');
    }
}
