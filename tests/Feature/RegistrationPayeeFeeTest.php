<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationPayeeFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]));
    }

    #[DataProvider('payees')]
    public function test_only_the_payees_fee_is_shown_previewed_and_charged(string $payee, string $convenienceAmount, string $serviceAmount, bool $rehistro): void
    {
        $units = [$this->record(), $this->record()];
        $payload = $this->payload($units, $payee, [
            'convenience_fee' => $rehistro ? $convenienceAmount : '999',
            'service_fee' => $rehistro ? $serviceAmount : '999',
        ]);

        $composerHtml = $this->withSession(['_old_input' => $payload])->get(route('lto.index', [
            'compose_type' => 'registration', 'record_ids' => array_map(fn ($unit) => $unit->id, $units),
        ]))->assertOk()->getContent();
        $this->assertFeeState($composerHtml, 'composerServiceFee', $rehistro);
        $this->assertFeeState($composerHtml, 'composerConvenienceFee', $rehistro);

        $response = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $preview = $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk();
        $this->assertFeeState($preview->getContent(), 'serviceFee', $rehistro);
        $this->assertFeeState($preview->getContent(), 'convenienceFee', $rehistro);
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $query['draft']])->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        if ($rehistro) {
            $unitBreakdown = RfpRates::feeBreakdownFor($units[0], LtoRequestWorkflow::REGISTRATION, 'Rehistro PH', (float) $serviceAmount);
            $expectedUnitTotal = (float) $unitBreakdown['total'];
            $expectedTotal = ($expectedUnitTotal * count($units)) + (float) $convenienceAmount;
            $this->assertSame(number_format($expectedTotal, 2, '.', ''), $rfp->total_amount);
            $this->assertSame(number_format((float) $convenienceAmount, 2, '.', ''), $rfp->convenience_fee);
            foreach ($rfp->items as $item) {
                $this->assertSame((float) $serviceAmount, (float) $item->unit_snapshot['service_fee']);
                $this->assertSame(0.0, (float) $item->unit_snapshot['pnp_fee']);
                $this->assertSame(0.0, (float) $item->unit_snapshot['misc_fee']);
                $this->assertSame(0.0, (float) $item->unit_snapshot['convenience_fee']);
            }
        } else {
            $baseBreakdown = RfpRates::feeBreakdownFor($units[0], LtoRequestWorkflow::REGISTRATION, 'Gateway Liason', 0);
            $expectedTotal = (float) $baseBreakdown['total'] * count($units);
            $this->assertSame(number_format($expectedTotal, 2, '.', ''), $rfp->total_amount);
            $this->assertSame('0.00', $rfp->convenience_fee);
            foreach ($rfp->items as $item) {
                $this->assertSame(0.0, (float) $item->unit_snapshot['service_fee']);
                $this->assertSame((float) $baseBreakdown['pnp_fee'], (float) $item->unit_snapshot['pnp_fee']);
                $this->assertSame((float) $baseBreakdown['misc_fee'], (float) $item->unit_snapshot['misc_fee']);
                $this->assertSame(0.0, (float) $item->unit_snapshot['convenience_fee']);
            }
        }
    }

    public static function payees(): array
    {
        return [
            'Rehistro default' => ['REHISTRO PH', '60.00', '1399.00', true],
            'Rehistro custom' => [' Rehistro PH ', '75.00', '1500.00', true],
            'liaison' => ['AUGUSTO CEASAR CRUZ', '0', '0', false],
            'other liaison' => ['Others', '0', '0', false],
        ];
    }

    public function test_inactive_fees_are_ignored_even_when_malformed(): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], 'AUGUSTO CEASAR CRUZ', [
            'service_fee' => ['invalid'],
            'convenience_fee' => ['invalid'],
            'request_series_code' => 'HON NCR '.now()->format('m').' 101 '.now()->format('y'),
        ]);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame(0.0, (float) $rfp->items->first()->unit_snapshot['service_fee']);
    }

    public function test_active_fees_still_reject_negative_and_fractional_cent_amounts(): void
    {
        $unit = $this->record();
        foreach (['convenience_fee', 'service_fee'] as $field) {
            foreach (['-1', '1.001', '100000000', 'invalid'] as $amount) {
                foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
                    $this->post(route($route), $this->payload([$unit], 'REHISTRO PH', [$field => $amount]))->assertSessionHasErrors($field);
                }
            }
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_gateway_liaison_preview_ignores_service_fee_in_the_query(): void
    {
        $unit = $this->record();
        $this->get(route('rfp.create', [
            'record_ids' => [$unit->id], 'brand' => 'HONDA', 'region' => 'NCR',
            'check_pay_to' => 'AUGUSTO CEASAR CRUZ', 'service_fee' => '999', 'convenience_fee' => '999',
        ]))->assertOk()->assertViewHas('requestServiceFee', 0.0)
            ->assertViewHas('availableRecords', fn ($rows) => (float) $rows->firstWhere('id', $unit->id)->rfp_service_fee === 0.0);
    }

    public function test_rehistro_printed_preview_omits_pnp_and_misc_and_shows_service_fee(): void
    {
        $unit = $this->record();
        $payload = $this->payload([$unit], 'REHISTRO PH', [
            'convenience_fee' => '60.00',
            'service_fee' => '1399.00',
        ]);
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();

        $showResponse = $this->get(route('rfp.show', $rfp))->assertOk();
        $showContent = $showResponse->getContent();

        $this->assertStringContainsString('SERVICE FEE &amp; LTO', $showContent);
        $this->assertStringNotContainsString('PNP &amp; MISC &amp; LTO', $showContent);

        // Schedule table headers
        $this->assertStringContainsString('SERVICE FEE', $showContent);
        $this->assertStringNotContainsString('<th scope="col" style="width:6%;text-align:right">PNP</th>', $showContent);
        $this->assertStringNotContainsString('<th scope="col" style="width:6%;text-align:right">MISC</th>', $showContent);
    }

    public function test_lto_admin_can_change_rehistro_service_fee_and_convenience_fee_per_region(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR',
        ]);

        $this->actingAs($admin)->patch(route('fees.area.update', ['area' => 'NCR']), [
            'pnp_fee' => '200.00',
            'misc_fee' => '150.00',
            'convenience_fee' => '75.00',
            'service_fee' => '1550.00',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $areaRate = AreaFeeRate::where('area', 'NCR')->first();
        $this->assertSame('75.00', (string) $areaRate->convenience_fee);
        $this->assertSame('1550.00', (string) $areaRate->service_fee);

        $rates = RfpRates::all();
        $this->assertSame(75.0, (float) $rates['NCR']['convenience_fee']);
        $this->assertSame(1550.0, (float) $rates['NCR']['service_fee']);
    }

    private function record(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'PAYEE FEE CUSTOMER', 'cs_no' => (string) Str::uuid(), 'status' => 'Encoded',
            'yana_status' => 'For Request', 'created_by' => auth()->id(),
        ]);
    }

    private function payload(array $units, string $payee, array $extra = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'registration_plate_request_composer' => '1',
            'record_ids' => array_map(fn ($unit) => $unit->id, $units), 'from_region' => 'NCR', 'brand' => 'HONDA',
            'payment_mode' => 'Check', 'check_pay_to' => $payee, 'liaison_officer_other' => 'Sample Liason',
            'requested_date' => now()->toDateString(), 'request_series_code' => 'HON NCR '.now()->format('m').' 099 '.now()->format('y'),
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
        ], $extra);
    }

    private function assertFeeState(string $html, string $id, bool $active): void
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $input = (new DOMXPath($dom))->query('//input[@id="'.$id.'"]')->item(0);
        $this->assertNotNull($input, "Input with id [{$id}] not found in HTML.");
        $this->assertSame(! $active, $input->hasAttribute('disabled'), "Input [{$id}] disabled attribute mismatch.");
        $this->assertSame($active, $input->hasAttribute('required'), "Input [{$id}] required attribute mismatch.");
        $this->assertSame(! $active, $input->parentNode->hasAttribute('hidden'), "Input [{$id}] parent hidden attribute mismatch.");
    }
}
