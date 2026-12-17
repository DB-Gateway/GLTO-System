<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\DealerReceiptWorkflow;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerReceiptBalanceCompletionTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    #[DataProvider('balances')]
    public function test_or_and_plate_complete_receiving_only_while_an_outstanding_balance_exists(string $balance, bool $complete): void
    {
        $record = $this->record(['outstanding_balance' => $balance]);
        $this->confirm($record, cr: false)->assertRedirect()->assertSessionHasNoErrors();
        $record->refresh();

        $this->assertTrue($record->dealerReceiptSaved());
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertSame($complete, $record->dealerReceiptComplete());
        $this->assertSame($complete ? 2 : 3, $record->dealerReceiptRequiredItemCount());
        $this->assertReceiptQueries($record, $complete);
    }

    public static function balances(): array
    {
        return [
            'unsettled balance' => ['1250.00', true],
            'one cent outstanding' => ['0.01', true],
            'zero balance' => ['0.00', false],
            'credit balance' => ['-1.00', false],
        ];
    }

    public function test_clearing_the_balance_reverts_a_saved_or_and_plate_confirmation_to_incomplete(): void
    {
        $record = $this->record(['outstanding_balance' => '200.00']);
        $this->confirm($record, cr: false)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertReceiptQueries($record->fresh(), true);

        $record->update(['outstanding_balance' => '0.00']);
        $record->refresh();
        $this->assertTrue($record->dealerReceiptSaved());
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertFalse($record->dealerReceiptComplete());
        $this->assertSame('Pending Transmittal (Dealer)', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $this->dealer));
        $this->assertReceiptQueries($record, false);

        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->confirm($record, cr: true)->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertTrue($record->dealerReceiptComplete());
        $this->assertSame('Transmitted', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $this->dealer));
        $this->assertReceiptQueries($record, true);
    }

    public function test_all_three_received_items_remain_complete_after_the_balance_is_settled(): void
    {
        $record = $this->record(['outstanding_balance' => '200.00']);
        $this->confirm($record, cr: true)->assertSessionHasNoErrors();
        $record->update(['outstanding_balance' => '0.00']);
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertReceiptQueries($record->fresh(), true);
    }

    public function test_previously_saved_or_and_plate_apply_the_new_rule_without_a_new_save(): void
    {
        $record = $this->record([
            'outstanding_balance' => '200.00', 'dealer_received_or_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_saved_at' => now(),
            'dealer_received_cr_at' => null, 'dealer_receipt_completed_at' => null,
        ]);
        $this->assertTrue($record->dealerReceiptComplete());
        $this->assertSame('Transmitted', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $this->dealer));
        $this->assertReceiptQueries($record, true);
        $this->assertNull($record->dealer_receipt_completed_at);

        $record->update(['outstanding_balance' => '0.00']);
        $record->refresh();
        $this->assertFalse($record->dealerReceiptComplete());
        $this->assertReceiptQueries($record, false);
        $this->assertNull($record->dealer_receipt_completed_at);
    }

    public function test_positive_balance_does_not_waive_or_plate_or_representative_authorization(): void
    {
        foreach ([[false, true], [true, false]] as [$or, $plate]) {
            $record = $this->record(['outstanding_balance' => '100.00']);
            $this->patch(route('lto.receipt-confirmation.update', $record), [
                'received_or' => $or, 'received_cr' => false, 'received_plate' => $plate,
            ])->assertSessionHasNoErrors();
            $this->assertFalse($record->fresh()->dealerReceiptComplete());
            $this->assertReceiptQueries($record->fresh(), false);
        }

        $record = $this->record(['outstanding_balance' => '100.00', 'dealer_received_by' => LtoRecord::RECEIVED_BY_REPRESENTATIVE]);
        $this->confirm($record, cr: false)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->dealerReceiptComplete());
        $this->assertReceiptQueries($record->fresh(), false);
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors();
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::AUTHORIZATION_LETTER));
        $this->confirm($record, cr: false)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertReceiptQueries($record->fresh(), true);
    }

    public function test_dealer_checklist_page_and_dashboard_reflect_outstanding_balance_completion_state(): void
    {
        $record = $this->record(['outstanding_balance' => '500.00']);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-requires-cr="false"', false)
            ->assertSee('An outstanding balance remains. OR and Physical Plate are required for completion; CR may remain pending until the balance is settled.');

        $this->confirm($record, cr: false)->assertSessionHasNoErrors();
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-receipt-complete="true"', false)
            ->assertSee('Receiving Complete · COMPLETED')
            ->assertSee('✓ Step 1 Complete')
            ->assertSee('CR may remain pending while an outstanding balance remains.');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('registeredVehicleCount', 0)
            ->assertViewHas('completedVehicleCount', 1)
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 0, 'plate' => 1]);

        $record->update(['outstanding_balance' => '0.00']);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-requires-cr="true"', false)
            ->assertSee('data-receipt-complete="false"', false)
            ->assertSee('Receiving Saved (Incomplete)')
            ->assertSee('Step 1 Incomplete')
            ->assertSee('The outstanding balance is 0.00. CR must also be received to complete this checklist.');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('registeredVehicleCount', 1)
            ->assertViewHas('completedVehicleCount', 0)
            ->assertViewHas('customerReceivedCounts', ['or' => 0, 'cr' => 0, 'plate' => 0]);

        $zeroBalanceRecord = $this->record(['outstanding_balance' => '0.00']);
        $this->confirm($zeroBalanceRecord, cr: false)->assertSessionHasNoErrors();
        $this->get(route('lto.show', $zeroBalanceRecord))->assertOk()
            ->assertSee('data-receipt-complete="false"', false)
            ->assertSee('Receiving Saved (Incomplete)')
            ->assertSee('Step 1 Incomplete');
    }

    public function test_dealer_checklist_exposes_financing_and_outstanding_balance_attributes_for_cr_caution_prompt(): void
    {
        $financingRecord = $this->record([
            'transmittal_type' => 'Financing',
            'outstanding_balance' => '125000.00',
        ]);
        $this->get(route('lto.show', $financingRecord))->assertOk()
            ->assertSee('data-requires-cr="false"', false)
            ->assertSee('data-financing="true"', false)
            ->assertSee('data-outstanding-balance="125,000.00"', false)
            ->assertSeeInOrder(['<span class="dealer-receipt-check-label">CR Original Copy</span>', 'data-state-badge>Pending</span>'], false)
            ->assertDontSee('For submission to bank');

        $cncTransmittalRecord = $this->record(['outstanding_balance' => '80000.00']);
        $cncTransmittalRecord->customerTransmittal->update(['type' => 'financing']);
        $this->get(route('lto.show', $cncTransmittalRecord))->assertOk()
            ->assertSee('data-requires-cr="false"', false)
            ->assertSee('data-financing="true"', false)
            ->assertSee('data-outstanding-balance="80,000.00"', false)
            ->assertSeeInOrder(['<span class="dealer-receipt-check-label">CR Original Copy</span>', 'data-state-badge>Pending</span>'], false)
            ->assertDontSee('For submission to bank');

        $cashRecord = $this->record([
            'transmittal_type' => 'Cash',
            'outstanding_balance' => '0.00',
        ]);
        $this->get(route('lto.show', $cashRecord))->assertOk()
            ->assertSee('data-requires-cr="true"', false)
            ->assertSee('data-financing="false"', false)
            ->assertSee('data-outstanding-balance="0.00"', false);
    }

    private function assertReceiptQueries(LtoRecord $record, bool $complete): void
    {
        $receipts = app(DealerReceiptWorkflow::class);
        $this->assertSame($complete, LtoRecord::query()->withDealerReceiptComplete()->whereKey($record)->exists());
        $this->assertSame($complete, $receipts->completedUnits(LtoRecord::query(), $this->dealer)->whereKey($record)->exists());
        $this->assertSame(! $complete, $receipts->pendingReceiptConfirmationUnits(LtoRecord::query(), $this->dealer)->whereKey($record)->exists());
    }

    private function record(array $attributes = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'BALANCE TEST CUSTOMER', 'cs_no' => 'BALANCE-'.Str::uuid(),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'imported_closed_at' => now(),
        ], $attributes));
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::SIGNED_RECEIPT));
        $this->transmitCustomerRecord($record);

        return $record;
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => 'proof.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
    }

    private function confirm(LtoRecord $record, bool $cr): \Illuminate\Testing\TestResponse
    {
        return $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => true, 'received_cr' => $cr, 'received_plate' => true,
        ]);
    }
}
