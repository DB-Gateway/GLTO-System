<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\FeeModelAlias;
use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RegistrationDocumentText;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleLtoCosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VehicleLtoCostingTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('variants')]
    public function test_existing_model_names_resolve_to_the_correct_workbook_price(string $brand, string $model, ?float $expected): void
    {
        $this->assertSame($expected, VehicleLtoCosting::fee($brand, $model));
        if ($expected !== null) {
            $this->assertSame($expected, RfpRates::defaultModelLtoFee($brand, $model));
        }
    }

    public static function variants(): array
    {
        return [
            ['HONDA', 'CITY 1.5 RS CVT', 5817.0],
            ['HONDA', 'BR-V 1.5 S CVT', 7917.0],
            ['HONDA', 'BR-V 1.5 V CVT', null],
            ['HONDA', 'CIVIC 2.0 RS e:HEV CVT', 9690.0],
            ['HONDA', 'CIVIC 1.5 RS CVT', 11817.0],
            ['HONDA', 'CR-V 2.0 RS e:HEV E-CVT', 6375.0],
            ['HONDA', 'CR-V 1.5 V CVT', 7917.0],
            ['HONDA', 'HR-V 1.5 S CVT', 7917.0],
            ['HONDA', 'HR-V 1.5 e:HEV RS CVT', 6375.0],
            ['HONDA', 'ACCORD', null],
            ['HYUNDAI', 'Santa Fe 2.5T Calligraphy AWD 8DCT', 7917.18],
            ['HYUNDAI', 'Santa Fe 1.6T HEV Calligraphy 6AT AWD', 6375.0],
            ['HYUNDAI', 'IONIQ 6 EV GLS', 18710.0],
            ['HYUNDAI', 'IONIQ 6 EV', 6375.0],
            ['HYUNDAI', 'ionic 6 EV GLS 18689.18', 18710.0],
            ['HYUNDAI', 'H-100 2.5 GL w/ A/C', 7497.18],
            ['GEELY', 'Geely Emgrand 1.5L Premium AT', 11817.0],
            ['GEELY', 'Geely Coolray 1.5T SE DCT', 7917.18],
            ['GEELY', 'Geely EX5 EM-I Pro', 6375.0],
            ['GEELY', 'Geely EX5 Max EV', 5850.0],
            ['MG', 'MG 3 CVT COM', 9690.0],
            ['MG', 'MG 5 1.5L NA Gas CVT Core', 11817.18],
            ['MG', 'MG5 1.5L AT Core Gas', 11817.18],
            ['MG', 'MG GT 1.5T Gas AT Sport', 11817.18],
            ['MG', 'MG G50 PLUS LUX', 6510.0],
            ['MG', 'MG G50 AT PHEV', 5610.0],
            ['MG', 'MG ZS 1.5L HYBRID+', 6375.0],
            ['MG', 'MGZS 1.5NA 4AT Style Gas', 7917.18],
            ['MG', 'MG HS AT HYBRID+ LUX', 6375.0],
            ['MG', 'MG HS AT PHEV', 6375.0],
            ['MG', 'MG4 URBAN FULL EV', 8070.0],
            ['MG', 'MG 4 X POWER', null],
            ['MG', 'MG 50', null],
            ['KIA', 'Kia Carnival 2.2D SX 8AT', null],
            ['KIA', 'Kia Carnival 1.6T HEV', 6375.0],
            ['KIA', 'Kia Sorento 1.6T HEV SX AWD', 6375.0],
            ['SUZUKI', 'SUZUKI S-PRESSO GL AGS', 5310.0],
            ['SUZUKI', 'Suzuki Ertiga Hybrid GLX 1.5L AT', 5610.0],
            ['SUZUKI', 'SWIFT', null],
            ['CHANGAN', 'Changan Alsvin 1.5L Platinum DCT', 5310.0],
            ['CHANGAN', 'Geely Coolray 1.5T SE DCT', null],
            ['OMODA & JAECOO', 'Jaecoo EJ6 EV AWD', 5340.0],
            ['OMODA & JAECOO', 'Jaecoo J7 1.6T AWD DCT', 6375.0],
            ['BAIC', 'B60 BEAUMONT HYBRID', 6375.0],
            ['BAIC', 'B60E BEAUMONT REV', 5850.0],
            ['MITSUBISHI', 'MIRAGE G4 GLS 1.2G CVT 2026 (A13RXT-072)', 5817.18],
        ];
    }

    public function test_import_updates_full_breakdowns_in_all_matching_regions_and_is_idempotent(): void
    {
        Storage::fake('local');
        $ncr = ModelFeeReference::create(['brand' => 'MG', 'model' => 'MG G50 PLUS LUX', 'region' => 'NCR', 'lto_fee' => 7618.18, 'pnp_fee' => 123, 'misc_fee' => 45]);
        $cebu = ModelFeeReference::create(['brand' => 'MG', 'model' => 'MG G50 PLUS LUX', 'region' => 'CEBU', 'lto_fee' => 7618.18, 'pnp_fee' => 234, 'misc_fee' => 56]);
        $missing = ModelFeeReference::create(['brand' => 'SUZUKI', 'model' => 'SWIFT', 'region' => 'NCR', 'lto_fee' => 4500, 'pnp_fee' => 200, 'misc_fee' => 150]);
        $unlisted = ModelFeeReference::create(['brand' => 'NISSAN', 'model' => 'PATROL', 'region' => 'NCR', 'lto_fee' => 9022]);
        $record = LtoRecord::create(['brand' => 'MG', 'model' => 'MG G50 PLUS LUX', 'region' => 'NCR', 'customer' => 'Costing Test', 'cs_no' => 'COSTING-001', 'lto_fee' => 7618.18]);
        $areas = AreaFeeRate::all()->toArray();
        $records = $record->fresh()->toArray();

        $this->artisan('fees:import-costing --dry-run')->assertSuccessful();
        $this->assertDatabaseCount('model_fee_references', 4);
        $this->assertSame('7618.18', $ncr->fresh()->lto_fee);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->artisan('fees:import-costing')->assertSuccessful();
        $this->assertSame('6510.00', $ncr->fresh()->lto_fee);
        $this->assertSame('200.00', $ncr->fresh()->pnp_fee);
        $this->assertSame('750.00', $ncr->fresh()->misc_fee);
        $this->assertSame('60.00', $ncr->fresh()->convenience_fee);
        $this->assertSame('0.00', $ncr->fresh()->service_fee);
        $this->assertTrue($ncr->fresh()->use_model_fees);
        $this->assertSame('7520.00', $ncr->fresh()->total_fee);
        $this->assertSame('7520.00', $cebu->fresh()->total_fee);
        $this->assertSame('4500.00', $missing->fresh()->lto_fee);
        $this->assertSame('9022.00', $unlisted->fresh()->lto_fee);
        $this->assertSame($records, $record->fresh()->toArray());
        $this->assertSame($areas, AreaFeeRate::all()->toArray());
        $this->assertCount(1, Storage::disk('local')->allFiles('fee-costing-backups'));
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'BAIC', 'model' => 'X55 VERVE SPORT', 'lto_fee' => 7917.18]);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'CHANGAN', 'model' => 'ALSVIN', 'lto_fee' => 5310.00]);
        $this->assertSame([], VehicleLtoCosting::plan(overwrite: true));
        $count = ModelFeeReference::count();
        $this->artisan('fees:import-costing')->assertSuccessful();
        $this->assertSame($count, ModelFeeReference::count());
    }

    public function test_page_initialization_keeps_manual_rates_and_new_variants_use_canonical_presets(): void
    {
        RfpRates::ensureModelFeeReferences();
        $fee = ModelFeeReference::where('brand', 'BAIC')->where('model', 'X55 VERVE SPORT')->firstOrFail();
        $fee->update(['lto_fee' => 1234.56]);
        RfpRates::ensureModelFeeReferences();
        $this->assertSame('1234.56', $fee->fresh()->lto_fee);
        FeeModelAlias::create(['brand' => 'BAIC', 'model' => $fee->model, 'description' => 'X55 VERVE SPORT AT']);
        $this->assertSame(1234.56, RfpRates::ltoFeeForVehicle('BAIC', 'X55 VERVE SPORT AT', 'CEBU'));
        $fee->update(['lto_fee' => 0]);
        $this->assertSame(0.0, RfpRates::ltoFeeForVehicle('BAIC', 'X55 VERVE SPORT AT', 'NCR'));
        $this->assertContains('BAIC', LtoReferenceOption::optionsFor('brand')->all());
        $this->assertSame(1, count(VehicleLtoCosting::missingPrices()));
    }

    public function test_the_fee_page_shows_workbook_sources_missing_prices_and_new_brand_filters(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($user)->get(route('fees.index', ['brand' => 'BAIC']))
            ->assertOk()->assertSee('BAIC')
            ->assertSee('X55 VERVE SPORT')
            ->assertSee('CONVENIENCE')->assertDontSee('<th>Service</th>', false)->assertSee('8,927.18');
    }

    public function test_model_lookup_never_uses_another_brands_rate(): void
    {
        ModelFeeReference::create(['brand' => 'GEELY', 'model' => 'SHARED MODEL', 'region' => 'NCR', 'lto_fee' => 99999]);
        $this->assertSame(4321.0, RfpRates::ltoFeeForVehicle('CHANGAN', 'SHARED MODEL', 'NCR', 4321.0));
    }

    #[DataProvider('fullBreakdowns')]
    public function test_model_lto_and_convenience_are_combined_with_area_presets(string $brand, string $model, string $area, array $expected): void
    {
        RfpRates::ensureModelFeeReferences();
        $source = VehicleLtoCosting::match($brand, $model);
        if ($source && VehicleFeeCatalog::canonicalKey($source['model']) !== VehicleFeeCatalog::canonicalKey($model)) {
            FeeModelAlias::firstOrCreate(['brand' => $brand, 'normalized_description' => VehicleFeeCatalog::canonicalKey($model)],
                ['model' => $source['model'], 'description' => $model]);
        }
        $this->assertSame($expected, RfpRates::feesForVehicle($brand, $model, $area));
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => $area]);
        $this->actingAs($user)->getJson(route('fees.lookup', ['brand' => $brand, 'model' => $model, 'region' => $area]))
            ->assertOk()->assertJson(['success' => true, ...array_intersect_key($expected, array_flip(RfpRates::FEE_FIELDS)), 'total_fee' => $expected['total']]);
    }

    public static function fullBreakdowns(): array
    {
        $standard = fn (float $lto, float $misc = 150.0, float $pnp = 200.0, float $pnpSop = 150.0, float $ltoSop = 450.0) => ['lto_fee' => $lto, 'pnp_fee' => $pnp, 'misc_fee' => $misc, 'pnp_sop' => $pnpSop, 'lto_sop' => $ltoSop, 'convenience_fee' => 60.0, 'service_fee' => 0.0, 'total' => round($lto + $pnp + $misc + $pnpSop + $ltoSop + 60, 2)];

        return [
            ['MITSUBISHI', 'MIRAGE G4 GLS 1.2G CVT 2026 (A13RXT-072)', 'NCR', $standard(5817.18)],
            ['HONDA', 'CITY 1.5 RS CVT', 'NCR', $standard(5817.0)],
            ['HONDA', 'CIVIC 2.0 RS e:HEV CVT', 'CEBU', $standard(9690.0, 280.0, 200.0, 220.0, 300.0)],
            ['MG', 'MG G50 PLUS LUX', 'NCR', $standard(6510.0)],
            ['MG', 'MG ZS 1.5L HYBRID+', 'CEBU', $standard(6375.0, 280.0, 200.0, 220.0, 300.0)],
            ['MG', 'MG G50 PLUS LUX', 'NORTH LUZON', $standard(6510.0, 0.0, 200.0, 200.0, 500.0)],
            ['GEELY', 'Geely Coolray 1.5T SE DCT', 'NORTH LUZON', $standard(7917.18, 0.0, 200.0, 200.0, 500.0)],
            ['GEELY', 'Geely Emgrand 1.5L Premium AT', 'NCR', $standard(11817.0)],
            ['HYUNDAI', 'IONIQ 6 EV GLS', 'NCR', $standard(18710.0)],
            ['SUZUKI', 'SUZUKI S-PRESSO GL AGS', 'NCR', $standard(5310.0)],
            ['BAIC', 'B80 WAGON SPECIAL EDITION', 'NCR', $standard(8100.0)],
        ];
    }

    public function test_area_edits_override_workbook_pnp_misc_and_model_editor_only_changes_lto_and_convenience(): void
    {
        RfpRates::ensureModelFeeReferences();
        $fee = ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->where('region', 'NCR')->firstOrFail();
        $editor = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($editor)->patch(route('fees.area.update', 'NCR'), ['pnp_fee' => 999, 'misc_fee' => 999])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('8475.00', $fee->fresh()->total_fee);
        $this->assertSame(8475.0, RfpRates::feesForVehicle('HONDA', 'CITY', 'NCR')['total']);

        $this->patch(route('fees.update', $fee), ['channel' => 'lto', 'lto_fee' => 5817, 'pnp_fee' => 999, 'misc_fee' => 999,
            'pnp_sop' => 150, 'lto_sop' => 450, 'lto_convenience_fee' => 80.25, 'total_fee' => 1])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('8495.25', $fee->fresh()->total_fee);
        $this->assertSame(8495.25, RfpRates::feesForVehicle('HONDA', 'CITY', 'NCR')['total']);
        $this->patch(route('fees.update', $fee), ['lto_fee' => 5817, 'convenience_fee' => '-1', 'service_fee' => '1.001'])
            ->assertSessionHasErrors(['convenience_fee', 'service_fee']);
    }

    public function test_new_request_snapshots_and_descriptions_include_the_full_workbook_breakdown(): void
    {
        RfpRates::ensureModelFeeReferences();
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'CITY', 'description' => 'CITY 1.5 RS CVT']);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create(['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT', 'customer' => 'FULL FEE TEST', 'cs_no' => 'FULL-FEE-001', 'status' => 'Released', 'lto_fee' => 5817.18, 'created_by' => $staff->id]);
        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'REHISTRO PH', 'record_ids' => [$record->id],
            'processing_channel' => 'Rehistro PH', 'service_fee' => '123.45', 'convenience_fee' => '60.00',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame('7276.00', $rfp->total_amount);
        $this->assertSame(60.0, (float) $rfp->rate_snapshot['convenience_fee']);
        $this->assertSame(1399.0, (float) $rfp->rate_snapshot['service_fee']);
        $this->assertSame('7276.00', $record->fresh()->total_fee);
        $this->assertStringContainsString('Convenience 60.00; Service 1,399.00', $rfp->items()->sole()->item_description);
        $saved = $rfp->toArray();
        $fee = ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->where('region', 'NCR')->firstOrFail();
        $fee->update(['service_fee' => 9999]);
        $this->assertSame($saved, $rfp->fresh()->toArray());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Convenience')->assertSee('Service')->assertSee('7,276.00');
        $export = $this->get(route('rfp.export', $rfp))->assertOk()->assertHeader('content-type', 'application/pdf');
        $path = tempnam(sys_get_temp_dir(), 'full-costing-rfp-');
        try {
            file_put_contents($path, $export->getContent());
            $draft = app(RfpPdf::class)->parse($path);
        } finally {
            unlink($path);
        }
        $this->assertSame(60.0, (float) $draft['rate_snapshot']['convenience_fee']);
        $this->assertSame(1399.0, (float) $draft['rate_snapshot']['service_fee']);
        $this->assertSame(7276.0, (float) $draft['items'][0]['amount']);
    }

    public function test_new_vehicle_defaults_use_the_full_schedule_and_ignore_submitted_fee_overrides(): void
    {
        RfpRates::ensureModelFeeReferences();
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()
            ->andReturn("OFFICIAL RECEIPT\nRECEIVED FROM: FULL COSTING DEFAULTS\nENGINE NO.: ENGINE001\n",
                "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: FULL COSTING DEFAULTS\nENGINE NO.: ENGINE001\nCHASSIS NO.: CHASSIS001\n");
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $token = $this->actingAs($staff)->postJson(route('lto.manual-document.extract'), [
            'official_receipt' => UploadedFile::fake()->createWithContent('OR.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('CR.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
        ])->assertOk()->json('token');
        $this->actingAs($staff)->post(route('lto.store'), [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY', 'customer' => 'FULL COSTING DEFAULTS', 'cs_no' => 'DEFAULT-FULL-001',
            'bu' => 'H001', 'site' => 'H001-Vehicle', 'release_date' => '2026-11-14', 'color' => 'WHITE',
            'engine_no' => 'ENGINE001', 'chassis_no' => 'CHASSIS001', 'financing_company' => 'N/A', 'business_unit' => 'HONDA MAKATI',
            'outstanding_balance' => '0.00', 'transmittal_type' => 'Cash', 'entry_reviewed' => '1',
            'document_token' => $token,
            'lto_fee' => 1, 'pnp_fee' => 2, 'misc_fee' => 3, 'convenience_fee' => 99999, 'service_fee' => 99999,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $record = LtoRecord::sole();
        $this->assertSame('5817.00', $record->lto_fee);
        $this->assertSame('200.00', $record->pnp_fee);
        $this->assertSame('150.00', $record->misc_fee);
        $this->assertSame('60.00', $record->convenience_fee);
        $this->assertSame('0.00', $record->service_fee);
        $this->assertSame('6827.00', $record->total_fee);
    }
}
