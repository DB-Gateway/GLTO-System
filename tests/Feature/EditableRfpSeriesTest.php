<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EditableRfpSeriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_validation_normalizes_case_and_spacing_without_reserving_numbers(): void
    {
        $this->assertSame('Hon NCR 10 099 26', RfpSeries::validateCode(" hon\t ncr   10 099 26 ", 'HONDA', 'NCR', '2026-10-21'));
        $this->assertFalse(RfpSeries::exists('Hon NCR 10 099 26'));
        $this->assertDatabaseEmpty('payment_request_sequences');

        DB::table('payment_request_sequences')->insert(['scope' => 'series:HON:NCR:2026-10', 'value' => 12]);
        $this->assertSame('Hon NCR 10 013 26', RfpSeries::code('HONDA', 'NCR', '2026-10-21'));
        RfpSeries::validateCode('Hon NCR 10 099 26', 'HONDA', 'NCR', '2026-10-21');
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:NCR:2026-10', 'value' => 12]);
    }

    public function test_edited_series_must_match_the_brand_area_date_and_positive_number_format(): void
    {
        foreach ([
            'Mit NCR 10 001 26', 'Hon SL 10 001 26', 'Hon NCR 11 001 26', 'Hon NCR 10 001 27',
            'Hon NCR 10 01 26', 'Hon NCR 10 000 26', 'Hon NCR 10 -01 26', 'RSC-Hon NCR 10 001 26',
            'Hon NCR 10 999999999999999999999 26', 'Hon NCR 10 001 26 extra',
        ] as $code) {
            $this->assertInvalidSeries(fn () => RfpSeries::validateCode($code, 'HONDA', 'NCR', '2026-10-21'));
        }

        $this->assertSame('Hon SL 10 001 26', RfpSeries::validateCode('hon sl 10 001 26', 'HONDA', 'SOUTH LUZON', '2026-10-21'));
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_custom_number_advances_future_defaults_without_decreasing_the_sequence(): void
    {
        $this->assertSame('Hon NCR 10 099 26', RfpSeries::reserveCode('Hon NCR 10 099 26', 'HONDA', 'NCR', '2026-10-21'));
        $this->assertSame('Hon NCR 10 100 26', RfpSeries::code('HONDA', 'NCR', '2026-10-21'));
        $this->assertSame('Hon NCR 10 050 26', RfpSeries::reserveCode('Hon NCR 10 050 26', 'HONDA', 'NCR', '2026-10-21'));
        $this->assertSame('Hon NCR 10 100 26', RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-10-21'));
        $this->assertSame('Hon NCR 10 101 26', RfpSeries::reserveCode(' ', 'HONDA', 'NCR', '2026-10-21'));
        $this->assertSame('Hon NCR 11 001 26', RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-11-01'));
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:NCR:2026-10', 'value' => 101]);
    }

    public function test_collisions_in_vehicles_payment_requests_and_awaiting_transfers_ignore_case_and_spacing(): void
    {
        $owner = User::factory()->create();
        $storedCode = " hOn\t  nCR  10 099 26 ";
        $records = [
            LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
                'customer' => 'Existing Customer', 'cs_no' => 'SERIES-001', 'request_series_code' => $storedCode]),
            PaymentRequest::create(['rfp_number' => 'RFP-SERIES-001', 'request_series_code' => $storedCode]),
            AreaTransferRequest::create(['from_area' => 'SOUTH LUZON', 'to_area' => 'NCR', 'requested_by' => $owner->id,
                'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'request_series_code' => $storedCode]),
        ];

        foreach ($records as $record) {
            $this->assertTrue(RfpSeries::exists('HON NCR 10 099 26'));
            $this->assertInvalidSeries(fn () => RfpSeries::reserveCode('Hon NCR 10 099 26', 'HONDA', 'NCR', '2026-10-21'));
            $this->assertDatabaseEmpty('payment_request_sequences');
            $record->delete();
        }

        $this->assertFalse(RfpSeries::exists('Hon NCR 10 099 26'));
    }

    public function test_automatic_reservation_continues_after_normalized_stored_codes_and_legacy_prefixes(): void
    {
        PaymentRequest::create(['rfp_number' => 'RFP-SERIES-LEGACY', 'request_series_code' => " rSc-hOn  nCR\t10 099 26 "]);

        $this->assertTrue(RfpSeries::exists('Hon NCR 10 099 26'));
        $this->assertSame('Hon NCR 10 100 26', RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-10-21'));
    }

    public function test_sequence_extraction_supports_a_brand_prefix_containing_spaces(): void
    {
        $this->assertSame('A b NCR 10 099 26', RfpSeries::reserveCode('A b NCR 10 099 26', 'A B Motors', 'NCR', '2026-10-21'));
        $this->assertSame('A b NCR 10 100 26', RfpSeries::reserveCode(null, 'A B Motors', 'NCR', '2026-10-21'));
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:A B:NCR:2026-10', 'value' => 100]);
    }

    public function test_automatic_reservation_skips_a_collision_in_a_legacy_code_with_missing_spaces(): void
    {
        PaymentRequest::create(['rfp_number' => 'RFP-SERIES-MISSING-SPACES', 'request_series_code' => 'HonNCR1000126']);

        $this->assertSame('Hon NCR 10 002 26', RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-10-21'));
    }

    public function test_rejected_transfers_do_not_block_available_numbers(): void
    {
        AreaTransferRequest::create(['from_area' => 'SOUTH LUZON', 'to_area' => 'NCR', 'requested_by' => User::factory()->create()->id,
            'status' => AreaTransferRequest::STATUS_REJECTED, 'request_series_code' => 'Hon NCR 10 099 26']);

        $this->assertSame('Hon NCR 10 099 26', RfpSeries::reserveCode('Hon NCR 10 099 26', 'HONDA', 'NCR', '2026-10-21'));
    }

    public function test_duplicate_failure_preserves_an_existing_sequence_and_outer_failure_rolls_back_reservation(): void
    {
        DB::table('payment_request_sequences')->insert(['scope' => 'series:HON:NCR:2026-10', 'value' => 12]);
        PaymentRequest::create(['rfp_number' => 'RFP-SERIES-EXISTING', 'request_series_code' => 'Hon NCR 10 099 26']);
        $this->assertInvalidSeries(fn () => RfpSeries::reserveCode('Hon NCR 10 099 26', 'HONDA', 'NCR', '2026-10-21'));
        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:NCR:2026-10', 'value' => 12]);

        try {
            DB::transaction(function () {
                RfpSeries::reserveCode('Hon NCR 10 100 26', 'HONDA', 'NCR', '2026-10-21');
                throw new \RuntimeException('Simulated failure saving the request.');
            });
            $this->fail('The simulated failure should abort the outer transaction.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated failure saving the request.', $exception->getMessage());
        }

        $this->assertDatabaseHas('payment_request_sequences', ['scope' => 'series:HON:NCR:2026-10', 'value' => 12]);
    }

    public function test_omoda_jaecoo_uses_oj_series_code_prefix_and_refreshes_stale_draft_codes(): void
    {
        $this->assertSame('OJ NCR 12 001 26', RfpSeries::code('OMODA & JAECOO', 'NCR', '2026-12-11'));
        $this->assertSame('OJ NCR 12 001 26', RfpSeries::code('OMODA | JAECOO', 'NCR', '2026-12-11'));
        $this->assertSame('OJ NCR 12 001 26', RfpSeries::validateCode('oj ncr 12 001 26', 'OMODA & JAECOO', 'NCR', '2026-12-11'));

        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $record = LtoRecord::create([
            'brand' => 'OMODA & JAECOO',
            'branch' => 'OMODA & JAECOO MAKATI',
            'region' => 'NCR',
            'model' => 'OMODA C5',
            'customer' => 'Test Customer',
            'cs_no' => 'OJ-SERIES-001',
            'status' => 'Released',
            'created_by' => $staff->id,
        ]);

        $token = '04628aeb-bd6b-436c-abef-332aa47fd330';
        $this->actingAs($staff)
            ->withSession([
                'lto_request_drafts' => [
                    $token => [
                        'user_id' => $staff->id,
                        'expires_at' => now()->addMinutes(30)->timestamp,
                        'values' => [
                            'request_type' => 'LTO Registration Fees',
                            'brand' => 'OMODA & JAECOO',
                            'branch' => 'OMODA & JAECOO MAKATI',
                            'from_region' => 'NCR',
                            'from_department' => 'LTO NCR Department',
                            'to_department' => 'Finance Department',
                            'requested_date' => '2026-12-11',
                            'request_series_code' => 'OMO NCR 12 001 26',
                            'request_series_code_manual' => false,
                            'payment_mode' => 'Check',
                            'check_pay_to' => 'LTO',
                            'record_ids' => [$record->id],
                        ],
                    ],
                ],
            ])
            ->get(route('rfp.create', ['draft' => $token]))
            ->assertOk()
            ->assertSee('id="seriesCode" form="rfpForm" class="form-control rfp-muted-field" value="OJ NCR 12 001 26" maxlength="100" readonly required', false)
            ->assertSee('id="previewSeriesCode" style="font-weight:bold">OJ NCR 12 001 26<', false)
            ->assertSee('id="previewRfpNumber">OJ NCR 12 001 26<', false)
            ->assertSee('id="previewRfpNumberPage2">OJ NCR 12 001 26<', false);
    }

    private function assertInvalidSeries(callable $action): void
    {
        try {
            $action();
            $this->fail('An invalid or duplicate request series code should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('request_series_code', $exception->errors());
        }
    }
}
