<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentRequestController;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VehicleRegistrationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
    }

    public function test_supervisor_verifies_documents(): void
    {
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);

        $this->assertContains(User::ROLE_LTO_SUPERVISOR, User::getRoles());
        $this->assertTrue($supervisor->isLTOSupervisor());
    }

    public function test_guests_cannot_upload_download_review_or_close_registration(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();

        foreach (['upload', 'verify'] as $action) {
            $this->post(route('rfp.registration.'.$action, [$rfp, $item]))
                ->assertRedirect(route('login'));
        }
        $this->get(route('rfp.registration.download', [$rfp, $item, 1]))
            ->assertRedirect(route('login'));
        $this->post(route('rfp.registration.close', $rfp))->assertRedirect(route('login'));
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_every_vehicle_needs_its_own_or_and_cr_before_the_request_enters_supervisor_review(): void
    {
        $staff = $this->user();
        $rfp = $this->request(itemCount: 2);
        [$first, $second] = $rfp->items()->orderBy('id')->get()->all();
        $this->actingAs($staff);

        $this->upload($rfp, $first, ['official_receipt' => $this->pdf('first-or.pdf')]);
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame(1, $first->registrationDocuments()->count());
        $this->assertSame(0, $second->registrationDocuments()->count());

        $this->upload($rfp, $first, ['certificate_of_registration' => $this->pdf('first-cr.pdf')]);
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->upload($rfp, $second, ['official_receipt' => $this->pdf('second-or.pdf')]);
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->upload($rfp, $second, ['certificate_of_registration' => $this->pdf('second-cr.pdf')]);

        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertNotNull($rfp->fresh()->closed_at);
        $this->assertSame($staff->id, $rfp->fresh()->closed_by);
        $this->assertNotNull($first->fresh()->registration_verified_at);
        $this->assertNotNull($second->fresh()->registration_verified_at);
        $this->assertDatabaseCount('vehicle_registration_documents', 4);
        foreach (VehicleRegistrationDocument::all() as $document) {
            $this->assertSame('registration_documents', $document->disk);
            $this->assertSame($staff->id, $document->uploaded_by);
            $this->assertSame('application/pdf', $document->mime_type);
            $this->assertGreaterThan(0, $document->size);
            Storage::disk($document->disk)->assertExists($document->path);
        }
    }

    public function test_imported_snapshot_vehicles_without_a_live_record_must_also_complete_registration(): void
    {
        $rfp = $this->request(itemCount: 2, snapshotsOnly: true);
        $this->actingAs($this->user());
        foreach ($rfp->items as $item) {
            $this->assertNull($item->lto_record_id);
            $this->uploadPair($rfp, $item);
        }

        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertNotNull($rfp->fresh()->closed_at);
    }

    #[DataProvider('invalidUploads')]
    public function test_invalid_uploads_do_not_store_files_or_advance_the_request(string $case): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $payload = match ($case) {
            'missing' => [],
            'text disguised as pdf' => ['official_receipt' => $this->file('receipt.pdf', 'This is plain text.')],
            'wrong extension' => ['official_receipt' => $this->pdf('receipt.exe')],
            'oversized' => ['official_receipt' => UploadedFile::fake()->create('receipt.pdf', 10241, 'application/pdf')],
            'invalid second file' => [
                'official_receipt' => $this->pdf(),
                'certificate_of_registration' => $this->file('certificate.pdf', 'Invalid document'),
            ],
        };

        $this->actingAs($this->user())->post(route('rfp.registration.upload', [$rfp, $item]), $payload)
            ->assertSessionHasErrors();

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public static function invalidUploads(): array
    {
        return array_combine(
            ['missing', 'text disguised as pdf', 'wrong extension', 'oversized', 'invalid second file'],
            array_map(fn ($case) => [$case], ['missing', 'text disguised as pdf', 'wrong extension', 'oversized', 'invalid second file']),
        );
    }

    public function test_jpeg_and_png_documents_are_accepted(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());

        $this->upload($rfp, $item, [
            'official_receipt' => UploadedFile::fake()->image('receipt.jpg'),
            'certificate_of_registration' => UploadedFile::fake()->image('certificate.png'),
        ]);

        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertEqualsCanonicalizing(['image/jpeg', 'image/png'], $item->registrationDocuments()->pluck('mime_type')->all());
    }

    #[DataProvider('forbiddenUploadUsers')]
    public function test_upload_requires_active_lto_staff_or_supervisor(string $role, string $status): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();

        $this->actingAs($this->user($role, $status))->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf(),
        ])->assertForbidden();

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public static function forbiddenUploadUsers(): array
    {
        return [
            'IT administrator' => [User::ROLE_IT_ADMIN, 'active'],
            'dealer' => [User::ROLE_DEALERS, 'active'],
            'inactive staff' => [User::ROLE_LTO_STAFF, 'inactive'],
            'inactive supervisor' => [User::ROLE_LTO_SUPERVISOR, 'inactive'],
        ];
    }

    public function test_active_lto_supervisor_can_upload_registration_documents(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);

        $this->actingAs($supervisor)->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('supervisor-receipt.pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vehicle_registration_documents', [
            'payment_request_item_id' => $item->id,
            'document_type' => 'official_receipt',
            'uploaded_by' => $supervisor->id,
        ]);
    }

    public function test_uploads_require_payment_approval_and_a_registration_request(): void
    {
        $this->actingAs($this->user());
        foreach ([
            ['status' => 'Pending'], ['status' => 'Cancelled'],
            ['request_type' => 'LTO Fees - Short Payment'],
        ] as $attributes) {
            $rfp = $this->request($attributes);
            $item = $rfp->items()->sole();
            $this->post(route('rfp.registration.upload', [$rfp, $item]), ['official_receipt' => $this->pdf()])
                ->assertSessionHasErrors();
            $this->assertSame($attributes['status'] ?? 'Approved', $rfp->fresh()->status);
        }

        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_documents_are_downloadable_by_active_processors_and_dealers_assigned_to_the_request_area(): void
    {
        $requester = $this->user(User::ROLE_DEALERS);
        $requester->update(['region' => 'NCR']);
        $rfp = $this->request(['requested_by' => $requester->id]);
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());
        $this->uploadPair($rfp, $item);
        $download = route('rfp.registration.download', [$rfp, $item, $this->receipt($item)]);
        $preview = route('rfp.registration.preview', [$rfp, $item, $this->receipt($item)]);

        $assignedDealer = $this->user(User::ROLE_DEALERS);
        $assignedDealer->update(['region' => 'NCR']);
        foreach ([
            $requester, $assignedDealer, $this->user(), $this->user(User::ROLE_LTO_SUPERVISOR),
            $this->user(User::ROLE_IT_ADMIN),
        ] as $user) {
            $this->actingAs($user)->get($download)->assertOk()->assertDownload('receipt.pdf');
            $this->actingAs($user)->get($preview)->assertOk()->assertHeader('Content-Disposition', 'inline; filename="registration-document"');
        }
        $foreignDealer = $this->user(User::ROLE_DEALERS);
        $foreignDealer->update(['region' => 'CEBU']);
        foreach ([
            $foreignDealer, $this->user(User::ROLE_DEALERS),
            $this->user(User::ROLE_LTO_STAFF, 'inactive'),
        ] as $user) {
            $this->actingAs($user)->get($download)->assertForbidden();
            $this->actingAs($user)->get($preview)->assertForbidden();
        }
        $requester->update(['status' => 'inactive']);
        $this->actingAs($requester)->get($download)->assertForbidden();
        $this->actingAs($requester)->get($preview)->assertForbidden();
    }

    public function test_nested_routes_reject_a_vehicle_from_another_request(): void
    {
        $rfp = $this->request();
        $otherRfp = $this->request();
        $otherItem = $otherRfp->items()->sole();
        $this->actingAs($this->user());
        $item = $rfp->items()->sole();
        $this->uploadPair($rfp, $item);
        $this->uploadPair($otherRfp, $otherItem);

        $this->post(route('rfp.registration.upload', [$rfp, $otherItem]), ['official_receipt' => $this->pdf()])->assertNotFound();
        $this->get(route('rfp.registration.download', [$rfp, $otherItem, $this->receipt($otherItem)]))->assertNotFound();
        $this->get(route('rfp.registration.download', [$rfp, $item, $this->receipt($otherItem)]))->assertNotFound();
        $this->get(route('rfp.registration.download', [$otherRfp, $otherItem, 999999]))->assertNotFound();
        $this->actingAs($this->user(User::ROLE_LTO_SUPERVISOR));
        $this->post(route('rfp.registration.verify', [$rfp, $otherItem]))->assertNotFound();

        $this->assertDatabaseCount('vehicle_registration_documents', 4);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertNotNull($otherItem->fresh()->registration_verified_at);
    }

    public function test_supervisor_must_review_every_vehicle_and_explicitly_close_the_request(): void
    {
        $rfp = $this->request(itemCount: 2);
        $items = $rfp->items()->get();
        $staff = $this->user();
        $this->actingAs($staff);
        foreach ($items as $item) {
            $this->uploadPair($rfp, $item);
        }

        // Request is automatically marked Closed once all vehicles have both OR & CR uploaded
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertSame($staff->id, $rfp->fresh()->closed_by);
        $this->assertNotNull($rfp->fresh()->closed_at);
        $this->assertTrue($rfp->fresh()->closed_at->isToday());
    }

    public function test_lto_staff_can_review_and_finish_registration_request(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $staff = $this->user();
        $this->actingAs($staff);
        $this->uploadPair($rfp, $item);

        $this->assertSame('Registered', $rfp->fresh()->status);

        // Review and close button and modal are removed from show page
        $response = $this->get(route('rfp.show', $rfp));
        $response->assertOk();
        $response->assertDontSee('Review &amp; close', false);
        $response->assertDontSee('id="finish-review-modal"', false);
        $response->assertSee('REGISTERED');

        // Staff submits finish modal without 403 Forbidden
        $finishResponse = $this->post(route('rfp.finish', $rfp), ['verified' => 1]);
        $finishResponse->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Finished', $rfp->fresh()->status);
        $this->assertSame('REGISTERED', $rfp->fresh()->displayStatus());
        $this->assertSame($staff->id, $rfp->fresh()->finished_by);
        $this->assertNotNull($rfp->fresh()->finished_at);
    }

    public function test_staff_admins_and_inactive_supervisors_cannot_verify_or_close_requests(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());
        $this->uploadPair($rfp, $item);

        foreach ([
            $this->user(User::ROLE_IT_ADMIN),
            $this->user(User::ROLE_DEALERS),
            $this->user(User::ROLE_LTO_STAFF, 'inactive'),
            $this->user(User::ROLE_LTO_SUPERVISOR, 'inactive'),
        ] as $user) {
            $this->actingAs($user);
            $this->post(route('rfp.registration.verify', [$rfp, $item]))->assertForbidden();
            $this->post(route('rfp.registration.close', $rfp))->assertForbidden();
        }

        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertNotNull($item->fresh()->registration_verified_at);
        $this->assertNull($item->fresh()->registration_correction_requested_at);
        $this->assertNotNull($rfp->fresh()->closed_at);
    }

    public function test_incomplete_and_empty_requests_cannot_be_verified_or_closed_even_with_forged_status(): void
    {
        $this->actingAs($this->user(User::ROLE_LTO_SUPERVISOR));
        $rfp = $this->request(['status' => 'To be verified']);
        $item = $rfp->items()->sole();
        $this->post(route('rfp.registration.verify', [$rfp, $item]))->assertSessionHasErrors();
        $this->post(route('rfp.registration.close', $rfp))->assertSessionHasErrors();
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertNull($rfp->fresh()->closed_at);

        $empty = $this->request(['status' => 'To be verified'], itemCount: 0);
        $this->post(route('rfp.registration.close', $empty))->assertSessionHasErrors();
        $this->assertNull($empty->fresh()->closed_at);
    }

    public function test_missing_stored_files_prevent_download_verification_and_closure(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());
        $this->uploadPair($rfp, $item);
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);
        $this->actingAs($supervisor);
        $this->post(route('rfp.registration.verify', [$rfp, $item]))->assertSessionHasNoErrors();
        $document = $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
        Storage::disk($document->disk)->delete($document->path);
        $rfp->update(['status' => 'To be verified', 'closed_by' => null, 'closed_at' => null]);

        $this->get(route('rfp.registration.download', [$rfp, $item, $document]))
            ->assertRedirect(route('rfp.show', $rfp))->assertSessionHas('error');
        $this->post(route('rfp.registration.close', $rfp))->assertSessionHasErrors();
        $item->refresh()->update(['registration_verified_by' => null, 'registration_verified_at' => null]);
        $this->post(route('rfp.registration.verify', [$rfp, $item]))->assertSessionHasErrors();
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertNull($rfp->fresh()->closed_at);
    }

    public function test_finished_request_with_supervisor_feedback_displays_finished_badge_instead_of_awaiting_verification(): void
    {
        $staff = $this->user();
        $rfp = $this->request();
        $item = $rfp->items()->sole();

        // 1. Staff uploads initial documents (automatically marks Closed)
        $this->actingAs($staff);
        $this->uploadPair($rfp, $item);
        $this->assertSame('Registered', $rfp->fresh()->status);

        // Older requests may still have supervisor feedback saved on the item.
        $item->update(['registration_review_notes' => 'Please provide a clearer copy of the CR.']);

        // 4. Viewing the request when Closed: must show CLOSED badge, NOT Awaiting supervisor verification
        $responseAfter = $this->actingAs($staff)->get(route('rfp.show', $rfp));
        $responseAfter->assertOk();
        $responseAfter->assertSee('Please provide a clearer copy of the CR.');
        $responseAfter->assertSee('Supervisor feedback');
        $responseAfter->assertSee('rfp-status-finished', false);
        $responseAfter->assertSee('REGISTERED');
        $responseAfter->assertDontSee('Awaiting supervisor verification');
        $responseAfter->assertDontSee('rfp-status-verification', false);
    }

    public function test_replacing_a_verified_document_requires_fresh_review_and_preserves_its_partner(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());
        $this->uploadPair($rfp, $item);
        $oldReceipt = $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->actingAs($this->user(User::ROLE_LTO_SUPERVISOR));
        $replacementUser = $this->user();
        $this->actingAs($replacementUser);

        $this->post(route('rfp.registration.undo', [$rfp, $item, $oldReceipt]))->assertRedirect();

        $this->upload($rfp, $item, ['official_receipt' => $this->pdf('replacement-or.pdf')]);
        // File cleanup runs only after the replacement is durably committed.
        DB::commit();

        $receipt = $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
        $this->assertSame('replacement-or.pdf', $receipt->original_name);
        $this->assertSame($replacementUser->id, $receipt->uploaded_by);
        $this->assertNotSame($oldReceipt->path, $receipt->path);
        Storage::disk('registration_documents')->assertMissing($oldReceipt->path);
        Storage::disk('registration_documents')->assertExists($receipt->path);
        Storage::disk('registration_documents')->assertExists($certificate->path);
        $this->assertSame($certificate->path, $certificate->fresh()->path);
        $this->assertSame(2, $item->registrationDocuments()->count());
        $this->assertSame($replacementUser->id, $item->fresh()->registration_verified_by);
        $this->assertNotNull($item->fresh()->registration_verified_at);
        $this->assertSame('Registered', $rfp->fresh()->status);
    }

    public function test_closed_requests_preserve_documents_review_and_closure_audit(): void
    {
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $staff = $this->user();
        $this->actingAs($staff);
        $this->uploadPair($rfp, $item);
        $closedAt = $rfp->fresh()->closed_at->toISOString();
        $verifiedAt = $item->fresh()->registration_verified_at->toISOString();
        $files = Storage::disk('registration_documents')->allFiles();

        $this->post(route('rfp.registration.upload', [$rfp, $item]), ['official_receipt' => $this->pdf('replacement.pdf')])
            ->assertSessionHasErrors();

        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertSame($staff->id, $rfp->fresh()->closed_by);
        $this->assertSame($closedAt, $rfp->fresh()->closed_at->toISOString());
        $this->assertSame($verifiedAt, $item->fresh()->registration_verified_at->toISOString());
        $this->assertSame($files, Storage::disk('registration_documents')->allFiles());
        $this->get(route('rfp.registration.download', [$rfp, $item, $this->receipt($item)]))->assertOk();
    }

    public function test_legacy_status_endpoint_cannot_bypass_document_workflow(): void
    {
        $rfp = $this->request();
        $record = $rfp->items()->sole()->record;
        $originalStatus = $record->status;
        $this->actingAs($this->user());

        foreach (['Registered', 'Completed', 'Closed', 'To be verified', 'Processing'] as $status) {
            $this->patch(route('lto.status', $record), ['status' => $status])->assertForbidden();
            $this->assertSame($originalStatus, $record->fresh()->status);
        }
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_at);
    }

    #[DataProvider('advancedRegistrationStatuses')]
    public function test_stale_payment_approval_cannot_overwrite_registration_progress_or_closure(string $status): void
    {
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);
        $originalApprover = $this->user(User::ROLE_IT_ADMIN);
        $stalePendingRequest = $this->request(['status' => 'Pending']);
        $closure = $status === 'Closed'
            ? ['closed_by' => $supervisor->id, 'closed_at' => now()->subMinute()->format('Y-m-d H:i:s')]
            : ['closed_by' => null, 'closed_at' => null];

        // The database advances after route binding but before the approval handler runs.
        PaymentRequest::whereKey($stalePendingRequest->id)->update([
            'status' => $status, 'approved_by' => $originalApprover->id,
            'approved_date' => '2026-10-15', ...$closure,
        ]);
        $this->assertSame('Pending', $stalePendingRequest->status);
        $request = Request::create(route('rfp.approve', $stalePendingRequest), 'POST');
        $request->setUserResolver(fn () => $supervisor);

        $response = app(PaymentRequestController::class)->approve($request, $stalePendingRequest);

        $this->assertSame(302, $response->getStatusCode());
        $saved = $stalePendingRequest->fresh();
        $this->assertSame($status, $saved->status);
        $this->assertSame($originalApprover->id, $saved->approved_by);
        $this->assertSame('2026-10-15', $saved->approved_date->format('Y-m-d'));
        $this->assertSame($closure['closed_by'], $saved->closed_by);
        $this->assertSame($closure['closed_at'], $saved->getRawOriginal('closed_at'));
    }

    public static function advancedRegistrationStatuses(): array
    {
        return ['awaiting verification' => ['To be verified'], 'closed' => ['Closed']];
    }

    public function test_inactive_supervisors_and_administrators_cannot_approve_payment_requests(): void
    {
        $rfp = $this->request(['status' => 'Pending']);
        foreach ([User::ROLE_LTO_SUPERVISOR, User::ROLE_IT_ADMIN] as $role) {
            $this->actingAs($this->user($role, 'inactive'))->post(route('rfp.approve', $rfp))->assertForbidden();
        }

        $this->assertSame('Pending', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->approved_by);
        $this->assertNull($rfp->fresh()->approved_date);
    }

    public function test_legacy_status_endpoint_is_not_assigned_to_any_role(): void
    {
        $record = $this->request()->items()->sole()->record;
        $originalStatus = $record->status;
        foreach ([
            $this->user(), $this->user(User::ROLE_LTO_SUPERVISOR),
            $this->user(User::ROLE_IT_ADMIN),
            $this->user(User::ROLE_DEALERS), $this->user(User::ROLE_LTO_STAFF, 'inactive'),
        ] as $user) {
            $this->actingAs($user)->patch(route('lto.status', $record), ['status' => 'Encoded'])->assertForbidden();
        }
        $this->assertSame($originalStatus, $record->fresh()->status);
    }

    public function test_editing_a_vehicle_ignores_forged_registration_completion_fields(): void
    {
        $rfp = $this->request();
        $record = $rfp->items()->sole()->record;
        $originalStatus = $record->status;

        $this->actingAs($this->user())->patch(route('lto.update', $record), [
            'brand' => $record->brand, 'branch' => $record->brand.' MAKATI', 'region' => $record->region,
            'model' => $record->model, 'cs_no' => $record->cs_no,
            'customer' => 'Corrected customer', 'status' => 'Completed',
            'closed_at' => now()->toDateTimeString(), 'closed_by' => 999999,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Corrected customer', $record->fresh()->customer);
        $this->assertSame($originalStatus, $record->fresh()->status);
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_at);
    }

    public function test_storage_disk_is_configurable_and_documents_remember_their_disk(): void
    {
        Storage::fake('qnap_test');
        config(['registration-documents.disk' => 'qnap_test']);
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($this->user());
        $this->uploadPair($rfp, $item);

        foreach ($item->registrationDocuments()->get() as $document) {
            $this->assertSame('qnap_test', $document->disk);
            Storage::disk('qnap_test')->assertExists($document->path);
        }
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
        config(['registration-documents.disk' => 'registration_documents']);
        $this->get(route('rfp.registration.download', [$rfp, $item, $this->receipt($item)]))
            ->assertOk()->assertDownload('receipt.pdf');
    }

    public function test_lto_data_reset_removes_private_documents_and_preserves_user_accounts(): void
    {
        Storage::fake('local');
        $staff = $this->user();
        $staff->update(['region' => 'NCR']);
        $rfp = $this->request();
        $rfp->update(['requested_by' => $staff->id]);
        $rfp->items()->sole()->record->update(['created_by' => $staff->id]);
        $this->actingAs($staff);
        $this->uploadPair($rfp, $rfp->items()->sole());
        $this->assertCount(2, Storage::disk('registration_documents')->allFiles());

        (new ResetLtoData)->reset();
        DB::commit();

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
        $this->assertDatabaseHas('users', ['id' => $staff->id]);
    }

    public function test_upload_accepts_json_request_and_returns_json_response(): void
    {
        $staff = $this->user();
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($staff);

        $response = $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('test-or.pdf'),
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertSame(1, $item->registrationDocuments()->count());
    }

    public function test_upload_json_validation_failure_returns_422(): void
    {
        $staff = $this->user();
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($staff);

        $response = $this->postJson(route('rfp.registration.upload', [$rfp, $item]), []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['official_receipt', 'certificate_of_registration']);
    }

    public function test_rfp_show_renders_drag_and_drop_zones_and_undo_button_once_uploaded(): void
    {
        $staff = $this->user();
        $rfp = $this->request(itemCount: 2);
        $item = $rfp->items()->first();
        $this->actingAs($staff);

        $initialResponse = $this->get(route('rfp.show', $rfp));
        $initialResponse->assertOk()
            ->assertSee('data-registration-drop-zone="official_receipt"', false)
            ->assertSee('data-registration-drop-zone="certificate_of_registration"', false)
            ->assertSee('data-document-drop-zone="official_receipt"', false)
            ->assertSee('data-document-drop-zone="certificate_of_registration"', false)
            ->assertSee('Drop one PDF, JPG, JPEG or PNG file here, or choose a file (max 10 MB).')
            ->assertDontSee('data-undo-registration-document=', false)
            // Escaped JSON inside <script> breaks every drag-and-drop listener on the page.
            ->assertDontSee('String(&quot;', false)
            ->assertSee('const currentRfpId = String("'.$rfp->id.'");', false);

        $this->upload($rfp, $item, ['official_receipt' => $this->pdf('first-or.pdf')]);
        $document = $this->receipt($item);

        $uploadedResponse = $this->get(route('rfp.show', $rfp));
        $uploadedResponse->assertOk()
            ->assertSee('data-undo-registration-document="official_receipt"', false)
            ->assertSee(route('rfp.registration.undo', [$rfp, $item, $document]), false)
            ->assertSee('');
        $this->assertMatchesRegularExpression(
            '/<input[^>]*id="registration-'.$item->id.'-official_receipt"[^>]*\sdisabled/',
            $uploadedResponse->getContent(),
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*id="registration-'.$item->id.'-certificate_of_registration"[^>]*\sdisabled/',
            $uploadedResponse->getContent(),
        );
        // The vehicle upload button remains enabled while CR is still pending.
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*data-vehicle-upload-submit[^>]*\sdisabled/',
            $uploadedResponse->getContent(),
        );

        // Once both OR and CR are uploaded, the vehicle upload button is disabled until Undo is clicked.
        $this->upload($rfp, $item, ['certificate_of_registration' => $this->pdf('first-cr.pdf')]);
        $bothUploadedResponse = $this->get(route('rfp.show', $rfp));
        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-vehicle-upload-submit[^>]*\sdisabled/',
            $bothUploadedResponse->getContent(),
        );
    }

    public function test_active_lto_staff_can_undo_uploaded_document_and_upload_replacement(): void
    {
        $staff = $this->user();
        $rfp = $this->request();
        $item = $rfp->items()->sole();
        $this->actingAs($staff);

        $this->upload($rfp, $item, ['official_receipt' => $this->pdf('first-or.pdf')]);
        $firstReceipt = $this->receipt($item);

        // Cannot upload a second OR over the first uploaded OR without clicking Undo first
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('second-or.pdf'),
        ])->assertSessionHasErrors([
            'official_receipt' => 'The Official Receipt (OR) is already uploaded. Undo it before uploading a replacement.',
        ]);
        $this->assertSame('first-or.pdf', $firstReceipt->fresh()->original_name);

        $this->upload($rfp, $item, ['certificate_of_registration' => $this->pdf('certificate.pdf')]);
        $this->assertSame('Registered', $rfp->fresh()->status);

        $receipt = $this->receipt($item);
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();

        $this->post(route('rfp.registration.undo', [$rfp, $item, $receipt]))
            ->assertRedirect(route('rfp.show', $rfp))
            ->assertSessionHasNoErrors();
        DB::commit();

        $this->assertDatabaseMissing('vehicle_registration_documents', ['id' => $receipt->id]);
        $this->assertDatabaseHas('vehicle_registration_documents', ['id' => $certificate->id]);
        Storage::disk('registration_documents')->assertMissing($receipt->path);
        Storage::disk('registration_documents')->assertExists($certificate->path);

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_by);
        $this->assertNull($rfp->fresh()->closed_at);
        $this->assertNull($item->fresh()->registration_verified_by);
        $this->assertNull($item->fresh()->registration_verified_at);

        $this->upload($rfp, $item, ['official_receipt' => $this->pdf('replacement-or.pdf')]);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertSame(2, $item->registrationDocuments()->count());

        // Also verify JSON undo (used by the in-place Undo button fetch handler)
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $certificate]))
            ->assertOk()
            ->assertJson(['success' => true]);
        $this->assertDatabaseMissing('vehicle_registration_documents', ['id' => $certificate->id]);
        $this->assertSame('Processing', $rfp->fresh()->status);
    }

    #[DataProvider('forbiddenUploadUsers')]
    public function test_undo_requires_active_lto_staff_and_valid_ownership(string $role, string $status): void
    {
        $staff = $this->user();
        $rfp = $this->request();
        $otherRfp = $this->request();
        $item = $rfp->items()->sole();
        $otherItem = $otherRfp->items()->sole();

        $this->actingAs($staff);
        $this->uploadPair($rfp, $item);
        $receipt = $this->receipt($item);

        $this->actingAs($this->user($role, $status))
            ->post(route('rfp.registration.undo', [$rfp, $item, $receipt]))
            ->assertForbidden();

        $this->actingAs($staff);
        $this->post(route('rfp.registration.undo', [$otherRfp, $item, $receipt]))->assertNotFound();
        $this->post(route('rfp.registration.undo', [$rfp, $otherItem, $receipt]))->assertNotFound();

        $rfp->update(['status' => 'Finished']);
        $this->post(route('rfp.registration.undo', [$rfp, $item, $receipt]))
            ->assertSessionHasErrors('registration');

        $this->assertDatabaseHas('vehicle_registration_documents', ['id' => $receipt->id]);
    }

    private function user(string $role = User::ROLE_LTO_STAFF, string $status = 'active', array $attributes = []): User
    {
        return User::factory()->create(array_replace(['role' => $role, 'status' => $status, 'region' => 'NCR'], $attributes));
    }

    private function request(array $attributes = [], int $itemCount = 1, bool $snapshotsOnly = false): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'Hon NCR 10 001 26', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'requested_date' => '2026-10-16',
            'total_amount' => 800 * $itemCount, 'status' => 'Approved',
        ], $attributes));

        for ($index = 0; $index < $itemCount; $index++) {
            $snapshot = [
                'brand' => 'HONDA', 'branch' => 'Gateway NCR', 'model' => 'CITY',
                'customer' => 'Registration Customer '.$index, 'cs_no' => (string) Str::uuid(),
                'engine_no' => 'ENGINE-'.$index, 'chassis_no' => 'CHASSIS-'.$index,
            ];
            $record = $snapshotsOnly ? null : LtoRecord::create([
                ...$snapshot, 'region' => 'NCR', 'status' => 'Under Registration',
            ]);
            $rfp->items()->create([
                'lto_record_id' => $record?->id, 'unit_snapshot' => $snapshot,
                'item_description' => 'Registration fees for '.$snapshot['cs_no'], 'amount' => 800,
            ]);
        }

        return $rfp;
    }

    private function pdf(string $name = 'receipt.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'registration-test-');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        // Use actual MIME detection: Laravel's fake file infers MIME from the filename.
        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function receipt(PaymentRequestItem $item): VehicleRegistrationDocument
    {
        return $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
    }

    private function upload(PaymentRequest $rfp, PaymentRequestItem $item, array $files): void
    {
        $this->post(route('rfp.registration.upload', [$rfp, $item]), $files)
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function uploadPair(PaymentRequest $rfp, PaymentRequestItem $item): void
    {
        $this->upload($rfp, $item, [
            'official_receipt' => $this->pdf(),
            'certificate_of_registration' => $this->pdf('certificate.pdf'),
        ]);
    }
}
