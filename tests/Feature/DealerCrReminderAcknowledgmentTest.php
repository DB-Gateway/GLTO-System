<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerCrReminderAcknowledgmentTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dealer = User::factory()->create([
            'name' => 'Dealer Acknowledging User', 'role' => User::ROLE_DEALERS,
            'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    #[DataProvider('balances')]
    public function test_acknowledgment_persists_the_authenticated_user_and_request_specific_reminder(string $balance, bool $photocopy, string $message): void
    {
        $record = $this->record($balance);
        $other = $this->record($balance);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-cr-reminder-message="'.$message.'"', false);

        $this->postJson(route('lto.cr-reminder.acknowledge', $record), [
            'acknowledged' => true, 'photocopy' => $photocopy,
            'user_id' => 99999, 'user_name' => 'Forged User',
        ])->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('acknowledgment.user_id', $this->dealer->id)
            ->assertJsonPath('acknowledgment.user_name', $this->dealer->name)
            ->assertJsonPath('acknowledgment.photocopy', $photocopy)
            ->assertJsonPath('acknowledgment.message', $message);

        $record->refresh();
        $this->assertNotNull($record->dealer_cr_acknowledged_at);
        $this->assertSame($this->dealer->id, $record->dealer_cr_acknowledged_by);
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertFalse($record->dealerReceiptSaved());
        $this->assertNull($other->fresh()->dealer_cr_acknowledged_at);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('Acknowledged')->assertSee($this->dealer->name)
            ->assertSee('data-cr-acknowledged-badge', false);
    }

    public static function balances(): array
    {
        return [
            'outstanding balance' => ['0.01', true, 'Reminder: Please ensure to only issue a photocopy of the Certificate of Registration.'],
            'without outstanding balance' => ['0.00', false, 'Reminder: Please ensure to provide a copy of the Certificate of Registration'],
        ];
    }

    public function test_repeated_acknowledgment_preserves_the_first_user_and_time(): void
    {
        $record = $this->record();
        $first = $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])
            ->assertOk()->json('acknowledgment');
        $this->travel(1)->hours();
        $otherDealer = User::factory()->create([
            'name' => 'Another Dealer', 'role' => User::ROLE_DEALERS,
            'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($otherDealer)->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])
            ->assertOk()->assertJsonPath('acknowledgment', $first);
    }

    public function test_balance_change_requires_review_of_the_current_reminder(): void
    {
        $record = $this->record('100.00');
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => true])->assertOk();
        $record->update(['outstanding_balance' => '0.00']);
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => true])
            ->assertConflict()->assertJsonPath('message', 'The outstanding balance has changed. Refresh this page to review the current CR reminder.');
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])
            ->assertOk()->assertJsonPath('acknowledgment.photocopy', false);
    }

    public function test_missing_or_declined_acknowledgment_does_not_create_a_badge(): void
    {
        $record = $this->record();
        foreach ([[], ['acknowledged' => false, 'photocopy' => false], ['acknowledged' => true]] as $payload) {
            $this->postJson(route('lto.cr-reminder.acknowledge', $record), $payload)->assertUnprocessable();
        }
        $this->assertNull($record->fresh()->dealer_cr_acknowledged_at);
    }

    public function test_acknowledgment_precedes_receipt_documents_but_requires_registration_eligibility(): void
    {
        $record = $this->record();
        $record->dealerReceiptDocuments()->delete();
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])->assertOk();
        $record = $this->record();
        $record->customerTransmittal->update(['status' => 'Pending', 'transmitted_at' => null]);
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])->assertUnprocessable();
        $this->assertNull($record->fresh()->dealer_cr_acknowledged_at);
    }

    public function test_other_branches_and_view_only_users_cannot_acknowledge(): void
    {
        $record = $this->record();
        $record->update(['branch' => 'HONDA PASIG']);
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])->assertNotFound();
        $record->update(['branch' => 'HONDA MAKATI']);
        foreach ([User::ROLE_LTO_ADMIN, User::ROLE_LTO_STAFF, User::ROLE_DEALER_GM, User::ROLE_CNC] as $role) {
            $viewer = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
            $this->actingAs($viewer)->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])->assertForbidden();
        }
        $this->assertNull($record->fresh()->dealer_cr_acknowledged_at);
    }

    public function test_receiving_undo_keeps_the_acknowledgment_for_review(): void
    {
        $record = $this->record();
        $this->postJson(route('lto.cr-reminder.acknowledge', $record), ['acknowledged' => true, 'photocopy' => false])->assertOk();
        $this->patch(route('lto.receipt-confirmation.update', $record), ['received_or' => true, 'received_cr' => true, 'received_plate' => true])->assertRedirect();
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($record->fresh()->dealer_cr_acknowledged_at);
        $this->assertFalse($record->dealerReceiptSaved());
    }

    private function record(string $balance = '0.00'): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'REMINDER CUSTOMER', 'cs_no' => 'REMINDER-'.Str::uuid(),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'imported_closed_at' => now(), 'outstanding_balance' => $balance,
        ]);
        $document = ['disk' => 'registration_documents', 'path' => 'proof.pdf', 'original_name' => 'proof.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create(['document_type' => $type, ...$document]);
        }
        $record->dealerReceiptDocuments()->create(['document_type' => DealerReceiptDocument::SIGNED_RECEIPT, ...$document]);
        $this->transmitCustomerRecord($record);

        return $record;
    }
}
