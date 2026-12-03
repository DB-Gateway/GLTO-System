<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RfpConvenienceFeeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('channels')]
    public function test_saved_rfp_charges_per_vehicle_convenience_for_both_liaison_and_rehistro(string $payee, int $units, float $presetConvenience, ?string $submittedConvenience, float $expectedConvenience): void
    {
        $staff = $this->staff();
        AreaFeeRate::where('area', 'NCR')->update(['pnp_sop' => 0, 'lto_sop' => 0, 'lto_convenience_fee' => $presetConvenience, 'convenience_fee' => $presetConvenience]);
        $preset = $this->preset($presetConvenience);
        $records = collect(range(1, $units))->map(fn ($number) => $this->record('CHANNEL-'.$number, $staff));
        $isRehistro = strcasecmp($payee, 'REHISTRO PH') === 0;
        $payload = [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => $payee,
            'record_ids' => $records->pluck('id')->all(),
            'total_amount' => 1,
        ];
        if ($isRehistro) {
            $payload['service_fee'] = '1399.00';
        }
        if ($submittedConvenience !== null) {
            $payload['convenience_fee'] = $submittedConvenience;
        }
        $this->actingAs($staff)->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $perUnit = ($isRehistro ? (5817 + 1399) : (5817 + 200 + 150)) + $expectedConvenience;
        $this->assertSame(number_format($perUnit * $units, 2, '.', ''), $rfp->total_amount);
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame($expectedConvenience, (float) $rfp->rate_snapshot['convenience_fee']);
        $this->assertSame($isRehistro ? 1399.0 : 0.0, (float) $rfp->rate_snapshot['service_fee']);
        foreach ($rfp->items as $item) {
            $this->assertSame(number_format($perUnit, 2, '.', ''), $item->amount);
            $this->assertStringContainsString('Convenience '.number_format($expectedConvenience, 2), $item->item_description);
        }
        foreach ($records as $record) {
            $this->assertSame(number_format($expectedConvenience, 2, '.', ''), $record->fresh()->convenience_fee);
            $this->assertSame(number_format($perUnit, 2, '.', ''), $record->fresh()->total_fee);
        }
        $this->assertSame(number_format($presetConvenience, 2, '.', ''), $preset->fresh()->convenience_fee);
    }

    public static function channels(): array
    {
        return [
            'Gateway Liason single unit' => ['AUGUSTO CEASAR CRUZ', 1, 60.0, '99999', 60.0],
            'Rehistro PH single unit' => ['REHISTRO PH', 1, 60.0, '60.00', 60.0],
            'multiple Gateway vehicles' => ['AUGUSTO CEASAR CRUZ', 2, 60.0, '99999', 60.0],
            'multiple Rehistro vehicles' => ['REHISTRO PH', 2, 60.0, '85.50', 85.50],
            'edited Gateway preset' => ['AUGUSTO CEASAR CRUZ', 1, 73.45, null, 73.45],
            'Rehistro preset default' => ['REHISTRO PH', 1, 73.45, null, 73.45],
            'zero convenience remains zero' => ['REHISTRO PH', 1, 0.0, '0.00', 0.0],
        ];
    }

    #[DataProvider('previewChannels')]
    public function test_html_and_ajax_rows_expose_per_vehicle_convenience_for_both_channels(string $payee, float $expectedConvenience, float $expectedTotal): void
    {
        $staff = $this->staff();
        AreaFeeRate::where('area', 'NCR')->update(['pnp_sop' => 0, 'lto_sop' => 0, 'lto_convenience_fee' => 60, 'convenience_fee' => 60]);
        $this->preset();
        $record = $this->record('PREVIEW-CHANNEL', $staff);
        $parameters = ['brand' => 'HONDA', 'region' => 'NCR', 'record_ids' => [$record->id], 'check_pay_to' => $payee];
        if (strcasecmp($payee, 'REHISTRO PH') === 0) {
            $parameters['processing_channel'] = 'Rehistro PH';
            $parameters['convenience_fee'] = '60.00';
            $parameters['service_fee'] = '1399.00';
        }
        $this->actingAs($staff);
        $page = $this->get(route('rfp.create', $parameters))->assertOk();
        $ajax = $this->getJson(route('rfp.create', $parameters))->assertOk();
        foreach ([$page->getContent(), $ajax->json('units_html')] as $html) {
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new DOMXPath($dom);
            $box = $xpath->query('//input[contains(@class,"unit-checkbox") and @value="'.$record->id.'"]')->item(0);
            $this->assertNotNull($box);
            $this->assertSame(60.0, (float) $box->getAttribute('data-liaison-convenience'));
            $this->assertSame($expectedConvenience, (float) $box->getAttribute('data-convenience'));
            $this->assertSame($expectedTotal, (float) $box->getAttribute('data-amount'));
        }
        $pageDom = new DOMDocument;
        @$pageDom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $pageXpath = new DOMXPath($pageDom);
        $convenienceCard = $pageXpath->query('//*[@id="rateCardConvenienceCharge"]')->item(0);
        $this->assertNotNull($convenienceCard);
        $this->assertFalse(str_contains($convenienceCard->getAttribute('style'), 'display:none'));
        $this->assertSame(1, $pageXpath->query('//input[@id="seriesCode" and @name="request_series_code" and @required and not(@readonly)]')->length);
        $this->assertSame(0, $pageXpath->query('//*[@id="previewConvenienceSubtotalRow"] | //*[@id="previewConvenienceFeeRow"] | //*[@id="previewScheduleConvenienceFeeRow"] | //*[@id="previewScheduleSummaryTotal"] | //*[@id="previewScheduleLiasonName"]')->length);
    }

    public static function previewChannels(): array
    {
        return [
            'Gateway Liason' => ['AUGUSTO CEASAR CRUZ', 60.0, 6227.0],
            'Rehistro PH' => ['REHISTRO PH', 60.0, 7276.0],
        ];
    }

    #[DataProvider('draftPreviewChannels')]
    public function test_draft_preview_renders_amount_in_words_series_code_footers_and_lto_record_fees(string $payee, float $convenience, string $expectedNumeric, string $expectedWords, ?float $liaisonOverride = null): void
    {
        $staff = $this->staff();
        AreaFeeRate::where('area', 'NCR')->update([
            'pnp_fee' => 200, 'misc_fee' => 150, 'pnp_sop' => 0, 'lto_sop' => 0,
            'lto_convenience_fee' => $convenience, 'convenience_fee' => $convenience, 'service_fee' => 1399,
        ]);
        $this->preset($convenience);
        $records = collect([
            $this->record('DRAFT-PREVIEW-1', $staff),
            $this->record('DRAFT-PREVIEW-2', $staff),
        ]);
        $seriesCode = 'Hon NCR 12 009 26';
        $isRehistro = strcasecmp($payee, 'REHISTRO PH') === 0;
        $expectedConvenience = $liaisonOverride ?? $convenience;

        $composerHtml = $this->actingAs($staff)->get(route('lto.index', [
            'compose_type' => 'registration',
            'record_ids' => $records->pluck('id')->all(),
        ]))->assertOk()->getContent();
        $composerDom = new DOMDocument;
        @$composerDom->loadHTML('<?xml encoding="UTF-8">'.$composerHtml);
        $composerXpath = new DOMXPath($composerDom);
        $this->assertSame(1, $composerXpath->query('//div[contains(@class,"unified-composer-review-heading")]//h2[normalize-space()="RFP Registration"]')->length);
        $this->assertStringNotContainsString('Inspect the selected vehicles and request details before previewing.', $composerHtml);
        $this->assertStringContainsString('Convenience Fee (₱ per vehicle, set for all)', $composerHtml);

        $draftPayload = [
            'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'requested_date' => '2026-12-01',
            'request_series_code' => $seriesCode,
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'record_ids' => $records->pluck('id')->all(),
            'registration_plate_request_composer' => 1,
            'convenience_fee' => ($isRehistro || $liaisonOverride !== null) ? number_format($expectedConvenience, 2, '.', '') : '',
        ];
        if ($isRehistro) {
            $draftPayload['service_fee'] = '1399.00';
        }

        $redirect = $this->post(route('rfp.draft.preview'), $draftPayload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['draft'] ?? null);

        $previewHtml = $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$previewHtml);
        $xpath = new DOMXPath($dom);
        $feeInput = $xpath->query('//*[@id="convenienceFee" and not(@disabled)]')->item(0);
        $this->assertNotNull($feeInput);
        $this->assertSame($draftPayload['convenience_fee'], $feeInput->getAttribute('value'));
        $this->assertSame($isRehistro, $feeInput->hasAttribute('required'));
        foreach ($xpath->query('//input[contains(@class,"unit-checkbox") and @checked]') as $unit) {
            $this->assertSame($expectedConvenience, (float) $unit->getAttribute('data-convenience'));
        }

        $line1 = trim($xpath->evaluate('string(//*[@id="previewAmountLine1"])'));
        $line2 = trim($xpath->evaluate('string(//*[@id="previewAmountLine2"])'));
        $line3 = trim($xpath->evaluate('string(//*[@id="previewAmountLine3"])'));
        $combinedWords = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', "$line1 $line2 $line3"));
        $this->assertStringNotContainsString('ZERO PESOS', $combinedWords);
        $this->assertSame($expectedWords, $combinedWords);
        $this->assertSame($expectedNumeric, trim($xpath->evaluate('string(//*[@id="previewTotalAmount"])')));
        $this->assertSame('P '.$expectedNumeric, trim($xpath->evaluate('string(//*[@id="previewTableTotal"])')));

        $this->assertSame(strtoupper($seriesCode), trim($xpath->evaluate('string(//*[@id="previewRfpNumber"])')));
        $this->assertSame(strtoupper($seriesCode), trim($xpath->evaluate('string(//*[@id="previewRfpNumberPage2"])')));
        $this->assertSame(0, $xpath->query('//*[@id="previewConvenienceSubtotalRow"] | //*[@id="previewConvenienceFeeRow"] | //*[@id="previewScheduleConvenienceFeeRow"] | //*[@id="previewScheduleSummaryTotal"] | //*[@id="previewScheduleLiasonName"] | //*[@id="previewScheduleAdditionalFeesRow"]')->length);
        $this->assertStringNotContainsString('GATEWAY LIAISON', $previewHtml);

        $this->post(route('rfp.store'), $draftPayload + ['draft_token' => $query['draft']])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();

        $this->get(route('lto.show', $records->first()))->assertOk()
            ->assertDontSee('Linked RFP fees')
            ->assertDontSee('data-rfp-fee-summary', false);

        $summaryHtml = view('rfp._fee-summary', ['rfp' => $rfp->fresh('items')])->render();
        $ltoDom = new DOMDocument;
        @$ltoDom->loadHTML('<?xml encoding="UTF-8">'.$summaryHtml);
        $ltoXpath = new DOMXPath($ltoDom);
        $summaryHeaders = array_map(
            fn ($node) => trim($node->textContent),
            iterator_to_array($ltoXpath->query('//section[@data-rfp-fee-summary]//table[contains(@class,"rfp-fee-summary-table")]//thead//th'))
        );
        $this->assertContains('Convenience Fee', $summaryHeaders);
        if ($isRehistro) {
            $this->assertContains('Service Fee', $summaryHeaders);
            $this->assertNotContains('PNP', $summaryHeaders);
        } else {
            $this->assertContains('PNP', $summaryHeaders);
            $this->assertContains('MISC', $summaryHeaders);
            $this->assertContains('PNP(SOP)', $summaryHeaders);
            $this->assertContains('LTO(SOP)', $summaryHeaders);
        }
        $this->assertSame('₱'.number_format($expectedConvenience * 2, 2), trim($ltoXpath->evaluate('string(//section[@data-rfp-fee-summary]//td[@data-saved-fee="convenience_fee"])')));
        $this->assertSame(number_format($expectedConvenience, 2, '.', ''), $records->first()->fresh()->convenience_fee);
        $this->assertSame(str_replace(',', '', $expectedNumeric), $rfp->total_amount);
        $this->assertSame('0.00', $rfp->convenience_fee);
    }

    public static function draftPreviewChannels(): array
    {
        return [
            'Gateway Liason draft' => [
                'AUGUSTO CEASAR CRUZ',
                60.0,
                '12,454.00',
                'TWELVE THOUSAND FOUR HUNDRED FIFTY FOUR PESOS',
            ],
            'Gateway liaison override' => [
                'AUGUSTO CEASAR CRUZ',
                60.0,
                '12,385.50',
                'TWELVE THOUSAND THREE HUNDRED EIGHTY FIVE AND 50/100 PESOS',
                25.75,
            ],
            'Gateway liaison zero override' => [
                'AUGUSTO CEASAR CRUZ',
                60.0,
                '12,334.00',
                'TWELVE THOUSAND THREE HUNDRED THIRTY FOUR PESOS',
                0.0,
            ],
            'Rehistro PH draft' => [
                'REHISTRO PH',
                85.50,
                '14,603.00',
                'FOURTEEN THOUSAND SIX HUNDRED THREE PESOS',
            ],
        ];
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
    }

    private function preset(float $convenience = 60): ModelFeeReference
    {
        return ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 5817,
            'pnp_fee' => 0, 'misc_fee' => 0, 'lto_convenience_fee' => $convenience, 'convenience_fee' => $convenience,
            'third_party_convenience_fee' => $convenience, 'service_fee' => 1399, 'use_model_fees' => true,
        ]);
    }

    private function record(string $cs, ?User $staff = null): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
            'customer' => 'PROCESSOR TEST', 'cs_no' => $cs, 'status' => 'Released', 'created_by' => $staff?->id,
        ]);
    }
}
