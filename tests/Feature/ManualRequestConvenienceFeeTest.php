<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualRequestConvenienceFeeTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->staff);
        AreaFeeRate::updateOrCreate(['area' => 'NCR'], [
            'lto_fee' => 0, 'pnp_fee' => 200, 'misc_fee' => 150, 'convenience_fee' => 60, 'service_fee' => 1399,
        ]);
        ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 5817,
            'pnp_fee' => 0, 'misc_fee' => 0, 'convenience_fee' => 60, 'service_fee' => 1399, 'use_model_fees' => true,
        ]);
    }

    public function test_registration_fee_survives_draft_preview_and_applies_per_vehicle(): void
    {
        $units = [$this->record(), $this->record()];
        $payload = $this->payload($units, ['check_pay_to' => ' Rehistro PH ', 'convenience_fee' => '1250.5']);
        $token = $this->stage($payload);

        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['convenience_fee'] === '1250.50'
                && $draft['check_pay_to'] === 'REHISTRO PH')
            ->assertViewHas('usesRequestConvenienceFee', true)
            ->assertViewHas('requestConvenienceFee', '1250.50');
        $this->assertDatabaseEmpty('payment_requests');

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])
            ->assertSessionHasNoErrors()->assertSessionMissing('lto_request_drafts.'.$token)->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame('16933.00', $rfp->total_amount);
        $this->assertSame(RfpRates::amountInWords('16933.00'), $rfp->amount_in_words);
        $this->assertSame('vehicle', $rfp->rate_snapshot['convenience_fee_mode']);
        $this->assertSame(1250.5, (float) $rfp->rate_snapshot['convenience_fee']);
        $this->assertSame(16933.0, (float) $rfp->items->sum('amount'));
        foreach ($units as $unit) {
            $this->assertSame('1250.50', $unit->fresh()->convenience_fee);
            $this->assertSame('8466.50', $unit->fresh()->total_fee);
        }
        $this->assertSame('60.00', ModelFeeReference::where('model', 'CITY')->sole()->convenience_fee);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('CONVENIENCE')
            ->assertSee('1,250.50')->assertSee('2,501.00')->assertSee('16,933.00');
    }

    public function test_short_payment_request_adds_the_manual_fee_once_without_changing_the_vehicle_particulars(): void
    {
        $units = [$this->record(), $this->record()];
        $units[0]->update(['service_fee' => 123.45]);
        $source = $this->confirm($units);
        $payload = $this->payload($units, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'convenience_fee' => '75.25',
            'short_payments' => [
                ['item_name' => 'Fees & Penalties', 'amount' => '100.10', 'lto_record_id' => $units[0]->id],
                ['item_name' => 'Plate Ending', 'amount' => '200.20', 'plate_number' => 'ABC 1234', 'lto_record_id' => $units[1]->id],
            ],
        ]);
        $token = $this->stage($payload);

        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => $draft['convenience_fee'] === '75.25');
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token, 'source_rfp_id' => $source->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('75.25', $rfp->convenience_fee);
        $this->assertSame('375.55', $rfp->total_amount);
        $this->assertSame('300.30', number_format((float) $rfp->items->sum('amount'), 2, '.', ''));
        $this->assertSame('100.10', $units[0]->fresh()->short_payment_amount);
        $this->assertSame('200.20', $units[1]->fresh()->short_payment_amount);
        $this->assertSame('123.45', $units[0]->fresh()->service_fee);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('Convenience Fee')
            ->assertSee('75.25')->assertSee('375.55');
    }

    #[DataProvider('validFees')]
    public function test_zero_and_valid_per_vehicle_fees_are_accepted(string $fee): void
    {
        $this->post(route('rfp.store'), $this->payload([$this->record(), $this->record()], ['convenience_fee' => $fee]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $expectedTotal = 14432 + (2 * (float) $fee);
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $rfp->total_amount);
        $this->assertSame(round($expectedTotal, 2), round((float) $rfp->items->sum('amount'), 2));
    }

    public static function validFees(): array
    {
        return ['zero' => ['0'], 'high per vehicle fee' => ['500000.99']];
    }

    #[DataProvider('invalidFees')]
    public function test_invalid_fees_are_rejected_by_preview_and_save(mixed $fee): void
    {
        $payload = $this->payload([$this->record()], ['convenience_fee' => $fee]);
        foreach (['rfp.draft.preview', 'rfp.store'] as $route) {
            $this->post(route($route), $payload)->assertSessionHasErrors('convenience_fee');
        }
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function invalidFees(): array
    {
        return [
            'blank' => [''], 'negative' => ['-0.01'], 'above maximum' => ['100000000'],
            'fractional cents' => ['1.001'], 'text' => ['one hundred'], 'grouped amount' => ['1,000.00'],
            'plus sign' => ['+1.00'], 'scientific notation' => ['1e3'], 'missing whole number' => ['.50'],
            'array' => [['100']],
        ];
    }

    public function test_rehistro_draft_requires_the_fee_both_before_preview_and_at_final_submission(): void
    {
        $payload = $this->payload([$this->record()]);
        $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasErrors('convenience_fee');
        $token = $this->stage([...$payload, 'convenience_fee' => '100']);

        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])
            ->assertSessionHasErrors('convenience_fee')->assertSessionHas('lto_request_drafts.'.$token);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_other_payees_ignore_even_invalid_fee_input_in_draft_and_submission(): void
    {
        $payload = $this->payload([$this->record()], [
            'check_pay_to' => RfpRates::liaisonPayees()[0], 'convenience_fee' => ['malformed'],
        ]);
        $token = $this->stage($payload);
        $this->get(route('rfp.create', ['draft' => $token]))->assertOk()
            ->assertViewHas('requestDraft', fn ($draft) => ! array_key_exists('convenience_fee', $draft));
        $this->post(route('rfp.store'), [...$payload, 'draft_token' => $token])->assertSessionHasNoErrors();

        $rfp = PaymentRequest::sole();
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame('6827.00', $rfp->total_amount);
        $this->assertSame('60.00', $rfp->items->sole()->record->convenience_fee);
        $this->assertSame('vehicle', $rfp->rate_snapshot['convenience_fee_mode']);
    }

    public function test_legacy_rehistro_submission_without_the_new_field_keeps_the_existing_preset(): void
    {
        $this->post(route('rfp.store'), $this->payload([$this->record()]))->assertSessionHasNoErrors();

        $rfp = PaymentRequest::sole();
        $this->assertSame('0.00', $rfp->convenience_fee);
        $this->assertSame('7276.00', $rfp->total_amount);
        $this->assertSame('60.00', $rfp->items->sole()->record->convenience_fee);
        $this->assertSame('vehicle', $rfp->rate_snapshot['convenience_fee_mode']);
    }

    private function stage(array $payload): string
    {
        $response = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['draft'];
    }

    private function record(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'CONVENIENCE FEE CUSTOMER', 'cs_no' => Str::uuid(), 'status' => 'Encoded',
            'created_by' => $this->staff->id,
        ]);
    }

    private function payload(array $units, array $overrides = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => array_map(fn ($unit) => $unit->id, $units),
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check', 'check_pay_to' => 'REHISTRO PH',
            'requested_date' => '2026-10-21', 'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
        ], $overrides);
    }

    private function confirm(array $units): PaymentRequest
    {
        $source = PaymentRequest::create([
            'rfp_number' => 'CONFIRMED-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Closed', 'requested_by' => $this->staff->id,
        ]);
        foreach ($units as $unit) {
            $item = $source->items()->create(['lto_record_id' => $unit->id, 'amount' => 800]);
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $item->registrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => $this->staff->id,
                ]);
            }
        }

        return $source;
    }
}
