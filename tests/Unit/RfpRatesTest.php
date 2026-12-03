<?php

namespace Tests\Unit;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RfpRatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_ten_area_defaults_have_pnp_and_misc_area_presets_and_zero_static_lto(): void
    {
        $expectedPresets = [
            'NCR' => [200.0, 150.0, 150.0, 450.0],
            'SOUTH LUZON' => [200.0, 0.0, 150.0, 600.0],
            'NORTH LUZON' => [200.0, 0.0, 200.0, 500.0],
            'PALAWAN' => [200.0, 200.0, 500.0, 1300.0],
            'NEGROS' => [200.0, 0.0, 400.0, 400.0],
            'ISABELA' => [200.0, 0.0, 150.0, 700.0],
            'CAGAYAN DE ORO' => [200.0, 0.0, 400.0, 550.0],
            'DAVAO' => [200.0, 150.0, 200.0, 650.0],
            'CEBU' => [200.0, 280.0, 220.0, 300.0],
            'CAMARINES SUR' => [200.0, 0.0, 500.0, 300.0],
        ];

        $this->assertCount(10, RfpRates::defaultRates());
        $this->assertSame(10, AreaFeeRate::count());
        foreach ($expectedPresets as $area => [$pnp, $misc, $pnpSop, $ltoSop]) {
            $expectedTotal = $pnp + $misc + $pnpSop + $ltoSop;
            $row = RfpRates::forArea($area);
            $this->assertSame($pnp, $row['pnp_fee'], $area);
            $this->assertSame($misc, $row['misc_fee'], $area);
            $this->assertSame($pnpSop, $row['pnp_sop'], $area);
            $this->assertSame($ltoSop, $row['lto_sop'], $area);
            $this->assertSame($row, RfpRates::defaultRates()[$area]);
            $this->assertSame(0.0, $row['lto_fee'], $area);
            $this->assertSame($expectedTotal, $row['total'], $area);
            $this->assertSame($expectedTotal, $row['pnp_fee'] + $row['misc_fee'] + $row['pnp_sop'] + $row['lto_sop'], $area);
            $this->assertStringNotContainsString('LTMS', json_encode($row));
        }
    }

    public function test_persisted_edits_apply_immediately_and_keep_the_original_area_metadata(): void
    {
        $default = RfpRates::defaultRates()['NCR'];
        $rate = AreaFeeRate::where('area', 'NCR')->firstOrFail();
        $rate->update(['pnp_fee' => '78.90', 'misc_fee' => '0.04', 'pnp_sop' => '0.00', 'lto_sop' => '0.00']);

        $stored = RfpRates::forArea('NCR');
        $this->assertSame(0.0, $stored['lto_fee']);
        $this->assertSame(78.9, $stored['pnp_fee']);
        $this->assertSame(0.04, $stored['misc_fee']);
        $this->assertSame(78.94, $stored['total']);
        $this->assertSame(78.94, $rate->fresh()->total);
        foreach (['average_sales', 'remarks', 'payee', 'liaison', 'payment_channel'] as $field) {
            $this->assertSame($default[$field], $stored[$field]);
        }
        $this->assertSame(RfpRates::defaultRates()['CEBU'], RfpRates::forArea('CEBU'));
    }

    public function test_rate_editor_reference_is_nullable_when_the_account_is_removed(): void
    {
        $editor = User::factory()->create();
        $rate = AreaFeeRate::where('area', 'NCR')->firstOrFail();
        $rate->update(['pnp_fee' => '123.45', 'updated_by' => $editor->id]);
        $this->assertSame($editor->id, $rate->fresh()->updatedBy->id);

        $editor->delete();

        $this->assertNull($rate->fresh()->updated_by);
        $this->assertSame('123.45', $rate->fresh()->pnp_fee);
    }

    public function test_default_rates_are_available_before_the_area_table_is_migrated(): void
    {
        Schema::drop('area_fee_rates');

        $this->assertSame(RfpRates::defaultRates(), RfpRates::all());
    }

    public function test_aliases_keep_existing_area_records_usable(): void
    {
        $this->assertSame(RfpRates::forArea('ISABELA'), RfpRates::forArea('SABELA'));
        $this->assertSame(RfpRates::forArea('CAMARINES SUR'), RfpRates::forArea(' cam   sur '));
        $this->assertSame(RfpRates::forArea('CAMARINES SUR'), RfpRates::forArea('CAMSUR'));
        $this->assertSame('CAMSUR', RfpRates::workbookAreaLabel('CAMARINES SUR'));
        $this->assertSame('NCR', RfpRates::workbookAreaLabel('NCR'));
        $this->assertSame('ISA', RfpRates::areaCode('SABELA'));
        $this->assertSame('CAM', RfpRates::areaCode('CAM SUR'));
        $this->assertSame('Hon', RfpRates::brandCode('HONDA'));
        $this->assertSame('NCR', RfpRates::areaCode('ncr'));
    }

    public function test_payees_include_area_default_all_named_payees_and_department_choices(): void
    {
        $payees = RfpRates::payees('SABELA');

        $this->assertGreaterThanOrEqual(11, count($payees));
        foreach (RfpRates::all() as $rate) {
            $this->assertContains($rate['payee'], $payees);
        }
        $this->assertContains('REHISTRO PH', $payees);
        $this->assertContains('LTO ISABELA Department', $payees);
    }

    public function test_registration_uses_model_lto_and_area_presets_and_ignores_plate_fees(): void
    {
        $record = new LtoRecord([
            'brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT',
            'region' => 'NCR', 'lto_fee' => 5817.18, 'pnp_fee' => 200, 'misc_fee' => 670,
            'total_fee' => 6687.18, 'plate_ending_fee' => 5000,
        ]);

        $this->assertSame(6827.0, RfpRates::amountFor($record, 'LTO Registration Fees'));
        $this->assertSame(['lto_fee' => 5817.0, 'pnp_fee' => 200.0, 'misc_fee' => 150.0, 'pnp_sop' => 150.0, 'lto_sop' => 450.0, 'convenience_fee' => 60.0, 'service_fee' => 0.0, 'total' => 6827.0], RfpRates::feeBreakdownFor($record, 'LTO Registration Fees'));

        $record->region = 'SABELA';
        $record->plate_ending_fee = 0;
        $this->assertSame(6927.0, RfpRates::amountFor($record, 'LTO Registration Fees'));
    }

    public function test_both_rate_previews_use_current_area_presets_and_ignore_unrelated_extras(): void
    {
        $record = new LtoRecord(['brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT', 'region' => 'NCR', 'lto_fee' => 5817.18, 'short_payment_amount' => 1500.25, 'plate_ending_fee' => 8000]);
        $this->assertSame(6827.0, RfpRates::amountFor($record, 'LTO Fees - Short Payment'));

        $record->short_payment_amount = 0;
        $this->assertSame(6827.0, RfpRates::amountFor($record, 'LTO Fees - Short Payment'));

        $record->plate_ending_fee = 0;
        $this->assertSame(6827.0, RfpRates::amountFor($record, 'LTO Fees - Short Payment'));

        AreaFeeRate::where('area', 'NCR')->firstOrFail()->update(['pnp_fee' => '25.25', 'misc_fee' => '0.50', 'pnp_sop' => 0.0, 'lto_sop' => 0.0]);
        $this->assertSame(5902.75, RfpRates::amountFor($record, 'LTO Registration Fees'));
        $this->assertSame(5902.75, RfpRates::amountFor($record, 'LTO Fees - Short Payment'));
    }

    #[DataProvider('amounts')]
    public function test_amount_words_are_accurate_and_round_cents(float|string $amount, string $expected): void
    {
        $this->assertSame($expected, RfpRates::amountInWords($amount));
    }

    public static function amounts(): array
    {
        return [
            ['0', 'ZERO PESOS'],
            ['35808.72', 'THIRTY FIVE THOUSAND EIGHT HUNDRED EIGHT AND 72/100 PESOS'],
            ['999.995', 'ONE THOUSAND PESOS'],
            ['1.005', 'ONE AND 01/100 PESOS'],
            [1.005, 'ONE AND 01/100 PESOS'],
            ['0.009', 'ZERO AND 01/100 PESOS'],
            ['1e3', 'ONE THOUSAND PESOS'],
            ['1234567890.01', 'ONE BILLION TWO HUNDRED THIRTY FOUR MILLION FIVE HUNDRED SIXTY SEVEN THOUSAND EIGHT HUNDRED NINETY AND 01/100 PESOS'],
        ];
    }

    public function test_amount_lines_display_legacy_rfp_wording_with_the_current_peso_format(): void
    {
        $this->assertSame(['EIGHT HUNDRED PESOS', '', ''], RfpRates::splitAmountInWords('EIGHT HUNDRED PESOS ONLY'));
        $this->assertSame(['EIGHT HUNDRED PESOS', '', ''], RfpRates::splitAmountInWords('EIGHT HUNDRED AND 00/100 PESOS ONLY'));
        $this->assertSame(['ONE', 'AND 01/100 PESOS', ''], RfpRates::splitAmountInWords('ONE AND 01/100 PESOS ONLY'));
    }

    public function test_unknown_areas_are_rejected_instead_of_charging_a_different_schedule(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RfpRates::forArea('UNKNOWN');
    }

    public function test_invalid_amounts_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RfpRates::amountInWords('not an amount');
    }
}
