<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RegistrationDocumentText;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AreaPresetRegistrationFeesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 1000,
            'pnp_fee' => 888, 'misc_fee' => 777, 'service_fee' => 999, 'convenience_fee' => 60,
            'use_model_fees' => true,
        ]);
        AreaFeeRate::where('area', 'NCR')->update(['pnp_fee' => 25.25, 'misc_fee' => 10.50, 'pnp_sop' => 0, 'lto_sop' => 0, 'lto_convenience_fee' => 0]);
        AreaFeeRate::where('area', 'CEBU')->update(['pnp_fee' => 30.75, 'misc_fee' => 20.25, 'pnp_sop' => 0, 'lto_sop' => 0, 'lto_convenience_fee' => 0]);
    }

    public function test_model_fee_table_shows_channel_presets_and_supports_lto_and_third_party_editing(): void
    {
        $this->actingAs($this->user(User::ROLE_LTO_ADMIN));
        $html = $this->get(route('fees.index', ['brand' => 'HONDA', 'search' => 'CITY']))->assertOk()->getContent();
        $xpath = $this->xpath($html);
        $this->assertSame(0, $xpath->query('//div[contains(@class,"area-fee-card") and contains(@class,"area-fee-card-horizontal")]')->length);
        $this->assertSame(1, $xpath->query('//label[@for="feeSearch" and normalize-space()="Search model"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="feeModel" and not(@disabled)]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="feePayee"]/optgroup[@label="IN HOUSE"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="feePayee"]/optgroup[@label="3rd Party"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="lto" and text()="PNP"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="lto" and text()="MISC"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="lto" and text()="PNP(SOP)"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="lto" and text()="LTO(SOP)"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="lto" and text()="CONVENIENCE"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class,"gls-table")]//th[@data-col-channel="third_party" and text()="SERVICE FEE"]')->length);

        $row = '//table[contains(@class,"gls-table")]/tbody/tr[td[2]="CITY"]';
        $this->assertSame('₱25.25', trim($xpath->evaluate('string('.$row.'/td[@data-preset-pnp])')));
        $this->assertSame('₱10.50', trim($xpath->evaluate('string('.$row.'/td[@data-preset-misc])')));
        $this->assertSame('₱0.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-pnp-sop])')));
        $this->assertSame('₱0.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-lto-sop])')));
        $this->assertSame('₱0.00', trim($xpath->evaluate('string('.$row.'/td[@data-preset-lto-conv])')));
        $this->assertSame('₱1,035.75', trim($xpath->evaluate('string('.$row.'//strong[@data-preset-total])')));

        $tpHtml = $this->get(route('fees.index', ['brand' => 'HONDA', 'search' => 'CITY', 'rate_channel' => 'third_party']))->assertOk()->getContent();
        $tpXpath = $this->xpath($tpHtml);
        $this->assertSame('REHISTRO PH', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-payee])')));
        $this->assertSame('', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-tp-pnp])')));
        $this->assertSame('₱1,399.00', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-tp-service])')));
        $this->assertSame('₱60.00', trim($tpXpath->evaluate('string('.$row.'/td[@data-preset-tp-conv])')));
        $this->assertSame('₱2,459.00', trim($tpXpath->evaluate('string('.$row.'//strong[@data-preset-total])')));

        $fee = ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->firstOrFail();
        foreach (['pnp_fee', 'misc_fee', 'service_fee'] as $field) {
            $this->patch(route('fees.update', $fee), ['lto_fee' => 1100, $field => 1])->assertSessionHasErrors($field);
        }
        $this->flushSession();
        $this->patch(route('fees.update', $fee), ['lto_fee' => 1100, 'convenience_fee' => 50])->assertSessionHasNoErrors();
        $this->assertSame('1185.75', $fee->fresh()->total_fee);
    }

    public function test_lto_admin_can_filter_by_brand_model_area_search_and_database_payee(): void
    {
        $user = $this->user(User::ROLE_LTO_ADMIN);
        FeePayee::create([
            'area' => 'NCR', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'FILTER IN HOUSE PAYEE',
        ]);
        FeePayee::create([
            'area' => 'NCR', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'FILTER THIRD PARTY PAYEE',
        ]);
        ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->update([
            'lto_payee' => 'FILTER IN HOUSE PAYEE',
            'third_party_payee' => 'FILTER THIRD PARTY PAYEE',
        ]);
        ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CIVIC', 'region' => 'NCR', 'lto_fee' => 1000,
            'pnp_fee' => 888, 'misc_fee' => 777, 'service_fee' => 999, 'convenience_fee' => 60,
        ]);

        $filters = [
            'brand' => 'HONDA',
            'model' => 'CITY',
            'region' => 'NCR',
            'search' => 'CI',
            'payee' => FeePayee::CHANNEL_LTO.'|FILTER IN HOUSE PAYEE',
        ];
        $this->actingAs($user)->get(route('fees.index', $filters))
            ->assertOk()
            ->assertViewHas('fees', fn ($fees) => $fees->total() === 1 && $fees->first()->model === 'CITY');

        $filters['payee'] = FeePayee::CHANNEL_THIRD_PARTY.'|FILTER THIRD PARTY PAYEE';
        $this->get(route('fees.index', $filters))
            ->assertOk()
            ->assertViewHas('fees', fn ($fees) => $fees->total() === 1 && $fees->first()->model === 'CITY');

        $this->get(route('fees.index', ['model' => 'CITY']))
            ->assertRedirect()
            ->assertSessionHasErrors('model');
    }

    public function test_area_alias_lookup_and_vehicle_creation_ignore_model_pnp_misc_and_service(): void
    {
        $this->actingAs($this->user(User::ROLE_LTO_STAFF, 'CEBU'));
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'CEB']))
            ->assertOk()->assertJson([
                'lto_fee' => 1000, 'pnp_fee' => 30.75, 'misc_fee' => 20.25,
                'convenience_fee' => 0, 'service_fee' => 0, 'total_fee' => 1051,
            ]);

        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()->andReturn(
            "OFFICIAL RECEIPT\nRECEIVED FROM: AREA PRESET CUSTOMER\nMV FILE NO.: AREAPRESETCREATE\n",
            "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: AREA PRESET CUSTOMER\nENGINE NO.: AREA-ENGINE\nCHASSIS NO.: AREA-CHASSIS\nMV FILE NO.: AREAPRESETCREATE\n"
        );
        $token = $this->postJson(route('lto.manual-document.extract'), [
            'official_receipt' => UploadedFile::fake()->createWithContent('OR.pdf', '%PDF-1.4'),
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('CR.pdf', '%PDF-1.4'),
        ])->assertOk()->assertJsonPath('matched', true)->json('token');

        $this->post(route('lto.store'), [
            'brand' => 'HONDA', 'branch' => 'HONDA CEBU CITY', 'region' => 'CEBU', 'model' => 'CITY',
            'customer' => 'AREA PRESET CUSTOMER', 'cs_no' => 'AREAPRESETCREATE',
            'business_unit' => 'HONDA CEBU CITY',
            'bu' => 'H001', 'site' => 'H001-Vehicle', 'release_date' => '2026-11-13',
            'color' => 'WHITE', 'engine_no' => 'AREA-ENGINE', 'chassis_no' => 'AREA-CHASSIS',
            'financing_company' => 'N/A', 'outstanding_balance' => '0.00', 'transmittal_type' => 'Cash',
            'document_token' => $token, 'entry_reviewed' => '1',
            'pnp_fee' => 1, 'misc_fee' => 2, 'service_fee' => 9999,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $record = LtoRecord::sole();
        $this->assertSame('30.75', $record->pnp_fee);
        $this->assertSame('20.25', $record->misc_fee);
        $this->assertSame('0.00', $record->service_fee);
        $this->assertSame('1051.00', $record->total_fee);
    }

    #[DataProvider('preparers')]
    public function test_manual_service_and_area_presets_survive_table_draft_preview_and_submission(string $role): void
    {
        $user = $this->user($role);
        $this->actingAs($user);
        $units = [$this->record($user), $this->record($user)];
        $html = $this->get(route('lto.index', ['compose_type' => 'registration', 'record_ids' => array_map(fn ($unit) => $unit->id, $units)]))
            ->assertOk()->getContent();
        $this->assertSame(0, $this->xpath($html)->query('//input[@id="composerServiceFee" or @name="service_fee"]')->length);
        $this->assertSame(0, $this->xpath($html)->query('//*[@id="composerSeriesHint"]')->length);

        $payload = array_merge($this->payload($units), ['check_pay_to' => 'REHISTRO PH', 'convenience_fee' => '60.00', 'service_fee' => '123.45', 'pnp_fee' => 9999, 'misc_fee' => 9999]);
        $response = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $preview = $this->get(route('rfp.create', ['draft' => $query['draft']]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => ! array_key_exists('service_fee', $draft))->getContent();
        $xpath = $this->xpath($preview);
        $this->assertSame(0, $xpath->query('//input[@id="serviceFee" or @name="service_fee"]')->length);
        foreach ($units as $unit) {
            $box = '//input[@class="unit-checkbox" and @value="'.$unit->id.'"]';
            $this->assertSame('0', $xpath->evaluate('string('.$box.'/@data-pnp)'));
            $this->assertSame('0', $xpath->evaluate('string('.$box.'/@data-misc)'));
            $this->assertSame(1399.0, (float) $xpath->evaluate('string('.$box.'/@data-service)'));
            $this->assertSame(2459.0, (float) $xpath->evaluate('string('.$box.'/@data-amount)'));
        }
        $this->post(route('rfp.store'), $payload + ['draft_token' => $query['draft']])->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame('4918.00', $rfp->total_amount);
        $this->assertSame(1399.0, (float) $rfp->rate_snapshot['service_fee']);
        foreach ($rfp->items as $item) {
            $this->assertSame('2459.00', $item->amount);
            $this->assertSame(1399.0, (float) $item->unit_snapshot['service_fee']);
            $this->assertSame(60.0, (float) $item->unit_snapshot['convenience_fee']);
            $this->assertSame('1399.00', $item->record->service_fee);
            $this->assertSame('60.00', $item->record->convenience_fee);
        }

        // Updating presets affects future requests, while ongoing requested RFPs keep their previous fees.
        $this->actingAs($this->user(User::ROLE_LTO_ADMIN))->patch(route('fees.area.update', 'NCR'), ['pnp_fee' => 50, 'misc_fee' => 20, 'convenience_fee' => 60, 'service_fee' => 1550])
            ->assertSessionHasNoErrors();
        $this->assertSame('1399.00', $units[0]->fresh()->service_fee);
        $this->assertSame('2459.00', $units[0]->fresh()->total_fee);
        $this->assertSame('4918.00', $rfp->fresh()->total_amount);
        $this->assertSame(0.0, (float) $rfp->items()->first()->unit_snapshot['pnp_fee']);
    }

    public static function preparers(): array
    {
        return [[User::ROLE_LTO_STAFF], [User::ROLE_LTO_SUPERVISOR]];
    }

    #[DataProvider('invalidServiceFees')]
    public function test_service_fee_validation_rejects_invalid_drafts_and_submissions(mixed $value): void
    {
        $user = $this->user(User::ROLE_LTO_STAFF);
        $this->actingAs($user);
        $unit = $this->record($user);
        $payload = array_merge($this->payload([$unit]), ['check_pay_to' => 'REHISTRO PH', 'convenience_fee' => '60.00', 'service_fee' => $value]);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $rfp = PaymentRequest::sole();
        $this->assertSame(1399.0, (float) $rfp->rate_snapshot['service_fee']);
        $this->assertSame('1399.00', $unit->fresh()->service_fee);
    }

    public static function invalidServiceFees(): array
    {
        return [[-1], ['1.001'], ['100000000'], [['bad']], ['abc']];
    }

    public function test_missing_service_defaults_to_zero_and_ajax_rows_use_the_area_preset(): void
    {
        $user = $this->user(User::ROLE_LTO_STAFF);
        $this->actingAs($user);
        $unit = $this->record($user);
        $unit->update(['service_fee' => 999]);
        $ajax = $this->getJson(route('rfp.create', ['brand' => 'HONDA', 'region' => 'NCR', 'record_ids' => [$unit->id], 'service_fee' => '12.34', 'check_pay_to' => 'AUGUSTO CEASAR CRUZ']))->assertOk();
        $xpath = $this->xpath($ajax->json('units_html'));
        $this->assertSame(1035.75, (float) $xpath->evaluate('string(//input[@class="unit-checkbox"]/@data-amount)'));
        $this->post(route('rfp.store'), $this->payload([$unit]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('0.00', $unit->fresh()->service_fee);
        $this->assertSame('1035.75', PaymentRequest::sole()->total_amount);
    }

    private function user(string $role, string $area = 'NCR'): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'region' => $area]);
    }

    private function record(?User $creator = null): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
            'customer' => 'AREA PRESET CUSTOMER', 'cs_no' => Str::uuid(), 'status' => 'Encoded',
            'pnp_fee' => 9999, 'misc_fee' => 9999,
            'created_by' => $creator?->id ?? auth()->id(),
        ]);
    }

    private function payload(array $units): array
    {
        return [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'record_ids' => array_map(fn ($unit) => $unit->id, $units), 'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::liaisonPayees()[0], 'requested_date' => '2026-10-24',
            'request_series_code' => 'Hon NCR 10 099 26', 'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }
}
