<?php

namespace Tests\Feature;

use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\ThirdPartyFeeSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ThirdPartyFeePresetsTest extends TestCase
{
    use RefreshDatabase;

    private ModelFeeReference $reference;

    protected function setUp(): void
    {
        parent::setUp();
        RfpRates::ensureModelFeeReferences();
        app(FeeTemplateImportExportService::class)->ensureDefaultPayees();
        FeePayee::create(['area' => 'NCR', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'ABC PH', 'sort_order' => 99]);
        $this->reference = ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->where('region', 'NCR')->firstOrFail();
        ThirdPartyFeeSchedule::save($this->reference, 'REHISTRO PH', ['lto_fee' => 8000, 'service_fee' => 1399, 'convenience_fee' => 60]);
        ThirdPartyFeeSchedule::save($this->reference, 'ABC PH', ['lto_fee' => 9000, 'service_fee' => 2000, 'convenience_fee' => 95]);
    }

    public function test_payee_filter_selects_provider_channel_and_only_areas_served_by_that_provider(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $response = $this->actingAs($admin)->get(route('fees.index', [
            'brand' => 'HONDA', 'model' => 'CITY', 'payee' => FeePayee::CHANNEL_THIRD_PARTY.'|ABC PH', 'rate_channel' => 'lto', 'rate_third_party' => 'REHISTRO PH',
        ]))->assertOk()->assertViewHas('selectedRateChannel', 'third_party')->assertViewHas('selectedThirdPartyPayee', 'ABC PH');
        $response->assertViewHas('fees', fn ($fees) => $fees->count() === 1 && $fees->first()->id === $this->reference->id);
        $response->assertDontSee('fee-table-channel-pill')->assertDontSee('data-preset-tp-pnp', false);
        $this->assertStringContainsString('9,000.00', $response->getContent());
    }

    public function test_editing_abc_schedule_preserves_the_other_provider_and_in_house_rates(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $originalLto = $this->reference->lto_fee;
        $this->actingAs($admin)->patch(route('fees.update', $this->reference), [
            'channel' => 'third_party', 'third_party_payee' => 'ABC PH', 'third_party_lto_fee' => '9100',
            'service_fee' => '0', 'third_party_convenience_fee' => '0',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->reference->refresh();
        $abc = ThirdPartyFeeSchedule::forReference($this->reference, 'ABC PH');
        $this->assertSame(9100.0, $abc['lto_fee']);
        $this->assertSame(0.0, $abc['service_fee']);
        $this->assertSame(0.0, $abc['convenience_fee']);
        $this->assertSame(8000.0, ThirdPartyFeeSchedule::forReference($this->reference, 'REHISTRO PH')['lto_fee']);
        $this->assertSame($originalLto, $this->reference->lto_fee);
    }

    public function test_export_import_keeps_different_provider_amounts_separate(): void
    {
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $sheet = $book->getSheetByName('ABC PH SERV FEE');
        $this->assertNotNull($sheet);
        $target = null;
        for ($row = 4; $row <= $sheet->getHighestDataRow(); $row++) {
            if (strtoupper(trim((string) $sheet->getCell('B'.$row)->getValue())) === 'NCR') {
                $target = $row;
                break;
            }
        }
        $this->assertNotNull($target);
        $this->assertSame(['REGION', 'SERVICE FEE', 'CONVENIENCE FEE'], $sheet->rangeToArray('B3:D3')[0]);
        $this->assertSame(2000.0, (float) $sheet->getCell('C'.$target)->getValue());
        $this->assertSame(95.0, (float) $sheet->getCell('D'.$target)->getValue());
        $sheet->setCellValue('C'.$target, 2200);
        $sheet->setCellValue('D'.$target, 0);
        $path = tempnam(sys_get_temp_dir(), 'provider-fees-');
        try {
            (new Xlsx($book))->save($path);
            $preview = $service->verifyAndPreview(new UploadedFile($path, 'Fees.xlsx', null, null, true));
            $changes = array_values(array_filter($preview['changes'], fn ($change) => ($change['kind'] ?? '') === 'third_party_rate' && ($change['payload']['payee_name'] ?? '') === 'ABC PH'));
            $this->assertCount(2, $changes);
            $service->applyChanges($changes);
        } finally {
            @unlink($path);
            $book->disconnectWorksheets();
        }
        $this->reference->refresh();
        $abcSchedule = ThirdPartyFeeSchedule::forReference($this->reference, 'ABC PH');
        $this->assertArrayNotHasKey('pnp_fee', $abcSchedule);
        $this->assertSame(2200.0, $abcSchedule['service_fee']);
        $this->assertSame(0.0, $abcSchedule['convenience_fee']);
        $rphSchedule = ThirdPartyFeeSchedule::forReference($this->reference, 'REHISTRO PH');
        $this->assertSame(1399.0, $rphSchedule['service_fee']);
        $this->assertSame(60.0, $rphSchedule['convenience_fee']);
        $state = $service->buildSystemState('HONDA', 'NCR');
        $this->assertSame(2200.0, $state['tp_providers']['ABC PH']['rates']['NCR']['service_fee']);
    }

    public function test_registration_presets_can_be_overridden_and_survive_preview_and_submission(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $unit = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'PRESET CUSTOMER', 'cs_no' => 'ABC-PRESET', 'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $staff->id]);
        $composer = $this->actingAs($staff)->withSession(['_old_input' => ['check_pay_to' => 'ABC PH']])->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))
            ->assertOk()->assertSee('data-provider-presets', false)->assertDontSee('name="registration_fees['.$unit->id.'][lto_fee]"', false);
        $dom = new \DOMDocument;
        @$dom->loadHTML($composer->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//input[@data-registration-fee-input="lto_fee"]')->length);
        $this->assertSame(0, $xpath->query('//input[@id="composerServiceFee" or @name="service_fee"]')->length);
        $this->assertSame(0, $xpath->query('//table[@aria-label="Editable registration fee presets"]')->length);
        $payload = [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'registration_plate_request_composer' => '1', 'record_ids' => [$unit->id],
            'brand' => 'HONDA', 'from_region' => 'NCR', 'from_department' => 'LTO NCR Department', 'payment_mode' => 'Check',
            'check_pay_to' => 'ABC PH', 'requested_date' => now()->toDateString(), 'request_series_code' => 'HON NCR '.now()->format('m').' 099 '.now()->format('y'),
            'to_department' => 'Finance Department', 'convenience_fee' => '85', 'service_fee' => '999',
            'registration_fees' => [$unit->id => ['lto_fee' => '9250', 'service_fee' => '2100']],
        ];
        $redirect = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get($redirect->headers->get('Location'))->assertOk()
            ->assertViewHas('availableRecords', fn ($records) => (float) $records->firstWhere('id', $unit->id)->rfp_lto_fee === 9000.0
                && (float) $records->firstWhere('id', $unit->id)->rfp_service_fee === 2000.0)
            ->assertDontSee('name="registration_fees['.$unit->id.'][lto_fee]"', false)
            ->assertDontSee('id="serviceFee"', false);
        $this->post(route('rfp.store'), $payload + ['draft_token' => $query['draft']])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::latest('id')->firstOrFail();
        $this->assertSame(9000.0, (float) $rfp->items->first()->unit_snapshot['lto_fee']);
        $this->assertSame(2000.0, (float) $rfp->items->first()->unit_snapshot['service_fee']);
        $this->assertSame(11085.0, (float) $rfp->items->first()->amount);
        $this->assertSame(11085.0, (float) $rfp->total_amount);
        $this->assertSame(9000.0, ThirdPartyFeeSchedule::forReference($this->reference->fresh(), 'ABC PH')['lto_fee']);
    }

    public function test_registration_rejects_blank_negative_and_fractional_cent_overrides(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $unit = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'VALIDATION CUSTOMER', 'cs_no' => 'ABC-VALIDATION', 'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $staff->id]);
        $this->actingAs($staff);
        foreach (['', '-1', '1.001'] as $amount) {
            $this->post(route('rfp.draft.preview'), [
                'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => [$unit->id],
                'brand' => 'HONDA', 'from_region' => 'NCR', 'payment_mode' => 'Check', 'check_pay_to' => 'ABC PH',
                'requested_date' => now()->toDateString(), 'to_department' => 'Finance Department',
                'request_series_code' => 'HON NCR '.now()->format('m').' 099 '.now()->format('y'),
                'service_fee' => '2000', 'convenience_fee' => '95', 'registration_fees' => [$unit->id => ['lto_fee' => $amount]],
            ])->assertSessionHasErrors('registration_fees.'.$unit->id.'.lto_fee');
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_in_house_fees_are_hidden_and_submitted_overrides_cannot_change_the_schedule(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $unit = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'IN HOUSE CUSTOMER', 'cs_no' => 'IN-HOUSE-FIXED', 'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $staff->id]);
        $payee = RfpRates::ltoPayeeFor('NCR', 'HONDA', 'CITY');
        $response = $this->actingAs($staff)->withSession(['_old_input' => ['check_pay_to' => $payee]])
            ->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//table[@aria-label="Editable registration fee presets"]')->length);
        $this->assertSame(0, $xpath->query('//th[contains(., "Vehicle / CS number")]')->length);
        $this->assertSame(0, $xpath->query('//input[@data-registration-fee-input="lto_fee"]')->length);
        $expected = RfpRates::feeBreakdownFor($unit, LtoRequestWorkflow::REGISTRATION, 'Gateway Liason');
        $override = ['lto_fee' => 1, 'pnp_fee' => 1, 'misc_fee' => 1, 'pnp_sop' => 1, 'lto_sop' => 1, 'service_fee' => 1];
        $this->assertSame($expected, RfpRates::feeBreakdownFor($unit, LtoRequestWorkflow::REGISTRATION, 'Gateway Liason', null, $payee, $override));
        $this->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => [$unit->id], 'brand' => 'HONDA',
            'from_region' => 'NCR', 'payment_mode' => 'Check', 'check_pay_to' => $payee,
            'registration_fees' => [$unit->id => $override],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::latest('id')->firstOrFail();
        $this->assertSame($expected['lto_fee'], (float) $rfp->items->first()->unit_snapshot['lto_fee']);
        $this->assertSame($expected['total'], (float) $rfp->total_amount);
    }
}
