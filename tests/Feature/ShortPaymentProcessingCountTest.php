<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortPaymentProcessingCountTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'MITSUBISHI SUCAT',
            'brand' => 'MITSUBISHI',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_short_payment_card_and_filter_only_target_processing_short_payments(): void
    {
        // 1. A registration unit with a completed/paid short payment
        $paidSpRecord = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI SUCAT',
            'region' => 'NCR',
            'model' => 'XPANDER',
            'customer' => 'Customer Paid SP',
            'cs_no' => 'CS-PAID-SP-001',
            'status' => 'Closed',
            'short_payment_status' => 'Paid',
            'short_payment_amount' => 1000.00,
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        $paidRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-PAID-001',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'status' => 'Paid',
            'total_amount' => 1000.00,
            'requested_by' => $this->staff->id,
        ]);
        $paidRfp->items()->create([
            'lto_record_id' => $paidSpRecord->id,
            'item_name' => 'MVUC Fees',
            'amount' => 1000.00,
        ]);

        // 2. A regular registration unit without any short payment
        $regRecord = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI SUCAT',
            'region' => 'NCR',
            'model' => 'XPANDER',
            'customer' => 'Customer Reg Only',
            'cs_no' => 'CS-REG-ONLY-002',
            'status' => 'Closed',
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        // Dashboard should show 0 for short payment count
        $dashboard = $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('forShortPaymentCount', 0);

        $dashboard->assertSee('Short Payment');
        // Tone amber card should show 0
        $this->assertMatchesRegularExpression(
            '/tone-amber[^>]*>.*?<div class="stat-value">\s*0\s*<\/div>/s',
            $dashboard->getContent()
        );

        // Filtering by short_payment should return 0 units, not fetching the registration unit
        $filteredIndex = $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))->assertOk()
            ->assertViewHas('totalFilteredUnits', 0)
            ->assertViewHas('forShortPaymentCount', 0);

        $this->assertStringNotContainsString('CS-PAID-SP-001', $filteredIndex->getContent());
        $this->assertStringNotContainsString('CS-REG-ONLY-002', $filteredIndex->getContent());

        // 3. Now create a unit with an active/processing short payment
        $processingRecord = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI SUCAT',
            'region' => 'NCR',
            'model' => 'XPANDER',
            'customer' => 'Customer Active SP',
            'cs_no' => 'CS-ACTIVE-SP-003',
            'status' => 'For Short Payment',
            'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'short_payment_amount' => 500.00,
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        $activeRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-ACTIVE-002',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'total_amount' => 500.00,
            'requested_by' => $this->staff->id,
        ]);
        $activeRfp->items()->create([
            'lto_record_id' => $processingRecord->id,
            'item_name' => 'Penalty Fees',
            'amount' => 500.00,
        ]);

        // Dashboard should now show 1
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('forShortPaymentCount', 1);

        // Filter should only fetch the processing unit
        $activeFiltered = $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))->assertOk()
            ->assertViewHas('totalFilteredUnits', 1)
            ->assertViewHas('forShortPaymentCount', 1);

        $this->assertStringContainsString('CS-ACTIVE-SP-003', $activeFiltered->getContent());
        $this->assertStringNotContainsString('CS-PAID-SP-001', $activeFiltered->getContent());
        $this->assertStringNotContainsString('CS-REG-ONLY-002', $activeFiltered->getContent());
    }
}
