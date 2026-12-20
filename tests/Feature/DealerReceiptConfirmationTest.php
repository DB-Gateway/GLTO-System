<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\DealerReceiptWorkflow;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerReceiptConfirmationTest extends TestCase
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

    public function test_every_save_locks_receiving_until_undo_and_only_all_three_confirmations_mark_done(): void
    {
        $record = $this->record();
        $before = $record->only(['status', 'yana_status', 'has_physical_plate']);
        $this->travelTo(now()->startOfSecond());

        $this->save($record, true, false, false)->assertRedirect(route('lto.show', $record).'#dealer-receipt-confirmation');
        $record->refresh();
        $this->assertNotNull($record->dealer_received_or_at);
        $this->assertTrue($record->dealerReceiptSaved());
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertNull($record->dealer_receipt_completed_at);
        $this->assertFalse($record->dealerReceiptComplete());
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('availableDocumentCounts', ['or' => 1, 'cr' => 1, 'plate' => 1])
            ->assertViewHas('customerReceivedCounts', ['or' => 0, 'cr' => 0, 'plate' => 0])
            ->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0)->assertViewHas('completedVehicleCount', 0);

        $savedState = $record->getAttributes();
        $this->travel(1)->minutes();
        $this->save($record, true, true, false)->assertConflict();
        $this->assertSame($savedState, $record->fresh()->getAttributes());
        $this->undo($record)->assertRedirect(route('lto.show', $record).'#dealer-receipt-confirmation');
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
        $this->assertNull($record->fresh()->dealer_received_or_at);
        $this->save($record, true, true, false)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->dealerReceiptComplete());

        $this->travel(1)->minutes();
        $this->undo($record)->assertSessionHasNoErrors();
        $this->save($record, true, true, true)->assertSessionHas('success', 'OR, CR and physical plate received. This vehicle is COMPLETED.');
        $record->refresh();
        $this->assertTrue($record->dealerReceiptComplete());
        $completedAt = $record->dealer_receipt_completed_at->toDateTimeString();
        $this->assertNotNull($record->dealer_receipt_saved_at);
        $this->assertSame($this->dealer->id, $record->dealer_receipt_updated_by);
        $this->assertSame($this->dealer->id, $record->dealerReceiptUpdatedBy->id);
        $this->assertSame($before, $record->only(array_keys($before)));
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertTrue(app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('availableDocumentCounts', ['or' => 0, 'cr' => 0, 'plate' => 0])
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1])
            ->assertViewHas('transmittedCount', 1)->assertViewHas('completedVehicleCount', 1);

        $this->travel(1)->minutes();
        $this->save($record, true, true, true)->assertConflict();
        $this->assertSame($completedAt, $record->fresh()->dealer_receipt_completed_at->toDateTimeString());

        $this->undo($record)->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertFalse($record->dealerReceiptComplete());
        $this->assertFalse($record->dealerReceiptSaved());
        $this->assertNull($record->dealer_received_or_at);
        $this->assertNull($record->dealer_received_cr_at);
        $this->assertNull($record->dealer_received_plate_at);
        $this->assertNull($record->dealer_receipt_completed_at);
        $this->assertFalse(app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertSame($before, $record->only(array_keys($before)));
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('availableDocumentCounts', ['or' => 1, 'cr' => 1, 'plate' => 1])
            ->assertViewHas('customerReceivedCounts', ['or' => 0, 'cr' => 0, 'plate' => 0])
            ->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0)->assertViewHas('completedVehicleCount', 0);
        $this->save($record, true, true, false)->assertSessionHasNoErrors();
    }

    public function test_saving_no_received_items_still_locks_and_unsaved_confirmation_cannot_be_undone(): void
    {
        $record = $this->record();
        $this->undo($record)->assertConflict();
        $this->save($record, false, false, false)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptSaved());
    }

    public function test_receipt_items_can_be_saved_before_receipt_documents_are_uploaded(): void
    {
        $record = $this->record();

        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'transmittal_stage' => 'plate',
            'received_or' => 1,
            'received_cr' => 0,
            'received_plate' => 0,
            'dealer_received_by' => 'customer',
        ])->assertRedirect(route('lto.show', ['record' => $record, 'transmittal_stage' => 'plate']).'#dealer-receipt-confirmation')
            ->assertSessionHasNoErrors();

        $this->assertTrue($record->fresh()->dealerReceiptSaved());
        $this->assertNotNull($record->fresh()->dealer_received_or_at);
        $this->assertDatabaseMissing('dealer_receipt_documents', [
            'lto_record_id' => $record->id,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
        ]);
        $this->assertFalse($record->fresh()->dealerReceiptComplete());
        $this->save($record, true, true, true)->assertConflict();
        $this->undo($record)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
        $this->save($record, true, true, true)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
    }

    #[DataProvider('partialReceipts')]
    public function test_dealers_can_save_any_partial_receipt_without_marking_other_items_received(bool $or, bool $cr, bool $plate): void
    {
        $record = $this->record();
        $this->save($record, $or, $cr, $plate)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Selected received items saved. Unchecked items remain pending.');

        $record->refresh();
        $this->assertSame($or, $record->dealer_received_or_at !== null);
        $this->assertSame($cr, $record->dealer_received_cr_at !== null);
        $this->assertSame($plate, $record->dealer_received_plate_at !== null);
        $this->assertTrue($record->dealerReceiptSaved());
        $this->assertFalse($record->dealerReceiptComplete());
        $this->get(route('dashboard'))->assertOk()->assertViewHas('customerReceivedCounts', [
            'or' => 0, 'cr' => 0, 'plate' => 0,
        ]);
    }

    public static function partialReceipts(): array
    {
        return [
            'OR only' => [true, false, false],
            'CR only' => [false, true, false],
            'OR and CR without Physical Plate' => [true, true, false],
            'Physical Plate only' => [false, false, true],
            'OR and Physical Plate' => [true, false, true],
            'CR and Physical Plate' => [false, true, true],
        ];
    }

    public function test_migration_locks_receiving_confirmations_saved_before_locking_was_added(): void
    {
        $migration = require database_path('migrations/2026_11_04_000004_add_dealer_receipt_saved_at_to_lto_records.php');
        $migration->down();
        $record = $this->record(['dealer_received_or_at' => now()]);
        $uncheckedSave = $this->record(['dealer_receipt_updated_by' => $this->dealer->id]);
        $unsaved = $this->record();
        $migration->up();
        $this->assertTrue($record->fresh()->dealerReceiptSaved());
        $this->assertTrue($uncheckedSave->fresh()->dealerReceiptSaved());
        $this->assertFalse($unsaved->fresh()->dealerReceiptSaved());
        $this->save($record, true, true, true)->assertConflict();
        $this->save($uncheckedSave, true, true, true)->assertConflict();
        $this->undo($record)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
    }

    public function test_pending_documents_only_requires_signed_receipt_and_never_the_optional_authorization_letter(): void
    {
        $record = $this->record();
        $receipts = app(DealerReceiptWorkflow::class);
        $this->assertTrue($receipts->pendingDocuments(LtoRecord::query())->whereKey($record->id)->exists());
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::AUTHORIZATION_LETTER));
        $this->assertTrue($receipts->pendingDocuments(LtoRecord::query())->whereKey($record->id)->exists());
        $record->dealerReceiptDocuments()->delete();
        $record->dealerReceiptDocuments()->create($this->document(DealerReceiptDocument::SIGNED_RECEIPT));
        $this->assertFalse($receipts->pendingDocuments(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertDatabaseMissing('dealer_receipt_documents', ['lto_record_id' => $record->id, 'document_type' => DealerReceiptDocument::AUTHORIZATION_LETTER]);
    }

    #[DataProvider('nonDealerRoles')]
    public function test_non_dealer_roles_cannot_save_receiving_confirmation(string $role): void
    {
        $record = $this->record();
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']));
        $this->save($record, true, true, true)->assertForbidden();
        $this->undo($record)->assertForbidden();
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
    }

    public static function nonDealerRoles(): array
    {
        return array_map(fn (string $role) => [$role], [
            User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_ADMIN, User::ROLE_IT_ADMIN, User::ROLE_GM,
        ]);
    }

    public function test_inactive_dealers_and_guests_cannot_save_confirmation(): void
    {
        $record = $this->record();
        $this->dealer->update(['status' => 'inactive']);
        $this->save($record, true, true, true)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($this->dealer);
        $this->undo($record)->assertRedirect(route('login'));
        $this->assertGuest();
        auth()->logout();
        $this->save($record, true, true, true)->assertRedirect(route('login'));
        $this->undo($record)->assertRedirect(route('login'));
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
    }

    public function test_foreign_branch_foreign_area_and_mixed_branch_request_cannot_be_confirmed(): void
    {
        $foreignBranch = $this->record(['branch' => 'HONDA PASIG']);
        $this->save($foreignBranch, true, true, true)->assertNotFound();
        $this->undo($foreignBranch)->assertNotFound();
        $foreignArea = $this->record(['region' => 'CEBU']);
        $this->save($foreignArea, true, true, true)->assertNotFound();
        $this->undo($foreignArea)->assertNotFound();

        $record = $this->record();
        $request = $this->request();
        foreach ([$record, $foreignBranch] as $unit) {
            $request->items()->create(['lto_record_id' => $unit->id, 'item_description' => 'Registration', 'amount' => 1000]);
        }
        $receipts = app(DealerReceiptWorkflow::class);
        $this->assertTrue($receipts->eligible($record));
        $this->assertFalse($receipts->eligible($record, $this->dealer));
        $this->assertFalse($receipts->eligibleUnits(LtoRecord::query(), $this->dealer)->whereKey($record->id)->exists());
        $this->assertFalse($receipts->pendingDocuments(LtoRecord::query(), $this->dealer)->whereKey($record->id)->exists());
        $this->assertFalse($receipts->eligible($foreignBranch, $this->dealer));
        $this->assertFalse($receipts->eligible($foreignArea, $this->dealer));
        $this->save($record, true, true, true)->assertNotFound();
        $this->undo($record)->assertNotFound();
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
    }

    public function test_receiving_cannot_be_confirmed_until_registration_documents_and_plate_are_complete(): void
    {
        $record = $this->record(['has_physical_plate' => false]);
        // Partially registered: Physical Plate receipt is rejected, OR/CR remain allowed.
        $this->save($record, true, true, true)
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-confirmation')
            ->assertSessionHasErrorsIn('dealerReceiptConfirmation', ['received_plate']);
        $this->assertNull($record->fresh()->dealer_received_plate_at);
        $record->update(['has_physical_plate' => true]);
        $record->importedRegistrationDocuments()->where('document_type', 'certificate_of_registration')->delete();
        $this->save($record, true, true, true)
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-documents')
            ->assertSessionHas('dealer_receipt_modal_warning', 'Complete the LTO registration before confirming receipt.');
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
    }

    public function test_confirmation_requires_explicit_valid_boolean_values(): void
    {
        $record = $this->record();
        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 'yes', 'received_cr' => 1,
        ])->assertSessionHasErrorsIn('dealerReceiptConfirmation', ['received_or', 'received_plate']);
        $this->assertNull($record->fresh()->dealer_received_or_at);
    }

    #[DataProvider('receivingBlockers')]
    public function test_active_short_payments_and_pending_transfers_block_receiving_and_all_receipt_filters(string $blocker): void
    {
        $record = $this->record();
        $registration = $this->request();
        $item = $registration->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create($this->document($type));
        }
        $this->save($record, true, true, true)->assertSessionHasNoErrors();

        if ($blocker === 'short_payment_rfp') {
            $shortPayment = $this->request();
            $shortPayment->update(['request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'status' => 'For Approval']);
            $shortPayment->items()->create([
                'lto_record_id' => $record->id, 'item_description' => 'Short Payment', 'amount' => 100,
            ]);
        } else {
            match ($blocker) {
                'vehicle_transfer' => $record->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL]),
                'request_transfer' => $registration->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL]),
                'transfer_request' => AreaTransferRequest::create([
                    'lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
                    'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $this->dealer->id,
                ]),
                default => $record->update(['short_payment_status' => $blocker]),
            };
        }

        $receipts = app(DealerReceiptWorkflow::class);
        $this->assertFalse($receipts->eligible($record));
        $this->assertFalse($receipts->eligibleUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertFalse($receipts->completedUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertFalse($receipts->pendingDocuments(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertFalse($receipts->doneRequests(PaymentRequest::query())->whereKey($registration->id)->exists());
        $this->save($record, true, true, true)->assertConflict();
        $this->undo($record)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
        $this->save($record, true, true, true)
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-documents')
            ->assertSessionHas('dealer_receipt_modal_warning', 'Complete the LTO registration before confirming receipt.');
        $this->assertDatabaseMissing('dealer_receipt_documents', ['lto_record_id' => $record->id, 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT]);
    }

    public static function receivingBlockers(): array
    {
        return array_map(fn (string $blocker) => [$blocker], [
            'short_payment_rfp', 'For Approval', 'Approved', 'Processing', 'To be verified', 'Released',
            'vehicle_transfer', 'request_transfer', 'transfer_request',
        ]);
    }

    public function test_completed_request_requires_every_vehicle_to_have_all_receiving_confirmations(): void
    {
        $request = $this->request();
        $records = collect([$this->record(), $this->record()]);
        foreach ($records as $record) {
            $item = $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $item->registrationDocuments()->create($this->document($type));
            }
        }
        $receipts = app(DealerReceiptWorkflow::class);
        $this->assertFalse($receipts->doneRequests(PaymentRequest::query())->whereKey($request->id)->exists());
        $this->save($records[0], true, true, true)->assertSessionHasNoErrors();
        $this->assertFalse($receipts->doneRequests(PaymentRequest::query())->whereKey($request->id)->exists());
        $this->save($records[1], true, true, true)->assertSessionHasNoErrors();
        $this->assertTrue($receipts->doneRequests(PaymentRequest::query())->whereKey($request->id)->exists());
        $this->assertSame('Closed', $request->fresh()->status);
        $this->assertSame('COMPLETED', $request->fresh()->displayStatus());
    }

    private function record(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY RS',
            'customer' => 'Receipt Customer', 'cs_no' => 'DEALER-CONFIRM-'.Str::uuid(),
            'status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true,
        ], $overrides));
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }

        $this->transmitCustomerRecord($record);

        return $record;
    }

    private function request(): PaymentRequest
    {
        return PaymentRequest::create([
            'rfp_number' => 'DEALER-CONFIRM-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'status' => 'Closed',
            'requested_by' => $this->dealer->id, 'requested_date' => now()->toDateString(),
        ]);
    }

    private function document(string $type): array
    {
        return [
            'document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
        ];
    }

    private function save(LtoRecord $record, bool $or, bool $cr, bool $plate): TestResponse
    {
        return $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => (int) $or, 'received_cr' => (int) $cr, 'received_plate' => (int) $plate,
        ]);
    }

    public function test_undoing_saved_receiving_requires_dealer_password_confirmation(): void
    {
        $record = $this->record();
        $this->save($record, true, true, true)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptSaved());

        // Without password -> fails validation
        $this->post(route('lto.receipt-confirmation.undo', $record))
            ->assertSessionHasErrors('password');
        $this->assertTrue($record->fresh()->dealerReceiptSaved());

        // With wrong password -> fails validation
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'wrong-password'])
            ->assertSessionHasErrors('password');
        $this->assertTrue($record->fresh()->dealerReceiptSaved());

        // With correct password -> successfully undos
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-confirmation');
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
    }

    public function test_json_requests_receive_unprocessable_json_when_ineligible(): void
    {
        $record = $this->record(['has_physical_plate' => false]);
        $this->patchJson(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => 1,
        ])->assertUnprocessable()
          ->assertJsonValidationErrors('received_plate');
        $record->importedRegistrationDocuments()->where('document_type', 'certificate_of_registration')->delete();
        $this->patchJson(route('lto.receipt-confirmation.update', $record), [
            'received_or' => 1, 'received_cr' => 1, 'received_plate' => 0,
        ])->assertUnprocessable()
          ->assertJsonFragment(['message' => 'Complete the LTO registration before confirming receipt.']);
    }

    public function test_undone_registration_preserves_dealer_receipt_documents_and_warns_on_save(): void
    {
        $record = $this->record();
        $doc = $record->dealerReceiptDocuments()->create([
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'registration_documents',
            'path' => 'dealer-receipts/'.$record->id.'/test.pdf',
            'original_name' => 'signed_receipt.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $this->dealer->id,
        ]);

        // Registration undone: vehicle status reverts to Under Registration
        $record->update(['status' => 'Under Registration', 'has_physical_plate' => false]);
        $record->importedRegistrationDocuments()->where('document_type', 'certificate_of_registration')->delete();

        // Document is preserved in database
        $this->assertDatabaseHas('dealer_receipt_documents', ['id' => $doc->id]);

        // Attempting to confirm receipt redirects with warning modal instead of error
        $this->save($record, true, true, true)
            ->assertRedirect(route('lto.show', $record).'#dealer-receipt-documents')
            ->assertSessionHas('dealer_receipt_modal_warning', 'Complete the LTO registration before confirming receipt.');

        // Document is still preserved
        $this->assertDatabaseHas('dealer_receipt_documents', ['id' => $doc->id]);
    }

    private function undo(LtoRecord $record, array $payload = ['password' => 'password']): TestResponse
    {
        return $this->post(route('lto.receipt-confirmation.undo', $record), $payload);
    }
}
