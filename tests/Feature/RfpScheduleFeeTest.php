<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class RfpScheduleFeeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('processors')]
    public function test_saved_previews_and_prints_keep_separate_per_vehicle_fees_and_subtotals(string $payee, string $firstTotal, string $secondTotal, string $total): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        AreaFeeRate::updateOrCreate(['area' => 'NCR'], [
            'lto_fee' => 0, 'pnp_fee' => 200, 'misc_fee' => 150, 'pnp_sop' => 0, 'lto_sop' => 0,
            'lto_convenience_fee' => 60, 'convenience_fee' => 60, 'service_fee' => 1399,
        ]);
        $records = collect([
            ['model' => 'SCHEDULE A', 'lto_fee' => 5817.18, 'pnp_fee' => 200, 'misc_fee' => 750, 'lto_convenience_fee' => 60, 'convenience_fee' => 60, 'service_fee' => 99.45],
            ['model' => 'SCHEDULE B', 'lto_fee' => 12345.67, 'pnp_fee' => 0, 'misc_fee' => 280, 'lto_convenience_fee' => 75, 'convenience_fee' => 75, 'service_fee' => 110.55],
        ])->map(function ($fees, $index) use ($staff) {
            ModelFeeReference::create(['brand' => 'HONDA', 'region' => 'NCR', 'use_model_fees' => true, ...$fees]);

            return LtoRecord::create([
                'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => $fees['model'],
                'customer' => 'SCHEDULE CUSTOMER '.$index, 'cs_no' => 'FEE-COLUMN-'.$index, 'status' => 'Released',
                'created_by' => $staff->id,
            ]);
        });

        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => $payee, 'record_ids' => $records->pluck('id')->all(),
            'service_fee' => '100.00', 'convenience_fee' => '60.00',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();

        // A later change or deleted vehicle must not alter fees saved with the request.
        ModelFeeReference::query()->update(['lto_fee' => 1, 'pnp_fee' => 2, 'misc_fee' => 3]);
        LtoRecord::query()->update(['lto_fee' => 4, 'pnp_fee' => 5, 'misc_fee' => 6]);
        $records->last()->delete();

        $isRehistro = strcasecmp($payee, 'REHISTRO PH') === 0;
        $views = [
            'saved preview' => $this->get(route('rfp.show', $rfp))->assertOk()->getContent(),
            'browser print' => view('rfp.print', ['rfp' => $rfp->fresh()])->render(),
        ];
        foreach ($views as $name => $html) {
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new DOMXPath($dom);
            $table = '//table[contains(@class,"vehicle-table") or contains(@class,"rfp-vehicle-schedule-table")]';
            if ($isRehistro) {
                $this->assertSame(['LTO', 'SERVICE FEE', 'CONVENIENCE', 'TOTAL'], array_slice($this->texts($xpath, $table.'/thead/tr/th'), 7), $name);
                $this->assertSame(['5,817.18', '100.00', '60.00', $firstTotal], $this->texts($xpath, $table.'/tbody/tr[1]/td[position() >= 8]'));
                $this->assertSame(['12,345.67', '100.00', '60.00', $secondTotal], $this->texts($xpath, $table.'/tbody/tr[2]/td[position() >= 8]'));
                $this->assertSame(['18,162.85', '200.00', '120.00', $total], $this->texts($xpath, $table.'/tfoot/tr/td[position() > 1]'));
            } else {
                $this->assertSame(['LTO', 'PNP', 'MISC', 'PNP(SOP)', 'LTO(SOP)', 'CONVENIENCE', 'TOTAL'], array_slice($this->texts($xpath, $table.'/thead/tr/th'), 7), $name);
                $this->assertSame(['5,817.18', '200.00', '150.00', '0.00', '0.00', '60.00', $firstTotal], $this->texts($xpath, $table.'/tbody/tr[1]/td[position() >= 8]'));
                $this->assertSame(['12,345.67', '200.00', '150.00', '0.00', '0.00', '75.00', $secondTotal], $this->texts($xpath, $table.'/tbody/tr[2]/td[position() >= 8]'));
                $this->assertSame(['18,162.85', '400.00', '300.00', '0.00', '0.00', '135.00', $total], $this->texts($xpath, $table.'/tfoot/tr/td[position() > 1]'));
            }
            $this->assertSame(0, $xpath->query('//table[contains(@class,"schedule-summary")]')->length, $name);
            $this->assertStringNotContainsString('GATEWAY LIAISON', $html, $name);
        }

        $pdf = $this->get(route('rfp.export', $rfp))->assertOk()->getContent();
        $pages = (new Parser)->parseContent($pdf)->getPages();
        $this->assertCount(2, $pages);
        $schedule = $pages[1]->getText();
        if ($isRehistro) {
            foreach (['LTO', 'SERVICE FEE', 'CONVENIENCE', '5,817.18', '100.00', '60.00', '18,162.85', '200.00', '120.00', $total] as $value) {
                $this->assertStringContainsString($value, $schedule);
            }
            $this->assertStringNotContainsString('PNP', $schedule);
            $this->assertStringNotContainsString('MISC', $schedule);
            $this->assertStringNotContainsString('SOP', $schedule);
        } else {
            foreach (['LTO', 'PNP', 'MISC', 'PNP(SOP)', 'LTO(SOP)', 'CONVENIENCE', '5,817.18', '200.00', '150.00', '60.00', '135.00', '18,162.85', '300.00', $total] as $value) {
                $this->assertStringContainsString($value, $schedule);
            }
        }
    }

    public static function processors(): array
    {
        return [
            'Gateway Liason' => ['AUGUSTO CEASAR CRUZ', '6,227.18', '12,770.67', '18,997.85'],
            'Rehistro PH' => ['REHISTRO PH', '5,977.18', '12,505.67', '18,482.85'],
        ];
    }

    #[DataProvider('requestConvenienceFees')]
    public function test_request_convenience_is_in_the_saved_and_printed_schedule_column(float $fee, bool $withPlateRequest): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 5817, 'use_model_fees' => true]);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'Gateway NCR', 'model' => 'CITY',
            'customer' => 'REQUEST FEE CUSTOMER', 'cs_no' => 'REQUEST-FEE-FOOTER', 'status' => 'Released',
            'created_by' => $staff->id,
        ]);
        $additionalFees = [['lto_record_id' => $record->id, 'item_name' => 'Fees & Penalties', 'amount' => '25.50']];
        if ($withPlateRequest) {
            $additionalFees = [['lto_record_id' => $record->id, 'item_name' => 'Regular Plate Request', 'amount' => '50.00', 'plate_number' => '8']];
        }
        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'REHISTRO PH', 'record_ids' => [$record->id],
            'service_fee' => '100.00', 'convenience_fee' => number_format($fee, 2, '.', ''),
            'registration_plate_request_composer' => $withPlateRequest ? '1' : '0', 'short_payments' => $additionalFees,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame(number_format($fee, 2, '.', ''), $record->fresh()->convenience_fee);
        $this->assertSame('0.00', $rfp->convenience_fee);

        foreach ([
            'saved preview' => $this->get(route('rfp.show', $rfp))->assertOk()->getContent(),
            'browser print' => view('rfp.print', ['rfp' => $rfp->fresh()])->render(),
        ] as $name => $html) {
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new DOMXPath($dom);
            $table = '//table[contains(@class,"vehicle-table") or contains(@class,"rfp-vehicle-schedule-table")]';
            $headers = $this->texts($xpath, $table.'/thead/tr/th');
            $this->assertContains('CONVENIENCE', $headers, $name);
            $this->assertSame(0, $xpath->query($table.'/tfoot/tr[@class="request-convenience-row"]')->length, $name);
            $this->assertSame(number_format($fee, 2), trim($xpath->evaluate('string('.$table.'/tbody/tr[1]/td[10])')), $name);
            $this->assertSame(number_format($fee, 2), trim($xpath->evaluate('string('.$table.'/tfoot/tr[1]/td[4])')), $name);
            $this->assertSame(0, $xpath->query('//table[contains(@class,"schedule-summary")]')->length, $name);
        }
    }

    public static function requestConvenienceFees(): array
    {
        return [
            'request fee' => [123.45, false],
            'zero request fee' => [0.0, false],
            'request fee with plate request' => [123.45, true],
            'zero request fee with plate request' => [0.0, true],
        ];
    }

    public function test_legacy_schedule_items_can_use_their_linked_vehicle_fees(): void
    {
        $item = (new PaymentRequestItem(['item_description' => 'Registration fees']))->setRelation('record', new LtoRecord([
            'lto_fee' => 5817.18, 'pnp_fee' => 0, 'misc_fee' => 750.55, 'convenience_fee' => 60,
        ]));

        $this->assertSame(['lto_fee' => 5817.18, 'pnp_fee' => 0.0, 'misc_fee' => 750.55, 'pnp_sop' => 0.0, 'lto_sop' => 0.0, 'convenience_fee' => 60.0], $item->registrationFeeBreakdown());
    }

    private function texts(DOMXPath $xpath, string $query): array
    {
        return array_map(fn ($node) => trim($node->textContent), iterator_to_array($xpath->query($query)));
    }
}
