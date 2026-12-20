<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\AdminRecordMaintenance;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminRecordMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
        $this->admin = $this->user(User::ROLE_IT_ADMIN);
    }

    public function test_active_administrator_sees_vehicle_and_request_maintenance_controls(): void
    {
        $rfp = $this->request();
        $record = $rfp->items()->sole()->record;

        $index = $this->actingAs($this->admin)->get(route('lto.index'))->assertOk()->assertSee($record->cs_no);

        $this->followingRedirects()->get(route('rfp.show', $rfp))->assertOk()->assertSee('Undo Last Step')->assertSee('Remove Request');
        $vehicle = $this->get(route('lto.show', $record))->assertOk()->assertSee('Undo Last Step');
        $this->assertSame(1, $this->xpath($vehicle->getContent())
            ->query('//form[@action="'.route('rfp.undo', $rfp).'"]//input[@name="state_token"]')->length);
    }

    #[DataProvider('renderedRequestTypes')]
    public function test_rendered_undo_token_accepts_timeline_and_print_view_changes(bool $shortPayment): void
    {
        $rfp = $this->request([
            'request_type' => $shortPayment ? 'LTO Fees - Short Payment' : 'LTO Registration Fees',
            'status' => $shortPayment ? 'Paid' : 'Approved',
            'approved_by' => $this->admin->id, 'approved_date' => '2026-10-20',
            'total_amount' => $shortPayment ? 1000 : 800,
        ]);
        if ($shortPayment) {
            $rfp->items()->create(['item_description' => 'Unpaid Registration Fee: legacy print-only row', 'amount' => 200]);
        }

        $response = $this->actingAs($this->admin)->followingRedirects()->get(route('rfp.show', $rfp))->assertOk()
            ->assertSee('Undo Last Step')->assertSee('Remove Request');
        $tokenInputs = $this->xpath($response->getContent())
            ->query('//form[@action="'.route('rfp.undo', $rfp).'"]/input[@name="state_token"]');
        $this->assertSame(1, $tokenInputs->length);
        $token = $tokenInputs->item(0)->getAttribute('value');
        $this->assertNotSame('', $token);
        if ($shortPayment) {
            $this->assertSame('1000.00', $rfp->fresh()->total_amount);
        }

        $this->post(route('rfp.undo', $rfp), ['state_token' => $token, 'password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($shortPayment ? 'Approved' : 'For Approval', $rfp->fresh()->status);
    }

    public static function renderedRequestTypes(): array
    {
        return ['registration timeline' => [false], 'legacy short-payment print clone' => [true]];
    }

    #[DataProvider('usersWithoutMaintenanceControls')]
    public function test_staff_and_inactive_administrators_do_not_see_maintenance_controls(string $role, string $status): void
    {
        $user = $this->user($role, $status);
        $rfp = $this->request(['requested_by' => $user->id]);
        $record = $rfp->items()->sole()->record;
        $record->update(['created_by' => $user->id]);
        $this->actingAs($user);

        foreach ([route('lto.index'), route('lto.show', $record), route('rfp.show', $rfp)] as $url) {
            $this->followingRedirects()->get($url)->assertOk()->assertDontSee('Undo Last Step')->assertDontSee('Remove Request')->assertDontSee('Remove Vehicle');
        }
    }

    public static function usersWithoutMaintenanceControls(): array
    {
        return ['staff' => [User::ROLE_LTO_STAFF, 'active'], 'inactive administrator' => [User::ROLE_IT_ADMIN, 'inactive']];
    }

    public function test_removing_a_vehicle_keeps_its_request_snapshot_and_or_cr_but_cleans_vehicle_transfer_files(): void
    {
        $rfp = $this->request(['status' => 'Closed']);
        $item = $rfp->items()->sole();
        $record = $item->record;
        $snapshot = $record->only(['brand', 'branch', 'region', 'model', 'customer', 'cs_no']);
        $item->update(['unit_snapshot' => $snapshot]);
        $paths = $this->documents($item);
        $transfer = $this->transfer(['lto_record_id' => $record->id]);
        $transferPath = 'maintenance/vehicle-transfer.pdf';
        Storage::disk('registration_documents')->put($transferPath, '%PDF-1.4');
        $transfer->documents()->create([
            'disk' => 'registration_documents', 'path' => $transferPath, 'original_name' => 'transfer.pdf',
            'mime_type' => 'application/pdf', 'size' => 8,
        ]);

        $this->actingAs($this->admin)->delete(route('lto.destroy', $record), ['password' => 'password'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $this->assertModelMissing($record);
        $this->assertModelExists($rfp);
        $this->assertModelExists($item);
        $this->assertNull($item->fresh()->lto_record_id);
        $this->assertSame($snapshot, $item->fresh()->unit_snapshot);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
        $this->assertModelMissing($transfer);
        $this->assertDatabaseEmpty('area_transfer_documents');
        Storage::disk('registration_documents')->assertMissing($transferPath);
        $this->followingRedirects()->get(route('rfp.show', $rfp))->assertOk()->assertSee($snapshot['cs_no'])->assertSee($snapshot['customer']);
    }

    public function test_guests_must_sign_in_before_undoing_or_removing_a_request(): void
    {
        $rfp = $this->request();

        $this->post(route('rfp.undo', $rfp), $this->token($rfp))->assertRedirect(route('login'));
        $this->delete(route('rfp.destroy', $rfp), $this->token($rfp))->assertRedirect(route('login'));

        $this->assertModelExists($rfp);
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    #[DataProvider('unauthorizedUsers')]
    public function test_maintenance_requires_an_active_it_administrator(string $role, string $status): void
    {
        $rfp = $this->request();
        $user = $this->user($role, $status);

        $this->assertFalse(Gate::forUser($user)->allows('administer-processing-records'));
        $undo = $this->actingAs($user)->post(route('rfp.undo', $rfp), $this->token($rfp));
        $remove = $this->delete(route('rfp.destroy', $rfp), $this->token($rfp));
        if ($status === 'inactive') {
            $undo->assertRedirect(route('login'));
            $remove->assertRedirect(route('login'));
        } else {
            $undo->assertForbidden();
            $remove->assertForbidden();
        }

        $this->assertModelExists($rfp);
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public static function unauthorizedUsers(): array
    {
        return [
            'inactive IT administrator' => [User::ROLE_IT_ADMIN, 'inactive'],
            'LTO administrator' => [User::ROLE_LTO_ADMIN, 'active'],
            'supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active'],
            'staff' => [User::ROLE_LTO_STAFF, 'active'],
            'dealer' => [User::ROLE_DEALERS, 'active'],
        ];
    }

    #[DataProvider('undoStages')]
    public function test_undo_restores_the_previous_recorded_workflow_step(string $status, bool $approved, bool $closed, string $target): void
    {
        $rfp = $this->request([
            'status' => $status,
            'approved_by' => $approved ? $this->admin->id : null,
            'approved_date' => $approved ? '2026-10-20' : null,
            'closed_by' => $closed ? $this->admin->id : null,
            'closed_at' => $closed ? now()->subMinute() : null,
            'finished_by' => $status === 'Finished' ? $this->admin->id : null,
            'finished_at' => $status === 'Finished' ? now() : null,
        ]);

        $this->assertTrue(Gate::forUser($this->admin)->allows('administer-processing-records'));
        $this->assertSame($target, app(AdminRecordMaintenance::class)->undoTarget($rfp));
        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($target, $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->finished_at);
        $this->assertNull($rfp->fresh()->finished_by);
    }

    public static function undoStages(): array
    {
        return [
            'finish with closure audit' => ['Finished', true, true, 'Closed'],
            'legacy finish without closure audit' => ['Finished', true, false, 'Processing'],
            'closed' => ['Closed', true, true, 'Processing'],
            'processing with approval' => ['Processing', true, false, 'Approved'],
            'processing without approval' => ['Processing', false, false, 'For Approval'],
            'verification with approval' => ['To be verified', true, false, 'Approved'],
            'verification without approval' => ['To be verified', false, false, 'For Approval'],
            'released' => ['Released', true, false, 'Paid'],
            'paid with approval' => ['Paid', true, false, 'Approved'],
            'paid without approval' => ['Paid', false, false, 'For Approval'],
            'legacy accomplished' => ['Accomplished', true, false, 'Approved'],
            'approved' => ['Approved', true, false, 'For Approval'],
            'rejected' => ['Rejected', false, false, 'For Approval'],
            'cancelled' => ['Cancelled', false, false, 'For Approval'],
        ];
    }

    public function test_initial_request_has_no_previous_step_but_can_be_removed(): void
    {
        $rfp = $this->request(['status' => 'For Approval']);
        $record = $rfp->items()->sole()->record;
        $this->assertNull(app(AdminRecordMaintenance::class)->undoTarget($rfp));

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertSessionHasErrors('maintenance');
        $this->assertSame('For Approval', $rfp->fresh()->status);

        $this->delete(route('rfp.destroy', $rfp), $this->token($rfp))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($rfp);
        $this->assertModelExists($record);
    }

    public function test_missing_and_stale_state_tokens_cannot_change_or_remove_a_request(): void
    {
        $rfp = $this->request();
        $stale = $this->token($rfp);
        $rfp->update(['notes' => 'Changed after the administrator opened the page.']);
        $this->actingAs($this->admin);

        $this->post(route('rfp.undo', $rfp))->assertSessionHasErrors();
        $this->delete(route('rfp.destroy', $rfp))->assertSessionHasErrors();
        $this->post(route('rfp.undo', $rfp), $stale)->assertSessionHasErrors('maintenance');
        $this->delete(route('rfp.destroy', $rfp), $stale)->assertSessionHasErrors('maintenance');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertModelExists($rfp->items()->sole());
    }

    public function test_an_attachment_change_also_invalidates_an_open_maintenance_form(): void
    {
        $rfp = $this->request(['status' => 'Processing']);
        $stale = $this->token($rfp);
        $this->documents($rfp->items()->sole());

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $stale)
            ->assertSessionHasErrors('maintenance');

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_undoing_finish_preserves_the_preceding_closure_and_registration_documents(): void
    {
        $rfp = $this->request([
            'status' => 'Finished', 'closed_by' => $this->admin->id, 'closed_at' => now()->subMinute(),
            'finished_by' => $this->admin->id, 'finished_at' => now(),
        ]);
        $item = $rfp->items()->sole();
        $item->update(['registration_verified_by' => $this->admin->id, 'registration_verified_at' => now()->subMinute()]);
        $paths = $this->documents($item);
        $closedAt = $rfp->closed_at->toISOString();

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Closed', $rfp->fresh()->status);
        $this->assertSame($closedAt, $rfp->fresh()->closed_at->toISOString());
        $this->assertSame($this->admin->id, $rfp->fresh()->closed_by);
        $this->assertNotNull($item->fresh()->registration_verified_at);
        Storage::disk('registration_documents')->assertExists($paths);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_undoing_closure_keeps_or_cr_but_clears_closure_and_verification(): void
    {
        $rfp = $this->request(['status' => 'Closed', 'closed_by' => $this->admin->id, 'closed_at' => now()]);
        $item = $rfp->items()->sole();
        $item->update(['registration_verified_by' => $this->admin->id, 'registration_verified_at' => now()]);
        $paths = $this->documents($item);

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_by);
        $this->assertNull($rfp->fresh()->closed_at);
        $this->assertNull($item->fresh()->registration_verified_by);
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
    }

    public function test_undoing_approval_clears_approval_and_short_payment_decision_metadata(): void
    {
        $rfp = $this->request([
            'approved_by' => $this->admin->id, 'approved_date' => '2026-10-20',
            'short_payment_decision' => 'allowed', 'short_payment_decided_by' => $this->admin->id,
            'short_payment_decided_at' => now(), 'short_payment_decision_notes' => 'Approved extras.',
        ]);

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertRedirect()->assertSessionHasNoErrors();

        $saved = $rfp->fresh();
        $this->assertSame('For Approval', $saved->status);
        foreach (['approved_by', 'approved_date', 'short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at', 'short_payment_decision_notes'] as $field) {
            $this->assertNull($saved->{$field}, $field.' must be cleared when approval is undone.');
        }
    }

    public function test_removing_a_request_preserves_vehicles_and_cleans_its_documents_after_commit(): void
    {
        $rfp = $this->request(['status' => 'Closed']);
        $item = $rfp->items()->sole();
        $record = $item->record;
        $record->update(['status' => 'Closed', 'yana_status' => 'Registered', 'request_series_code' => $rfp->request_series_code]);
        $paths = $this->documents($item);
        $other = $this->request();
        $otherPaths = $this->documents($other->items()->sole());

        DB::transaction(function () use ($rfp, $item, $paths) {
            $this->actingAs($this->admin)->delete(route('rfp.destroy', $rfp), $this->token($rfp))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertModelMissing($rfp);
            $this->assertModelMissing($item);
            Storage::disk('registration_documents')->assertExists($paths);
        });

        $this->assertModelExists($record);
        $this->assertSame('Encoded', $record->fresh()->status);
        $this->assertSame('For Request', $record->fresh()->yana_status);
        $this->assertNull($record->fresh()->request_series_code);
        Storage::disk('registration_documents')->assertMissing($paths);
        Storage::disk('registration_documents')->assertExists($otherPaths);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_rolled_back_request_removal_keeps_its_database_records_and_private_files(): void
    {
        $rfp = $this->request(['status' => 'Processing']);
        $item = $rfp->items()->sole();
        $paths = $this->documents($item);

        try {
            DB::transaction(function () use ($rfp, $paths) {
                $this->actingAs($this->admin)->delete(route('rfp.destroy', $rfp), $this->token($rfp))
                    ->assertRedirect()->assertSessionHasNoErrors();
                Storage::disk('registration_documents')->assertExists($paths);
                throw new RuntimeException('Simulated removal rollback.');
            });
            $this->fail('The simulated removal must roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated removal rollback.', $exception->getMessage());
        }

        DB::transaction(fn () => $this->user(User::ROLE_LTO_STAFF));
        $this->assertModelExists($rfp);
        $this->assertModelExists($item);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
    }

    public function test_removing_one_registration_restores_the_remaining_registration_state(): void
    {
        $remaining = $this->request(['status' => 'Closed', 'request_series_code' => 'Hon NCR 10 010 26']);
        $record = $remaining->items()->sole()->record;
        $remove = $this->request(['status' => 'For Approval']);
        $remove->items()->sole()->update(['lto_record_id' => $record->id]);
        $record->update(['status' => 'Funds Requested', 'request_series_code' => $remove->request_series_code]);

        $this->actingAs($this->admin)->delete(route('rfp.destroy', $remove), $this->token($remove))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertModelExists($remaining);
        $this->assertSame('Under Registration', $record->fresh()->status);
        $this->assertSame($remaining->request_series_code, $record->fresh()->request_series_code);
    }

    #[DataProvider('childStatuses')]
    public function test_a_source_registration_cannot_be_removed_while_any_linked_request_exists(string $childStatus): void
    {
        $source = $this->request(['status' => 'Closed']);
        $child = $this->request(['request_type' => 'LTO Fees - Short Payment', 'source_rfp_id' => $source->id, 'status' => $childStatus]);

        $this->actingAs($this->admin)->delete(route('rfp.destroy', $source), $this->token($source))
            ->assertSessionHasErrors('maintenance');

        $this->assertModelExists($source);
        $this->assertSame($source->id, $child->fresh()->source_rfp_id);
    }

    public static function childStatuses(): array
    {
        return [['For Approval'], ['Paid'], ['Cancelled'], ['Rejected']];
    }

    public function test_live_short_payments_block_registration_rollback_but_allow_undoing_only_finish(): void
    {
        $source = $this->request(['status' => 'Finished', 'closed_by' => $this->admin->id, 'closed_at' => now(), 'finished_at' => now(), 'finished_by' => $this->admin->id]);
        $this->request(['request_type' => 'LTO Fees - Short Payment', 'source_rfp_id' => $source->id, 'status' => 'Paid']);
        $this->actingAs($this->admin)->post(route('rfp.undo', $source), $this->token($source))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Closed', $source->fresh()->status);

        $this->post(route('rfp.undo', $source), $this->token($source))->assertSessionHasErrors('maintenance');
        $this->assertSame('Closed', $source->fresh()->status);
    }

    #[DataProvider('closedSourceStages')]
    public function test_undoing_a_paid_short_payment_reopens_its_closed_source_without_removing_or_cr(string $sourceStatus): void
    {
        $source = $this->request([
            'status' => $sourceStatus, 'closed_by' => $this->admin->id, 'closed_at' => now()->subMinute(),
            'finished_by' => $sourceStatus === 'Finished' ? $this->admin->id : null,
            'finished_at' => $sourceStatus === 'Finished' ? now() : null,
        ]);
        $item = $source->items()->sole();
        $item->update(['registration_verified_by' => $this->admin->id, 'registration_verified_at' => now()]);
        $paths = $this->documents($item);
        $short = $this->request([
            'request_type' => 'LTO Fees - Short Payment', 'source_rfp_id' => $source->id,
            'status' => 'Paid', 'approved_by' => $this->admin->id, 'approved_date' => '2026-10-20',
        ]);
        $short->items()->sole()->update(['lto_record_id' => $item->lto_record_id]);

        $this->actingAs($this->admin)->post(route('rfp.undo', $short), $this->token($short))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Approved', $short->fresh()->status);
        $this->assertSame('Processing', $source->fresh()->status);
        foreach (['closed_by', 'closed_at', 'finished_by', 'finished_at'] as $field) {
            $this->assertNull($source->fresh()->{$field});
        }
        $this->assertNull($item->fresh()->registration_verified_by);
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
    }

    public static function closedSourceStages(): array
    {
        return [['Closed'], ['Finished']];
    }

    public function test_undo_and_removal_update_short_payment_companions_without_charge_items(): void
    {
        $source = $this->request(['status' => 'Closed', 'closed_by' => $this->admin->id, 'closed_at' => now()]);
        $charged = $source->items()->sole()->record;
        $companion = $charged->replicate();
        $companion->cs_no = (string) Str::uuid();
        $companion->save();
        $source->items()->create(['lto_record_id' => $companion->id, 'amount' => 800]);
        $short = $this->request([
            'request_type' => 'LTO Fees - Short Payment', 'status' => 'Paid', 'source_rfp_id' => $source->id,
            'approved_by' => $this->admin->id, 'approved_date' => '2026-10-20',
            'rate_snapshot' => ['short_payment_record_ids' => [$charged->id, $companion->id]],
        ]);
        $short->items()->sole()->update(['lto_record_id' => $charged->id]);
        foreach ([$charged, $companion] as $record) {
            $record->update(['status' => 'Closed', 'short_payment_status' => 'Paid', 'request_series_code' => $short->request_series_code]);
        }

        $this->actingAs($this->admin)->post(route('rfp.undo', $short), $this->token($short))
            ->assertRedirect()->assertSessionHasNoErrors();

        foreach ([$charged, $companion] as $record) {
            $this->assertSame('For Short Payment', $record->fresh()->status);
            $this->assertSame('Approved', $record->fresh()->short_payment_status);
        }
        $this->assertSame(0, $short->items()->where('lto_record_id', $companion->id)->count());

        $this->delete(route('rfp.destroy', $short), $this->token($short))
            ->assertRedirect()->assertSessionHasNoErrors();

        foreach ([$charged, $companion] as $record) {
            $this->assertSame('Under Registration', $record->fresh()->status);
            $this->assertSame('None', $record->fresh()->short_payment_status);
            $this->assertSame($source->request_series_code, $record->fresh()->request_series_code);
        }
    }

    public function test_removal_cleans_request_transfer_files_but_preserves_vehicle_transfer_history(): void
    {
        $rfp = $this->request();
        $record = $rfp->items()->sole()->record;
        $requestTransfer = $this->transfer(['payment_request_id' => $rfp->id]);
        $vehicleTransfer = $this->transfer(['lto_record_id' => $record->id]);
        foreach ([$requestTransfer, $vehicleTransfer] as $transfer) {
            $path = 'maintenance/transfers/'.$transfer->id.'.pdf';
            Storage::disk('registration_documents')->put($path, '%PDF-1.4');
            $transfer->documents()->create([
                'disk' => 'registration_documents', 'path' => $path, 'original_name' => 'transfer.pdf',
                'mime_type' => 'application/pdf', 'size' => 8,
            ]);
        }
        $requestDocument = $requestTransfer->documents()->sole();
        $vehicleDocument = $vehicleTransfer->documents()->sole();

        $this->actingAs($this->admin)->delete(route('rfp.destroy', $rfp), $this->token($rfp))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertModelMissing($requestTransfer);
        $this->assertModelMissing($requestDocument);
        Storage::disk('registration_documents')->assertMissing($requestDocument->path);
        $this->assertModelExists($vehicleTransfer);
        $this->assertModelExists($vehicleDocument);
        Storage::disk('registration_documents')->assertExists($vehicleDocument->path);
    }

    #[DataProvider('pendingTransferTargets')]
    public function test_pending_request_or_vehicle_transfers_block_maintenance(bool $vehicleTransfer): void
    {
        $rfp = $this->request();
        $transfer = $this->transfer([
            $vehicleTransfer ? 'lto_record_id' : 'payment_request_id' => $vehicleTransfer ? $rfp->items()->sole()->lto_record_id : $rfp->id,
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);

        $this->actingAs($this->admin)->post(route('rfp.undo', $rfp), $this->token($rfp))
            ->assertSessionHasErrors('maintenance');
        $this->delete(route('rfp.destroy', $rfp), $this->token($rfp))->assertSessionHasErrors('maintenance');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertModelExists($transfer);
    }

    public static function pendingTransferTargets(): array
    {
        return ['request transfer' => [false], 'vehicle transfer' => [true]];
    }

    private function transfer(array $attributes): AreaTransferRequest
    {
        return AreaTransferRequest::create(array_replace([
            'from_area' => 'NCR', 'to_area' => 'CEBU', 'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $this->admin->id,
        ], $attributes));
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create(['role' => $role, 'status' => $status, 'region' => 'NCR']);
    }

    private function request(array $attributes = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'MAINTENANCE-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'Hon NCR 10 '.str_pad((string) (PaymentRequest::count() + 1), 3, '0', STR_PAD_LEFT).' 26',
            'brand' => 'HONDA', 'from_region' => 'NCR',
            'requested_by' => $this->admin->id, 'requested_date' => '2026-10-20',
            'total_amount' => 800, 'status' => 'Approved',
        ], $attributes));
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Maintenance Customer', 'cs_no' => (string) Str::uuid(),
            'status' => 'Funds Requested', 'request_series_code' => $rfp->request_series_code,
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => 800]);

        return $rfp;
    }

    private function documents(PaymentRequestItem $item): array
    {
        $paths = [];
        foreach (VehicleRegistrationDocument::TYPES as $type => $label) {
            $path = 'maintenance/'.$item->id.'/'.$type.'.pdf';
            Storage::disk('registration_documents')->put($path, '%PDF-1.4');
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 8,
                'uploaded_by' => $this->admin->id,
            ]);
            $paths[] = $path;
        }

        return $paths;
    }

    private function token(PaymentRequest $rfp): array
    {
        return [
            'state_token' => app(AdminRecordMaintenance::class)->stateToken($rfp->fresh()),
            'password' => 'password',
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
