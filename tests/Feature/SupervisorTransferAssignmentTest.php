<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SupervisorTransferAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_unassigned_accepted_transfer_is_supervisor_only_and_history_offers_assignment(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        foreach ([$first, $second] as $staff) {
            $this->assertAccess($staff, $transfer, false);
            $this->actingAs($staff)->get(route('transfers.index', ['tab' => 'history']))->assertOk()
                ->assertViewHas('historyTransfers', fn ($rows) => $rows->isEmpty());
        }
        $this->actingAs($supervisor)->get(route('transfers.index', ['tab' => 'history']))->assertOk()
            ->assertSee('Unassigned');
        $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertSee('action="'.route('transfers.assign', $transfer).'"', false)
            ->assertSee($first->name)->assertSee($second->name)->assertSee('(Myself)');
    }

    public function test_assignee_choices_include_only_active_local_staff_and_the_current_supervisor(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->pending();
        $alias = $this->user(User::ROLE_LTO_STAFF, ' sl ');
        $this->user(User::ROLE_LTO_STAFF, 'DAVAO');
        $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON', 'inactive');
        $this->user(User::ROLE_LTO_SUPERVISOR);
        $this->user(User::ROLE_DEALERS);
        $response = $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertViewHas('transferSection.assignees', function ($users) use ($supervisor, $first, $second, $alias) {
                $this->assertEqualsCanonicalizing([$supervisor->id, $first->id, $second->id, $alias->id], $users->modelKeys());

                return true;
            });
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//select[@name="assigned_to" and @id="transfer_review_assignee" and @required]')->length);
        $this->assertSame(0, $xpath->query('//input[@id="request_series_code_incoming_'.$transfer->id.'"]')->length);
    }

    public function test_assignment_redirect_opens_the_selected_transfer_on_its_history_page(): void
    {
        [$transfer, $supervisor, $staff] = $this->accepted();
        for ($index = 0; $index < 26; $index++) {
            AreaTransferRequest::create([
                'from_area' => 'NCR', 'to_area' => 'SOUTH LUZON', 'status' => AreaTransferRequest::STATUS_REJECTED,
                'requested_by' => $supervisor->id, 'created_at' => now()->addMinute(),
            ]);
        }
        $this->assign($supervisor, $transfer, $staff);
        $this->get(route('transfers.index', ['tab' => 'history', 'selected_history' => $transfer->id]))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->currentPage() === 2 && $rows->contains('id', $transfer->id));
        $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertSee('action="'.route('transfers.assign', $transfer).'"', false)
            ->assertSee('Undo last assignment');
    }

    public function test_assign_reassign_and_undo_replace_access_and_keep_the_original_creator(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $creatorId = $transfer->vehicle->created_by;
        $this->assign($supervisor, $transfer, $first);
        $this->assertAccess($first, $transfer, true);
        $this->assertAccess($second, $transfer, false);

        $this->assign($supervisor, $transfer, $second);
        $this->assertAccess($first, $transfer, false);
        $this->assertAccess($second, $transfer, true);
        $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertSee('Undo last assignment');

        $this->undo($supervisor, $transfer);
        $this->assertAccess($first, $transfer, true);
        $this->assertAccess($second, $transfer, false);
        $this->undo($supervisor, $transfer);
        $this->assertAccess($first, $transfer, false);
        $this->assertNull($transfer->fresh()->assigned_to);
        $this->assertSame($creatorId, $transfer->vehicle->fresh()->created_by);
        $this->assertSame($supervisor->id, $transfer->fresh()->assigned_by);
        $this->assertSame(4, $transfer->fresh()->assignment_version);
        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $transfer->fresh()->status);
    }

    public function test_supervisor_can_assign_to_themselves_and_then_to_staff(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $this->assign($supervisor, $transfer, $supervisor);
        $this->assertAccess($first, $transfer, false);
        $this->assertAccess($second, $transfer, false);
        $this->actingAs($supervisor)->get(route('lto.show', $transfer->lto_record_id))->assertOk()
            ->assertSee('>Reassign</summary>', false);
        $this->assign($supervisor, $transfer, $first);
        $this->assertAccess($first, $transfer, true);
        $this->undo($supervisor, $transfer);
        $this->assertSame($supervisor->id, $transfer->fresh()->assigned_to);
        $this->assertAccess($first, $transfer, false);
    }

    public function test_only_destination_supervisors_can_assign_or_undo(): void
    {
        [$transfer, $supervisor, $first] = $this->accepted();
        $this->assign($supervisor, $transfer, $first);
        $unauthorized = [
            $first,
            $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR'),
            $this->user(User::ROLE_IT_ADMIN),
            $this->user(User::ROLE_LTO_ADMIN),
            $this->user(User::ROLE_DEALERS),
            $this->user(User::ROLE_GM),
            $this->user(User::ROLE_LTO_SUPERVISOR, 'SOUTH LUZON', 'inactive'),
        ];
        foreach ($unauthorized as $viewer) {
            $response = $this->actingAs($viewer)->post(route('transfers.assign', $transfer), [
                'assigned_to' => $viewer->id, 'assignment_version' => 1,
            ]);
            $undoResponse = $this->post(route('transfers.assignment.undo', $transfer), ['assignment_version' => 1]);
            if ($viewer->status !== 'active') {
                $response->assertRedirect(route('login'));
                $undoResponse->assertRedirect(route('login'));
            } else {
                $response->assertForbidden();
                $undoResponse->assertForbidden();
            }
        }
        $this->assertSame($first->id, $transfer->fresh()->assigned_to);
    }

    public function test_history_assignment_button_and_drawer_are_only_shown_to_the_destination_supervisor(): void
    {
        [$transfer, $supervisor, $staff] = $this->accepted();
        $this->assign($supervisor, $transfer, $staff);

        foreach ([$transfer->requestedBy, $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR'), $staff] as $viewer) {
            $this->actingAs($viewer)->get(route('transfers.index'))->assertOk()
                ->assertSee('data-transfer-id="'.$transfer->id.'"', false)
                ->assertDontSee('data-transfer-assign-toggle="'.$transfer->id.'"', false)
                ->assertDontSee('data-transfer-assign-row="'.$transfer->id.'"', false);
        }

        $this->actingAs($supervisor)->followingRedirects()->get(route('transfers.show', $transfer))->assertOk()
            ->assertSee('action="'.route('transfers.assign', $transfer).'"', false)
            ->assertSee('>Reassign</summary>', false);
    }

    public function test_invalid_assignees_and_stale_changes_leave_the_assignment_unchanged(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $this->assign($supervisor, $transfer, $first);
        foreach ([
            $this->user(User::ROLE_LTO_STAFF, 'DAVAO')->id,
            $this->user(User::ROLE_LTO_STAFF, 'SOUTH LUZON', 'inactive')->id,
            $this->user(User::ROLE_LTO_SUPERVISOR)->id,
            $this->user(User::ROLE_DEALERS)->id,
            999999,
        ] as $id) {
            $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
                'assigned_to' => $id, 'assignment_version' => 1,
            ])->assertSessionHasErrors('assigned_to');
        }
        $this->post(route('transfers.assign', $transfer), ['assigned_to' => $second->id, 'assignment_version' => 0])
            ->assertSessionHasErrors('assignment_version');
        $this->post(route('transfers.assignment.undo', $transfer), ['assignment_version' => 0])
            ->assertSessionHasErrors('assignment_version');
        $this->post(route('transfers.assign', $transfer), ['assigned_to' => $second->id])
            ->assertSessionHasErrors('assignment_version');
        $this->assertSame($first->id, $transfer->fresh()->assigned_to);
        $this->assertSame(1, $transfer->fresh()->assignment_version);
    }

    public function test_undo_without_history_or_to_an_inactive_staff_member_is_rejected(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $this->actingAs($supervisor)->post(route('transfers.assignment.undo', $transfer), ['assignment_version' => 0])
            ->assertSessionHasErrors('assigned_to');
        $this->assign($supervisor, $transfer, $first);
        $this->assign($supervisor, $transfer, $second);
        $first->update(['status' => 'inactive']);
        $this->actingAs($supervisor)->post(route('transfers.assignment.undo', $transfer), ['assignment_version' => 2])
            ->assertSessionHasErrors('assigned_to');
        $this->assertSame($second->id, $transfer->fresh()->assigned_to);
        $this->assertCount(2, $transfer->fresh()->assignment_history);
    }

    public function test_incoming_acceptance_can_assign_staff_and_rejects_an_out_of_area_assignee_atomically(): void
    {
        [$transfer, $supervisor, $staff] = $this->pending();
        $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), [
            'assigned_to' => $this->user(User::ROLE_LTO_STAFF, 'DAVAO')->id,
        ])->assertSessionHasErrors('assigned_to');
        $this->assertTrue($transfer->fresh()->isAwaitingApproval());
        $this->assertSame('NCR', $transfer->vehicle->fresh()->region);
        $this->post(route('transfers.accept', $transfer), ['assigned_to' => $staff->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertRedirect(route('transfers.index', ['tab' => 'history', 'selected_history' => $transfer->id]));
        $this->assertSame($staff->id, $transfer->fresh()->assigned_to);
        $this->assertAccess($staff, $transfer, true);
    }

    public function test_reassignment_controls_transfer_history_and_supporting_document_access(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->pending(true);
        $this->actingAs($supervisor)->post(route('transfers.accept', $transfer), ['assigned_to' => $supervisor->id])->assertSessionHas('success');
        $this->assign($supervisor, $transfer, $first);
        $document = $transfer->documents()->sole();
        $url = route('transfers.documents.download', [$transfer, $document]);
        $this->actingAs($first)->get($url)->assertOk();
        $this->get(route('transfers.index'))->assertOk()->assertSee($transfer->vehicle->cs_no);
        $this->assign($supervisor, $transfer, $second);
        $this->actingAs($first)->get($url)->assertForbidden();
        $this->get(route('transfers.index'))->assertOk()->assertDontSee($transfer->vehicle->cs_no);
        $this->assertSame([], $this->exportColumn(route('transfers.export', ['tab' => 'history']), 0));
        $this->assertNotContains($transfer->vehicle->cs_no, $this->exportColumn(route('lto.export'), 1));
        $this->actingAs($second)->get($url)->assertOk();
        $this->get(route('transfers.index'))->assertOk()->assertSee($transfer->vehicle->cs_no);
        $this->assertSame([(string) $transfer->id], array_map('strval', $this->exportColumn(route('transfers.export', ['tab' => 'history']), 0)));
        $this->undo($supervisor, $transfer);
        $this->actingAs($first)->get($url)->assertOk();
        $this->actingAs($second)->get($url)->assertForbidden();
    }

    public function test_reassignment_moves_access_to_an_existing_registration_request(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $this->assign($supervisor, $transfer, $first);
        RfpRates::ensureModelFeeReferences();
        $this->actingAs($first)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'SOUTH LUZON',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('SOUTH LUZON')['payee'],
            'record_ids' => [$transfer->lto_record_id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $rfp = PaymentRequest::sole();
        $item = $rfp->items()->sole();
        Storage::disk('registration_documents')->put('assignment/or.pdf', '%PDF-1.4 assignment receipt');
        $document = $item->registrationDocuments()->create([
            'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'assignment/or.pdf',
            'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 28, 'uploaded_by' => $first->id,
        ]);
        $this->assign($supervisor, $transfer, $second);
        $this->actingAs($first)->get(route('rfp.show', $rfp))->assertForbidden();
        $this->get(route('rfp.export', $rfp))->assertForbidden();
        $this->get(route('rfp.registration.download', [$rfp, $item, $document]))->assertForbidden();
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [])->assertForbidden();
        $this->post(route('rfp.registration.undo', [$rfp, $item, $document]))->assertForbidden();
        $this->actingAs($second)->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
        $this->get(route('rfp.registration.download', [$rfp, $item, $document]))->assertOk()->assertDownload('or.pdf');
        $this->assertSame($first->id, $rfp->fresh()->requested_by);
        $this->undo($supervisor, $transfer);
        $this->actingAs($first)->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
        $this->actingAs($second)->get(route('rfp.show', $rfp))->assertForbidden();
    }

    public function test_pending_or_resolved_transfers_cannot_be_assigned_and_pending_outgoing_freezes_assignment(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->pending();
        $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
            'assigned_to' => $first->id, 'assignment_version' => 0,
        ])->assertForbidden();
        $this->post(route('transfers.accept', $transfer), ['assigned_to' => $supervisor->id])->assertSessionHas('success');
        $this->assign($supervisor, $transfer, $first);
        $this->actingAs($first)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $transfer->lto_record_id, 'to_area' => 'DAVAO',
        ])->assertSessionHas('success');
        $next = AreaTransferRequest::latest('id')->firstOrFail();
        $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
            'assigned_to' => $second->id, 'assignment_version' => 1,
        ])->assertForbidden();
        $this->post(route('transfers.assignment.undo', $transfer), ['assignment_version' => 1])->assertForbidden();
        $this->actingAs($first)->post(route('transfers.cancel', $next))->assertSessionHas('success');
        $this->assign($supervisor, $transfer, $second);
        $this->actingAs($supervisor)->post(route('transfers.assign', $next), [
            'assigned_to' => $first->id, 'assignment_version' => 0,
        ])->assertForbidden();
    }

    public function test_returning_vehicle_does_not_restore_access_from_an_older_assignment_or_creator(): void
    {
        [$transfer, $supervisor, $first, $second] = $this->accepted();
        $this->assign($supervisor, $transfer, $first);
        $record = $transfer->vehicle;
        $source = User::findOrFail($record->created_by);
        $this->actingAs($first)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'NCR',
        ])->assertSessionHas('success');
        $return = AreaTransferRequest::latest('id')->firstOrFail();
        $sourceSupervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $this->actingAs($sourceSupervisor)->post(route('transfers.accept', $return), ['assigned_to' => $sourceSupervisor->id])->assertSessionHas('success');
        $this->assertAccess($source, $return, false);
        $this->actingAs($sourceSupervisor)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'SOUTH LUZON',
        ])->assertSessionHas('success');
        $third = AreaTransferRequest::latest('id')->firstOrFail();
        $this->actingAs($supervisor)->post(route('transfers.accept', $third), ['assigned_to' => $second->id])
            ->assertSessionHas('success');
        $this->assertAccess($first, $third, false);
        $this->assertAccess($second, $third, true);
        $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
            'assigned_to' => $first->id, 'assignment_version' => 1,
        ])->assertForbidden();
    }

    private function assertAccess(User $staff, AreaTransferRequest $transfer, bool $allowed): void
    {
        $this->assertSame($allowed, app(LtoRequestWorkflow::class)->visibleRecords($staff)
            ->whereKey($transfer->lto_record_id)->exists());
        $this->actingAs($staff)->get(route('lto.show', $transfer->lto_record_id))->assertStatus($allowed ? 200 : 404);
        $this->get(route('lto.edit', $transfer->lto_record_id))->assertStatus($allowed ? 200 : 404);
        $this->getJson(route('lto.search', ['search' => $transfer->vehicle->cs_no]))->assertOk();
        if ($allowed) {
            $this->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 1);
        } else {
            $this->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 0);
            $this->getJson(route('lto.search', ['search' => $transfer->vehicle->cs_no]))->assertDontSee($transfer->vehicle->cs_no);
            $this->get(route('lto.index'))->assertOk()->assertDontSee($transfer->vehicle->cs_no);
        }
    }

    private function assign(User $supervisor, AreaTransferRequest $transfer, User $assignee): void
    {
        $this->actingAs($supervisor)->post(route('transfers.assign', $transfer), [
            'assigned_to' => $assignee->id, 'assignment_version' => $transfer->fresh()->assignment_version,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function exportColumn(string $url, int $column): array
    {
        $response = $this->get($url)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'assignment-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $workbook = IOFactory::load($path);
            try {
                return array_column(array_slice($workbook->getActiveSheet()->toArray(), 1), $column);
            } finally {
                $workbook->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }

    private function undo(User $supervisor, AreaTransferRequest $transfer): void
    {
        $this->actingAs($supervisor)->post(route('transfers.assignment.undo', $transfer), [
            'assignment_version' => $transfer->fresh()->assignment_version,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function accepted(): array
    {
        $data = $this->pending();
        $this->actingAs($data[1])->post(route('transfers.accept', $data[0]), ['assigned_to' => $data[1]->id])->assertSessionHas('success');
        // Assignment history tests also cover legacy accepted transfers that were left unassigned.
        $data[0]->refresh()->update([
            'assigned_to' => null, 'assigned_by' => null, 'assigned_at' => null,
            'assignment_version' => 0, 'assignment_history' => [],
        ]);

        return $data;
    }

    private function pending(bool $documents = false): array
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'ASSIGN-'.(LtoRecord::count() + 1),
            'customer' => 'ASSIGNMENT CUSTOMER', 'region' => 'NCR', 'branch' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $source->id,
        ]);
        $this->actingAs($source)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'SOUTH LUZON',
            'documents' => $documents ? [UploadedFile::fake()->create('assignment.pdf', 10, 'application/pdf')] : [],
        ])->assertSessionHas('success');

        return [AreaTransferRequest::sole(), $this->user(User::ROLE_LTO_SUPERVISOR),
            $this->user(User::ROLE_LTO_STAFF), $this->user(User::ROLE_LTO_STAFF)];
    }

    private function user(string $role, string $area = 'SOUTH LUZON', string $status = 'active'): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => $status]);
    }
}
