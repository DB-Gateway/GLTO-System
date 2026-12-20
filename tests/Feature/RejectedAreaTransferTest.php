<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\AdminTransferUndo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class RejectedAreaTransferTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $region = 'NCR', string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }

    private function document(string $name = 'support.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 10, 'application/pdf');
    }

    private function rejected(User $source, int $documents = 1): AreaTransferRequest
    {
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'RETRY-'.uniqid(),
            'customer' => 'Transfer Customer', 'region' => 'NCR', 'branch' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $source->id,
        ]);
        $this->actingAs($source)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'transfer_notes' => 'Please register in Cebu.',
            'documents' => array_map(fn ($index) => $this->document('original-'.$index.'.pdf'), range(1, $documents)),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $transfer = $vehicle->transferRequests()->sole();
        $this->actingAs($this->user('CEBU', User::ROLE_LTO_SUPERVISOR))->post(route('transfers.reject', $transfer), [
            'response_notes' => 'Please attach the corrected endorsement.',
        ])->assertSessionHas('success');

        return $transfer->fresh(['documents', 'vehicle']);
    }

    public function test_source_can_add_rejected_attachments_but_cannot_remove_previously_sent_files(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source, 2);
        $removed = $transfer->documents->first();
        $retained = $transfer->documents->last();

        $this->actingAs($source)->post(route('transfers.documents.update', $transfer), [
            'remove_documents' => [$removed->id], 'documents' => [$this->document('corrected.pdf'), $this->document('endorsement.pdf')],
        ])->assertSessionHasErrors('remove_documents');
        $this->assertCount(2, $transfer->fresh()->documents);
        $this->post(route('transfers.documents.update', $transfer), [
            'documents' => [$this->document('corrected.pdf'), $this->document('endorsement.pdf')],
        ])->assertRedirect($this->transferUrl($transfer, $source, '#transfer-attachments'))->assertSessionHasNoErrors();

        $transfer->refresh();
        $this->assertSame('Rejected', $transfer->status);
        $this->assertSame('Please attach the corrected endorsement.', $transfer->response_notes);
        $this->assertCount(4, $transfer->documents);
        $this->assertDatabaseHas('area_transfer_documents', ['id' => $removed->id]);
        Storage::disk('local')->assertExists($removed->path);
        Storage::disk('local')->assertExists($retained->path);
        foreach ($transfer->documents as $document) {
            Storage::disk('local')->assertExists($document->path);
        }
    }

    public function test_resubmission_preserves_rejection_history_and_copies_retained_attachments(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source, 2);
        $excluded = $transfer->documents->first();
        $retained = $transfer->documents->last();
        $response = $this->actingAs($source)->post(route('transfers.resubmit', $transfer), [
            'to_area' => 'CEBU', 'transfer_notes' => 'Corrected endorsement attached.',
            'documents' => [$this->document('corrected.pdf')],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $retry = AreaTransferRequest::latest('id')->first();
        $response->assertRedirect($this->transferUrl($retry, $source));
        $this->assertNotSame($transfer->id, $retry->id);
        $this->assertSame('Awaiting Approval', $retry->status);
        $this->assertSame('NCR', $retry->from_area);
        $this->assertSame('CEBU', $retry->to_area);
        $this->assertSame($source->id, $retry->requested_by);
        $this->assertSame('Corrected endorsement attached.', $retry->transfer_notes);
        $this->assertNull($retry->response_notes);
        $this->assertCount(3, $retry->documents);
        $this->assertNotNull($retry->documents->firstWhere('original_name', $excluded->original_name));
        $copy = $retry->documents->firstWhere('original_name', $retained->original_name);
        $this->assertNotSame($copy->path, $retained->path);
        $this->assertSame(Storage::disk('local')->get($retained->path), Storage::disk('local')->get($copy->path));
        $this->assertSame('Rejected', $transfer->fresh()->status);
        $this->assertSame('Please attach the corrected endorsement.', $transfer->fresh()->response_notes);
        $this->assertCount(2, $transfer->fresh()->documents);
        Storage::disk('local')->assertExists($excluded->path);
        $vehicle = $transfer->vehicle->fresh();
        $this->assertSame('Awaiting Approval', $vehicle->transfer_status);
        $this->assertSame('NCR', $vehicle->region);
        $this->assertSame($retry->id, $vehicle->activeTransferRequest->id);

        $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU'])->assertForbidden();
        $this->post(route('transfers.documents.update', $transfer), ['documents' => [$this->document()]])->assertForbidden();
        $this->assertDatabaseCount('area_transfer_requests', 2);
    }

    public function test_retry_can_choose_another_destination_and_be_accepted_normally(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $this->actingAs($source)->post(route('transfers.resubmit', $transfer), [
            'to_area' => 'DAVAO', 'transfer_notes' => 'Route to Davao instead.',
        ])->assertSessionHasNoErrors();
        $retry = AreaTransferRequest::latest('id')->first();

        $destination = $this->user('DAVAO', User::ROLE_LTO_SUPERVISOR);
        $this->actingAs($destination)->post(route('transfers.accept', $retry), ['return_to' => 'transfer', 'assigned_to' => $destination->id])
            ->assertRedirect($this->transferUrl($retry, $destination))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Accepted', $retry->fresh()->status);
        $this->assertSame('DAVAO', $retry->vehicle->fresh()->region);
        $this->assertSame('Rejected', $transfer->fresh()->status);
    }

    public function test_only_source_requester_or_source_supervisor_can_change_rejected_documents(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $unauthorized = [
            $this->user(), $this->user('CEBU'), $this->user('CEBU', User::ROLE_LTO_SUPERVISOR),
            $this->user('DAVAO', User::ROLE_LTO_SUPERVISOR), $this->user('NCR', User::ROLE_IT_ADMIN),
        ];
        foreach ($unauthorized as $user) {
            $this->actingAs($user)->post(route('transfers.documents.update', $transfer), ['documents' => [$this->document()]])->assertForbidden();
            $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU'])->assertForbidden();
        }
        $this->actingAs($this->user('NCR', User::ROLE_LTO_SUPERVISOR))->post(route('transfers.documents.update', $transfer), [
            'documents' => [$this->document('supervisor.pdf')],
        ])->assertSessionHasNoErrors();
        $this->assertCount(2, $transfer->fresh()->documents);
        $this->actingAs($source->forceFill(['status' => 'inactive']))->postJson(route('transfers.documents.update', $transfer))->assertUnauthorized();
    }

    public function test_processed_or_superseded_rejections_cannot_be_changed(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $transfer->vehicle->update(['status' => 'Under Registration']);
        $this->actingAs($source)->post(route('transfers.documents.update', $transfer), ['documents' => [$this->document()]])->assertForbidden();
        $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU'])->assertForbidden();

        $transfer->vehicle->update(['status' => 'Encoded']);
        $later = $transfer->replicate()->fill(['to_area' => 'DAVAO']);
        $later->save();
        $this->post(route('transfers.documents.update', $transfer), ['documents' => [$this->document()]])->assertForbidden();
        $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU'])->assertForbidden();
    }

    public function test_attachment_additions_validate_new_file_count_type_size_and_preserve_previous_files(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source, 10);
        $eleven = array_map(fn ($index) => $this->document('new-'.$index.'.pdf'), range(1, 11));
        $this->actingAs($source)->post(route('transfers.documents.update', $transfer), ['documents' => $eleven])
            ->assertSessionHasErrors('documents');
        $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU', 'transfer_notes' => 'Corrected files added.', 'documents' => $eleven])
            ->assertSessionHasErrors('documents');
        $other = $this->rejected($source);
        $this->actingAs($source)->post(route('transfers.documents.update', $transfer), ['remove_documents' => [$other->documents->first()->id]])
            ->assertSessionHasErrors('remove_documents');
        foreach ([UploadedFile::fake()->create('bad.php', 1, 'application/x-httpd-php'), UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')] as $file) {
            $this->post(route('transfers.documents.update', $other), ['documents' => [$file]])->assertSessionHasErrors('documents.0');
        }
        $this->post(route('transfers.resubmit', $other), ['to_area' => 'NCR', 'transfer_notes' => 'Updated instructions.'])->assertSessionHasErrors('to_area');
        $this->post(route('transfers.resubmit', $other), ['to_area' => 'CEBU'])->assertSessionHasErrors('transfer_notes');
        $this->assertCount(10, $transfer->fresh()->documents);
        $this->assertCount(1, $other->fresh()->documents);
        $this->assertDatabaseCount('area_transfer_requests', 2);
    }

    public function test_failed_attachment_addition_keeps_original_files_and_metadata(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $original = $transfer->documents->first();
        $storage = Storage::disk('local');
        $failing = Mockery::mock(FilesystemAdapter::class);
        $failing->shouldReceive('putFileAs')->once()->andReturn(false);
        $failing->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => $storage->delete($path));
        Storage::set('local', $failing);

        $this->actingAs($source)->post(route('transfers.documents.update', $transfer), [
            'documents' => [$this->document('replacement.pdf')],
        ])->assertSessionHasErrors('documents');

        $this->assertDatabaseHas('area_transfer_documents', ['id' => $original->id, 'path' => $original->path]);
        $this->assertCount(1, $storage->allFiles('transfer-documents'));
        $storage->assertExists($original->path);
        $this->assertSame('Rejected', $transfer->vehicle->fresh()->transfer_status);
    }

    public function test_document_preview_uses_the_download_access_rules_and_inline_headers(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $document = $transfer->documents->first();
        $preview = route('transfers.documents.preview', [$transfer, $document]);
        foreach ([$source, $this->user('CEBU'), $this->user('NCR', User::ROLE_IT_ADMIN)] as $user) {
            $this->actingAs($user)->get($preview)->assertOk()->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Disposition', 'inline; filename=original-1.pdf');
        }
        $this->actingAs($this->user('DAVAO'))->get($preview)->assertForbidden();
        $other = $this->rejected($source);
        $this->actingAs($source)->get(route('transfers.documents.preview', [$other, $document]))->assertNotFound();
        $document->update(['mime_type' => 'application/vnd.ms-excel']);
        $this->get($preview)->assertStatus(415);
        Storage::disk('local')->delete($document->path);
        $this->get($preview)->assertNotFound();
    }

    public function test_failed_retry_keeps_rejection_history_and_removes_copied_files(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $original = $transfer->documents->first();
        $storage = Storage::disk('local');
        $failing = Mockery::mock(FilesystemAdapter::class);
        $failing->shouldReceive('readStream')->twice()->andReturnUsing(fn ($path) => $storage->readStream($path));
        $failing->shouldReceive('put')->once()->andReturnUsing(fn (...$arguments) => $storage->put(...$arguments));
        $failing->shouldReceive('putFileAs')->once()->andReturn(false);
        $failing->shouldReceive('delete')->twice()->andReturnUsing(fn ($path) => $storage->delete($path));
        Storage::set('local', $failing);

        $this->actingAs($source)->post(route('transfers.resubmit', $transfer), [
            'to_area' => 'CEBU', 'transfer_notes' => 'Additional correction attached.', 'documents' => [$this->document('correction.pdf')],
        ])->assertSessionHasErrors('documents');

        $this->assertDatabaseCount('area_transfer_requests', 1);
        $this->assertDatabaseCount('area_transfer_documents', 1);
        $this->assertSame('Rejected', $transfer->vehicle->fresh()->transfer_status);
        $this->assertSame('Please attach the corrected endorsement.', $transfer->fresh()->response_notes);
        $this->assertCount(1, $storage->allFiles('transfer-documents'));
        $storage->assertExists($original->path);
    }

    public function test_rejection_from_transfer_show_returns_to_its_rejection_details(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $this->actingAs($source)->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU', 'transfer_notes' => 'Updated documents and instructions.'])->assertSessionHasNoErrors();
        $retry = AreaTransferRequest::latest('id')->first();

        $this->actingAs($this->user('CEBU', User::ROLE_LTO_SUPERVISOR))->post(route('transfers.reject', $retry), [
            'return_to' => 'transfer', 'response_notes' => 'The corrected document is still incomplete.',
        ])->assertRedirect($this->transferUrl($retry, $this->user('CEBU', User::ROLE_LTO_SUPERVISOR)))->assertSessionHas('success');
        $this->assertSame('Rejected', $retry->fresh()->status);
        $this->assertSame('The corrected document is still incomplete.', $retry->fresh()->response_notes);
    }

    public function test_retry_can_add_files_after_ten_original_attachments_without_losing_any_previous_file(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source, 10);
        $originals = $transfer->documents->pluck('original_name')->all();
        $this->actingAs($source)->post(route('transfers.resubmit', $transfer), [
            'to_area' => 'CEBU', 'transfer_notes' => 'Corrected endorsement in the additional attachment.',
            'documents' => [$this->document('additional-correction.pdf')],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $retry = AreaTransferRequest::latest('id')->first();
        $this->assertCount(11, $retry->documents);
        foreach ($originals as $name) {
            $this->assertNotNull($retry->documents->firstWhere('original_name', $name));
        }
        $this->assertCount(10, $transfer->fresh()->documents);
    }

    public function test_rejected_cancellation_preserves_rejection_and_files_while_releasing_the_vehicle(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $rejectedAt = $transfer->responded_at->toIso8601String();
        $rejectedBy = $transfer->responded_by;
        $this->actingAs($source)->post(route('transfers.cancel', $transfer), [
            'return_to' => 'transfer', 'response_notes' => 'Keep processing in the original area.',
        ])->assertRedirect($this->transferUrl($transfer, $source))->assertSessionHas('success');
        $transfer->refresh();
        $this->assertSame('Cancelled', $transfer->status);
        $this->assertSame('Please attach the corrected endorsement.', $transfer->response_notes);
        $this->assertSame($rejectedAt, $transfer->responded_at->toIso8601String());
        $this->assertSame($rejectedBy, $transfer->responded_by);
        $this->assertSame('cancel_rejected', $transfer->undo_history[0]['action']);
        $this->assertSame($source->id, $transfer->undo_history[0]['cancelled_by']);
        $this->assertSame('Keep processing in the original area.', $transfer->undo_history[0]['reason']);
        $this->assertFalse($transfer->vehicle->fresh()->isAwaitingTransfer());
        $this->assertCount(1, $transfer->documents);
        Storage::disk('local')->assertExists($transfer->documents->first()->path);
        $this->post(route('transfers.resubmit', $transfer), ['to_area' => 'CEBU', 'transfer_notes' => 'Too late.'])->assertForbidden();
    }

    public function test_only_source_requester_or_supervisor_can_cancel_the_latest_rejected_attempt(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        foreach ([$this->user(), $this->user('CEBU'), $this->user('CEBU', User::ROLE_LTO_SUPERVISOR)] as $other) {
            $this->actingAs($other)->post(route('transfers.cancel', $transfer))->assertForbidden();
        }
        $this->actingAs($source)->post(route('transfers.resubmit', $transfer), [
            'to_area' => 'CEBU', 'transfer_notes' => 'Corrected request.',
        ])->assertSessionHasNoErrors();
        $this->post(route('transfers.cancel', $transfer))->assertForbidden();
        $retry = AreaTransferRequest::latest('id')->first();
        $this->actingAs($this->user('CEBU', User::ROLE_LTO_SUPERVISOR))->post(route('transfers.reject', $retry))->assertSessionHas('success');
        $this->actingAs($this->user('NCR', User::ROLE_LTO_SUPERVISOR))->post(route('transfers.cancel', $retry))->assertSessionHas('success');
        $this->assertSame('Cancelled', $retry->fresh()->status);
    }

    public function test_rejected_transfers_cannot_bypass_correction_through_the_new_transfer_form(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $this->actingAs($source)->get(route('transfers.index'))->assertOk()
            ->assertViewHas('transferableVehicleIds', fn ($ids) => ! in_array($transfer->lto_record_id, $ids, true));
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $transfer->lto_record_id,
            'to_area' => 'DAVAO',
        ])->assertRedirect($this->transferUrl($transfer, $source, '#transfer-reason'))->assertSessionHas('error');
        $this->assertDatabaseCount('area_transfer_requests', 1);
        $this->assertCount(1, $transfer->fresh()->documents);
    }

    public function test_admin_undo_of_rejected_cancellation_restores_rejection_and_marks_cancellation_undone(): void
    {
        $source = $this->user();
        $transfer = $this->rejected($source);
        $rejectedBy = $transfer->responded_by;
        $this->actingAs($source)->post(route('transfers.cancel', $transfer))->assertSessionHas('success');
        $admin = $this->user('NCR', User::ROLE_IT_ADMIN);
        $undo = app(AdminTransferUndo::class);
        $undo->undo($transfer->fresh(), $admin, $undo->stateToken($transfer->fresh()));
        $transfer->refresh();
        $this->assertSame('Rejected', $transfer->status);
        $this->assertSame('Please attach the corrected endorsement.', $transfer->response_notes);
        $this->assertSame($rejectedBy, $transfer->responded_by);
        $this->assertSame($admin->id, $transfer->undo_history[0]['undone_by']);
        $this->assertNotEmpty($transfer->undo_history[0]['undone_at']);
        $this->assertTrue($transfer->vehicle->fresh()->isAwaitingTransfer());
        $this->assertTrue($transfer->fresh()->canBeResubmittedBy($source));
    }

    private function transferUrl(AreaTransferRequest $transfer, User $user, string $hash = '#section-transfer'): string
    {
        return \App\Support\UnifiedShowUrl::forTransfer(
            $transfer,
            user: $user,
            params: ['from' => \App\Support\NavigationContext::TRANSFERS],
            hash: $hash,
        );
    }
}
