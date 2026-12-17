<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OtherRequestTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->staff);

        ModelFeeReference::create([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'region' => 'NCR',
            'lto_fee' => 8000.00,
            'pnp_fee' => 200.00,
            'misc_fee' => 150.00,
            'pnp_sop' => 100.00,
            'lto_sop' => 100.00,
            'convenience_fee' => 60.00,
        ]);
    }

    public function test_registration_composer_renders_other_request_type_button_dropdown_and_details_header(): void
    {
        $unit = $this->record();

        $response = $this->get(route('lto.index', [
            'compose_record' => $unit->id,
            'compose_type' => 'registration',
        ]))->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('+ Other Request Type', $html);
        $this->assertStringNotContainsString('+ Plate Request', $html);
        $this->assertStringContainsString('>Details</th>', $html);
        $this->assertStringNotContainsString('>Plate details</th>', $html);
        $this->assertStringContainsString('>Plate Ending</option>', $html);
        $this->assertStringContainsString('>Special Plate</option>', $html);
        $this->assertStringContainsString('>Balance Plate</option>', $html);
        $this->assertStringContainsString('>Penalty</option>', $html);
    }

    public function test_short_payment_composer_renders_other_request_type_buttons_and_dropdown(): void
    {
        $unit = $this->record(['status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now()]);

        $response = $this->get(route('lto.index', [
            'compose_record' => $unit->id,
            'compose_type' => 'short_payment',
        ]))->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('+ Other Request Type', $html);
        $this->assertStringNotContainsString('+ Add new short payment', $html);
        $this->assertStringNotContainsString('+ Add another short payment', $html);
        $this->assertStringContainsString('>Plate Ending</option>', $html);
        $this->assertStringContainsString('>Special Plate</option>', $html);
        $this->assertStringContainsString('>Balance Plate</option>', $html);
        $this->assertStringContainsString('>Penalty</option>', $html);
    }

    public function test_registration_stores_balance_plate_and_penalty_with_free_text_details_and_amount(): void
    {
        $first = $this->record();
        $second = $this->record();

        $payload = [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'registration_plate_request_composer' => '1',
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'requested_date' => '2026-10-21',
            'request_series_code' => 'HON NCR 10 001 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => 'REHISTRO PH',
            'convenience_fee' => '60.00',
            'payment_mode' => 'Check',
            'record_ids' => [$first->id, $second->id],
            'short_payments' => [
                [
                    'lto_record_id' => $first->id,
                    'item_name' => 'Balance Plate',
                    'item_description' => 'Remaining plate balance for batch 1',
                    'amount' => '1500.50',
                ],
                [
                    'lto_record_id' => $second->id,
                    'item_name' => 'Penalty',
                    'item_description' => 'Late renewal penalty fee',
                    'amount' => '750.25',
                ],
            ],
        ];

        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('rfp.create', ['draft' => $query['draft']]))
            ->assertOk()
            ->assertSee('OTHER REQUEST')
            ->assertSee('Other Requests')
            ->assertSee('TOTAL INCLUDING OTHER REQUESTS')
            ->assertDontSee('PLATE REQUEST')
            ->assertDontSee('TOTAL INCLUDING PLATE REQUESTS');

        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('OTHER REQUEST')
            ->assertDontSee('PLATE REQUEST')
            ->assertSee('Balance Plate')
            ->assertSee('Remaining plate balance for batch 1')
            ->assertSee('1,500.50')
            ->assertSee('Penalty')
            ->assertSee('Late renewal penalty fee')
            ->assertSee('750.25');
    }

    public function test_short_payment_stores_all_four_other_request_types_with_their_conditions(): void
    {
        $unit = $this->record(['status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now()]);

        $basePayload = [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'requested_date' => '2026-10-21',
            'request_series_code' => 'HON NCR 10 002 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => 'REHISTRO PH',
            'convenience_fee' => '0.00',
            'payment_mode' => 'Check',
            'record_ids' => [$unit->id],
        ];

        // Plate Ending still rejects multi-digit values in Short Payment
        $this->post(route('rfp.draft.preview'), [
            ...$basePayload,
            'short_payments' => [
                ['lto_record_id' => $unit->id, 'item_name' => 'Regular Plate Request', 'plate_number' => '12', 'amount' => '500.00'],
            ],
        ])->assertSessionHasErrors('short_payments.0.plate_number');

        $payload = [
            ...$basePayload,
            'short_payments' => [
                ['lto_record_id' => $unit->id, 'item_name' => 'Regular Plate Request', 'plate_number' => '8', 'amount' => '8000.00'],
                ['lto_record_id' => $unit->id, 'item_name' => 'Special Plate Request', 'plate_number' => 'CUSTOM 888', 'amount' => '25000.00'],
                ['lto_record_id' => $unit->id, 'item_name' => 'Balance Plate', 'item_description' => 'Balance for special plate', 'amount' => '1200.00'],
                ['lto_record_id' => $unit->id, 'item_name' => 'Penalty', 'item_description' => 'Late submission penalty', 'amount' => '350.75'],
            ],
        ];

        $preview = $this->post(route('rfp.draft.preview'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('rfp.create', ['draft' => $query['draft']]))
            ->assertOk()
            ->assertSee('Other Request Type')
            ->assertSee('Details');

        $this->post(route('rfp.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('34550.75', $rfp->total_amount);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id,
            'short_type' => 'Regular Plate Request',
            'plate_number' => '8',
            'amount' => 8000.00,
        ]);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id,
            'short_type' => 'Special Plate Request',
            'plate_number' => 'CUSTOM 888',
            'amount' => 25000.00,
        ]);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id,
            'short_type' => 'Balance Plate',
            'plate_number' => null,
            'item_description' => 'Balance for special plate',
            'amount' => 1200.00,
        ]);
        $this->assertDatabaseHas('payment_request_items', [
            'payment_request_id' => $rfp->id,
            'short_type' => 'Penalty',
            'plate_number' => null,
            'item_description' => 'Late submission penalty',
            'amount' => 350.75,
        ]);

        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('CUSTOM 888')
            ->assertSee('Balance for special plate')
            ->assertSee('Late submission penalty');
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create([
            'cs_no' => strtoupper(Str::uuid()->toString()),
            'customer' => 'TEST CUSTOMER',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'engine_no' => 'ENG-'.Str::upper(Str::random(6)),
            'chassis_no' => 'CHS-'.Str::upper(Str::random(6)),
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
            ...$overrides,
        ]);
    }
}
