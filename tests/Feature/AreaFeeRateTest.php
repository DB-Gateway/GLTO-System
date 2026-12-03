<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AreaFeeRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_lto_admins_can_save_area_fees_with_an_audited_editor(): void
    {
        $regionalSupervisor = $this->feeSupervisor('SOUTH LUZON');
        $this->actingAs($regionalSupervisor)->patch(route('fees.area.update', ['area' => 'NCR']), [
            ...$this->newAreaFees(), 'total' => 1, 'total_fee' => 1, 'updated_by' => 999999,
        ])->assertRedirect(route('fees.index'))->assertSessionHasNoErrors();

        $rate = AreaFeeRate::where('area', 'NCR')->firstOrFail();
        $this->assertSame('0.00', $rate->lto_fee);
        $this->assertSame('50.50', $rate->pnp_fee);
        $this->assertSame('4.25', $rate->misc_fee);
        $this->assertSame(54.75, $rate->total);
        $this->assertSame($regionalSupervisor->id, $rate->updated_by);
        $this->assertSame(54.75, RfpRates::forArea('NCR')['total']);
        $this->assertSame(10, AreaFeeRate::count());

        $dealer = $this->user(User::ROLE_DEALERS, 'active', 'NCR');
        $this->actingAs($dealer)->patch(route('fees.area.update', ['area' => 'NCR']), [
            'pnp_fee' => '210.00', 'misc_fee' => '160.00',
        ])->assertForbidden();
        $this->assertSame(54.75, RfpRates::forArea('NCR')['total']);
        $this->assertSame($regionalSupervisor->id, $rate->fresh()->updated_by);

        $this->actingAs($dealer)->patch(route('fees.area.update', ['area' => 'CEBU']), [
            'pnp_fee' => '220.00', 'misc_fee' => '170.00',
        ])->assertForbidden();

        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'active', 'NCR');
        $this->actingAs($supervisor)->patch(route('fees.area.update', ['area' => 'NCR']), [
            'pnp_fee' => '220.00', 'misc_fee' => '170.00',
        ])->assertForbidden();
        $this->assertSame(54.75, RfpRates::forArea('NCR')['total']);
        $this->assertSame($regionalSupervisor->id, $rate->fresh()->updated_by);
    }

    public function test_lto_admins_can_edit_model_reference_fees_and_recompute_the_total(): void
    {
        $fee = $this->modelFee();
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.update', $fee), [
            ...$this->newModelFees(), 'total_fee' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('450.25', $fee->fresh()->total_fee);
        $this->assertSame('100.25', $fee->fresh()->lto_fee);

        $dealer = $this->user(User::ROLE_DEALERS, 'active', 'NCR');
        $this->actingAs($dealer)->patch(route('fees.update', $fee), [
            'lto_fee' => '6200.00',
        ])->assertForbidden();
        $this->assertSame('450.25', $fee->fresh()->total_fee);
        $this->assertSame('100.25', $fee->fresh()->lto_fee);

        $otherDealer = $this->user(User::ROLE_DEALERS, 'active', 'SOUTH LUZON');
        $this->actingAs($otherDealer)->patch(route('fees.update', $fee), [
            'lto_fee' => '6100.00', 'pnp_fee' => '210.00', 'misc_fee' => '140.00',
        ])->assertForbidden();

        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'active', 'NCR');
        $this->actingAs($supervisor)->patch(route('fees.update', $fee), [
            'lto_fee' => '6100.00', 'pnp_fee' => '210.00', 'misc_fee' => '140.00',
        ])->assertForbidden();
        $this->assertSame('450.25', $fee->fresh()->total_fee);
        $this->assertSame('100.25', $fee->fresh()->lto_fee);
    }

    public function test_normal_rfps_use_vehicle_lto_preset_and_latest_area_pnp_misc_rates_and_saved_requests_keep_their_original_snapshot(): void
    {
        $processor = $this->user(User::ROLE_LTO_STAFF);
        $fee = $this->modelFee();
        $first = $this->record(['created_by' => $processor->id]);
        $this->actingAs($processor)->post(route('rfp.store'), $this->rfpPayload($first))
            ->assertSessionHasNoErrors()->assertRedirect();
        $saved = PaymentRequest::sole();
        $originalSnapshot = $saved->rate_snapshot;
        $originalDescription = $saved->items()->sole()->item_description;

        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.update', $fee), $this->newModelFees())
            ->assertSessionHasNoErrors();
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.area.update', ['area' => 'NCR']), $this->newAreaFees())
            ->assertSessionHasNoErrors();
        $second = $this->record(['lto_fee' => 100.25, 'created_by' => $processor->id]);
        $this->actingAs($processor)->post(route('rfp.store'), $this->rfpPayload($second))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = PaymentRequest::latest('id')->first();
        $this->assertSame('155.00', $fresh->total_amount);
        $this->assertSame('155.00', $fresh->items()->sole()->amount);
        $this->assertSame(100.25, $fresh->rate_snapshot['lto_fee']);
        $this->assertSame(50.5, $fresh->rate_snapshot['pnp_fee']);
        $this->assertSame(4.25, $fresh->rate_snapshot['misc_fee']);
        $this->assertSame('7950.00', $saved->fresh()->total_amount);
        $this->assertSame($originalSnapshot, $saved->fresh()->rate_snapshot);
        $this->assertSame($originalDescription, $saved->items()->sole()->item_description);
        $this->assertSame('7950.00', $saved->items()->sole()->amount);

        foreach (['plate_ending_fee', 'short_payment_amount'] as $field) {
            $this->assertArrayNotHasKey($field, $fresh->rate_snapshot);
        }
        $this->assertEqualsWithDelta(0.0, (float) $fresh->rate_snapshot['pnp_sop'], 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $fresh->rate_snapshot['lto_sop'], 0.001);
        $description = $fresh->items()->sole()->item_description;
        $this->assertStringContainsString('LTO 100.25', $description);
        $this->assertStringContainsString('PNP 50.50', $description);
        $this->assertStringContainsString('MISC 4.25', $description);
        $this->assertStringContainsString('PNP(SOP) 0.00', $description);
        $this->assertStringContainsString('LTO(SOP) 0.00', $description);
        $this->assertStringNotContainsStringIgnoringCase('plate', $description);
    }

    #[DataProvider('forbiddenFeeFields')]
    public function test_extra_fee_categories_cannot_be_added_to_area_or_model_rates(string $field): void
    {
        $fee = $this->modelFee();
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'));

        $this->patch(route('fees.area.update', ['area' => 'NCR']), [...$this->newAreaFees(), $field => 10])
            ->assertSessionHasErrors($field);
        $this->patch(route('fees.update', $fee), [...$this->newModelFees(), $field => 10])
            ->assertSessionHasErrors($field);

        $this->assertSame(950.0, RfpRates::forArea('NCR')['total']);
        $this->assertSame('7870.00', $fee->fresh()->total_fee);
    }

    public static function forbiddenFeeFields(): array
    {
        return array_map(fn ($field) => [$field], ['plate_ending_fee', 'short_payment_amount']);
    }

    #[DataProvider('invalidFees')]
    public function test_fee_edits_require_nonnegative_two_decimal_amounts(array $changes, string $error): void
    {
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.area.update', ['area' => 'NCR']), [
            ...$this->newAreaFees(), ...$changes,
        ])->assertSessionHasErrors($error);

        $this->assertSame(950.0, RfpRates::forArea('NCR')['total']);
    }

    public static function invalidFees(): array
    {
        return [
            'negative' => [['pnp_fee' => '-1'], 'pnp_fee'],
            'fractional cent' => [['pnp_fee' => '1.001'], 'pnp_fee'],
            'missing category' => [['misc_fee' => null], 'misc_fee'],
            'array category' => [['misc_fee' => ['100']], 'misc_fee'],
        ];
    }

    #[DataProvider('areaAliases')]
    public function test_fee_edits_resolve_legacy_area_aliases_without_adding_rows(string $alias, string $canonical): void
    {
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.area.update', ['area' => $alias]), $this->newAreaFees())
            ->assertSessionHasNoErrors()->assertRedirect(route('fees.index'));

        $this->assertSame(54.75, RfpRates::forArea($canonical)['total']);
        $this->assertSame(10, AreaFeeRate::count());
    }

    public static function areaAliases(): array
    {
        return [['SABELA', 'ISABELA'], ['CAM SUR', 'CAMARINES SUR'], ['SL', 'SOUTH LUZON']];
    }

    public function test_unknown_areas_return_404_without_creating_a_rate(): void
    {
        $this->actingAs($this->feeSupervisor('SOUTH LUZON'))->patch(route('fees.area.update', ['area' => 'UNKNOWN']), $this->newAreaFees())
            ->assertNotFound();
        $this->assertSame(10, AreaFeeRate::count());
    }

    #[DataProvider('nonEditors')]
    public function test_only_active_lto_admins_can_edit_area_or_model_fees(string $role, string $status, ?string $region = 'NCR'): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\RequireActiveAccount::class]);
        $fee = $this->modelFee();
        $this->actingAs($this->user($role, $status, $region));
        $this->patch(route('fees.area.update', ['area' => 'NCR']), $this->newAreaFees())->assertForbidden();
        $this->patch(route('fees.update', $fee), $this->newModelFees())->assertForbidden();
        $this->put(route('fees.update', $fee), $this->newModelFees())->assertForbidden();
        $this->post(route('fees.update', $fee), ['_method' => 'PATCH', ...$this->newModelFees()])->assertForbidden();

        $this->assertSame(950.0, RfpRates::forArea('NCR')['total']);
        $this->assertSame('7870.00', $fee->fresh()->total_fee);
    }

    public static function nonEditors(): array
    {
        return [
            [User::ROLE_IT_ADMIN, 'active', 'NCR'],
            [User::ROLE_LTO_ADMIN, 'inactive', 'NCR'],
            [User::ROLE_LTO_SUPERVISOR, 'active', 'NCR'],
            [User::ROLE_LTO_SUPERVISOR, 'inactive', 'NCR'],
            [User::ROLE_LTO_STAFF, 'active', 'NCR'],
            [User::ROLE_DEALERS, 'active', 'NCR'],
            [User::ROLE_DEALERS, 'active', 'SOUTH LUZON'],
            [User::ROLE_DEALERS, 'active', 'SL'],
            [User::ROLE_DEALERS, 'inactive', 'NCR'],
            [User::ROLE_DEALERS, 'inactive', 'SOUTH LUZON'],
            [User::ROLE_GM, 'active', null],
            ['Viewer', 'active', null],
        ];
    }

    public function test_non_gm_record_creation_uses_vehicle_lto_preset_and_area_pnp_misc_instead_of_submitted_fee_overrides(): void
    {
        $this->modelFee()->update(['lto_fee' => 100.25]);
        AreaFeeRate::where('area', 'NCR')->update($this->newAreaFees());
        $this->actingAs($this->user(User::ROLE_LTO_STAFF))->post(route('lto.store'), [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'NEW CUSTOMER', 'cs_no' => 'SERVER-RATES-001',
            'lto_fee' => 99999, 'pnp_fee' => 99999, 'misc_fee' => 99999, 'total_fee' => 1,
            'processor_type' => 'in_house', 'processor_name' => 'AUGUSTO CEASAR CRUZ', 'payment_method' => 'Check',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::first();
        $this->assertSame('100.25', $record->lto_fee);
        $this->assertSame('50.50', $record->pnp_fee);
        $this->assertSame('4.25', $record->misc_fee);
        $this->assertSame('155.00', $record->total_fee);
    }

    public function test_non_gm_spreadsheet_import_uses_vehicle_lto_preset_and_area_pnp_misc_instead_of_fee_columns(): void
    {
        ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'ISABELA', 'lto_fee' => 100.25, 'pnp_fee' => 50.50, 'misc_fee' => 4.25]);
        AreaFeeRate::where('area', 'ISABELA')->update($this->newAreaFees());
        $user = $this->user(User::ROLE_LTO_STAFF);
        $user->update(['brand' => 'HONDA', 'region' => 'ISABELA']);
        $this->actingAs($user)->from(route('lto.index'))->post(route('lto.import'), [
            'file' => $this->spreadsheetImport('ISABELA'),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $record = LtoRecord::first();
        $this->assertSame('ISABELA', $record->region);
        $this->assertSame('100.25', $record->lto_fee);
        $this->assertSame('50.50', $record->pnp_fee);
        $this->assertSame('4.25', $record->misc_fee);
        $this->assertSame('155.00', $record->total_fee);
    }

    private function user(string $role, string $status = 'active', ?string $region = 'NCR'): User
    {
        return User::factory()->create(['role' => $role, 'status' => $status, 'region' => $region]);
    }

    private function feeSupervisor(string $region = 'SOUTH LUZON', string $status = 'active'): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => $status, 'region' => $region]);
    }

    private function newAreaFees(): array
    {
        return ['pnp_fee' => '50.50', 'misc_fee' => '4.25', 'pnp_sop' => '0.00', 'lto_sop' => '0.00'];
    }

    private function newModelFees(): array
    {
        return ['lto_fee' => '100.25'];
    }

    private function modelFee(): ModelFeeReference
    {
        return ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR',
            'lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 670]);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace(['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'EXISTING CUSTOMER', 'cs_no' => (string) Str::uuid(), 'status' => 'Released',
            'lto_fee' => 7000, 'pnp_fee' => 999, 'misc_fee' => 999, 'plate_ending_fee' => 8000], $overrides));
    }

    private function rfpPayload(LtoRecord $record): array
    {
        return ['request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'], 'record_ids' => [$record->id]];
    }

    private function spreadsheetImport(string $area): UploadedFile
    {
        $headings = array_fill(0, 28, '');
        foreach ([1 => 'Branch', 3 => 'Region', 7 => 'Brand', 8 => 'Model', 9 => 'Customer', 10 => 'CS Number', 13 => 'LTO Fee', 14 => 'PNP Fee', 15 => 'Misc Fee', 16 => 'Total', 27 => 'Status'] as $index => $heading) {
            $headings[$index] = $heading;
        }
        $rows = [$headings];
        for ($i = 1; $i <= 5; $i++) {
            $row = array_fill(0, 28, '');
            foreach ([1 => 'HONDA ISABELA', 3 => $area, 7 => 'HONDA', 8 => 'CITY', 9 => "IMPORTED CUSTOMER {$i}", 10 => "SERVER-IMPORT-00{$i}", 13 => '99999', 14 => '99999', 15 => '99999', 16 => '1', 27 => 'For Request'] as $index => $value) {
                $row[$index] = $value;
            }
            $rows[] = $row;
        }
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'area-fees-');
        try {
            (new Xlsx($spreadsheet))->save($path);

            return UploadedFile::fake()->createWithContent('area-fees.xlsx', file_get_contents($path));
        } finally {
            $spreadsheet->disconnectWorksheets();
            unlink($path);
        }
    }
}
