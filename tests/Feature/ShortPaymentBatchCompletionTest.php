<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShortPaymentBatchCompletionTest extends TestCase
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
    }

    #[DataProvider('shortPaymentBatchSources')]
    public function test_accomplishing_a_short_payment_completes_selected_units_without_particulars(bool $linkSource, string $registrationStatus): void
    {
        [$charged, $companion, $registration] = $this->confirmedUnits();
        $registration->update(['status' => $registrationStatus]);
        $registration->items()->update(['registration_verified_by' => $this->staff->id, 'registration_verified_at' => now()]);
        $payload = $this->payload([$charged, $companion], [
            ['lto_record_id' => $charged->id, 'item_name' => 'MVUC Fees', 'amount' => '125.50'],
            ['lto_record_id' => $charged->id, 'item_name' => 'Penalty Fees', 'amount' => '25.00'],
        ]);
        if ($linkSource) {
            $payload['source_rfp_id'] = $registration->id;
        }
        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $short = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();

        $this->assertSame('150.50', $short->total_amount);
        $this->assertSame([$charged->id, $companion->id], $short->rate_snapshot['short_payment_record_ids']);
        $this->assertCount(2, $short->items);
        $this->assertSame('150.50', $charged->fresh()->short_payment_amount);
        $this->assertSame('0.00', $companion->fresh()->short_payment_amount);
        foreach ([$charged, $companion] as $unit) {
            $this->assertSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $unit->fresh()->status);
        }

        $this->postJson(route('rfp.paid', $short))->assertOk()->assertJson(['display_status' => 'Accomplished']);

        foreach ([$charged, $companion] as $unit) {
            $this->assertSame('Paid', $unit->fresh()->short_payment_status);
            $this->assertSame($registrationStatus === 'Closed' ? 'Closed' : 'Under Registration', $unit->fresh()->status);
            $this->assertSame($this->staff->id, $unit->fresh()->updated_by);
            $this->get(route('lto.index', ['search' => $unit->cs_no]))->assertOk()
                ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $unit->id)?->rfp_status === ($registrationStatus === 'Closed' ? 'CLOSED' : 'Funds Requested'));
        }
        $this->assertSame('0.00', $companion->fresh()->short_payment_amount);
        $this->assertSame($registrationStatus, $registration->fresh()->status);
    }

    public static function shortPaymentBatchSources(): array
    {
        return [
            'linked closed registration' => [true, 'Closed'],
            'registration resolved from vehicles' => [false, 'Closed'],
            'open registration awaiting final sign-off' => [true, 'To be verified'],
        ];
    }

    public function test_accomplishing_an_existing_short_payment_completes_its_companion_without_particulars(): void
    {
        [$charged, $companion, $registration] = $this->confirmedUnits();
        $short = PaymentRequest::create([
            'rfp_number' => 'LEGACY-BATCH-SHORT', 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'request_series_code' => 'Hon NCR 10 098 26', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Approved', 'source_rfp_id' => $registration->id,
            'requested_by' => $this->staff->id, 'total_amount' => 125,
        ]);
        $short->items()->create(['lto_record_id' => $charged->id, 'short_type' => 'MVUC Fees', 'amount' => 125]);
        foreach ([$charged, $companion] as $unit) {
            $unit->update([
                'request_series_code' => $short->request_series_code,
                'status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT,
                'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL,
            ]);
        }

        $this->postJson(route('rfp.paid', $short))->assertOk();

        foreach ([$charged, $companion] as $unit) {
            $this->assertSame('Paid', $unit->fresh()->short_payment_status);
            $this->assertSame('Closed', $unit->fresh()->status);
        }
    }

    public function test_accomplishing_a_short_payment_leaves_a_separate_request_in_the_same_registration_pending(): void
    {
        [$charged, $other, $registration] = $this->confirmedUnits();
        foreach ([$charged, $other] as $index => $unit) {
            $this->post(route('rfp.store'), [
                ...$this->payload([$unit], [['lto_record_id' => $unit->id, 'item_name' => 'MVUC Fees', 'amount' => 125]]),
                'source_rfp_id' => $registration->id,
                'request_series_code' => sprintf('Hon NCR 10 %03d 26', 98 + $index),
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        [$first, $second] = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->orderBy('id')->get();

        $this->postJson(route('rfp.paid', $first))->assertOk();

        $this->assertSame('Closed', $charged->fresh()->status);
        $this->assertSame('Paid', $charged->fresh()->short_payment_status);
        $this->assertSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $other->fresh()->status);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $other->fresh()->short_payment_status);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $second->fresh()->status);
        $this->assertTrue($registration->fresh()->hasUnpaidShortPayments());
    }

    private function confirmedUnits(): array
    {
        $registration = PaymentRequest::create([
            'rfp_number' => 'CONFIRMED-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Closed', 'requested_by' => $this->staff->id,
        ]);
        $units = collect(range(1, 2))->map(function () use ($registration) {
            $unit = LtoRecord::create([
                'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
                'cs_no' => Str::uuid(), 'customer' => 'Payment Customer', 'status' => 'Encoded', 'created_by' => $this->staff->id,
            ]);
            $item = $registration->items()->create(['lto_record_id' => $unit->id, 'amount' => 800]);
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $item->registrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $this->staff->id,
                ]);
            }

            return $unit;
        });

        return [$units[0], $units[1], $registration];
    }

    private function payload(array $units, array $rows): array
    {
        return [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'record_ids' => array_map(fn ($unit) => $unit->id, $units),
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check',
            'requested_date' => '2026-10-21', 'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Finance Department', 'from_department' => 'LTO NCR Department',
            'check_pay_to' => RfpRates::liaisonPayees()[0], 'short_payments' => $rows,
        ];
    }
}
