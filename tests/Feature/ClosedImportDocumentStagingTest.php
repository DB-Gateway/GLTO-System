<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\PendingVehicleImport;
use App\Services\RequestTimelineService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ClosedImportDocumentStagingTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('registration_documents');
        config(['registration-documents.disk' => 'registration_documents']);
        $this->staff = $this->user();
        $this->actingAs($this->staff);
    }

    public function test_eleven_closed_vehicles_can_stage_pairs_individually_and_import_without_a_large_file_post(): void
    {
        $token = $this->stage($this->rows(count: 11, closed: 11));
        foreach (range(2, 12) as $row) {
            $this->uploadPair($row)->assertOk()->assertJson([
                'success' => true, 'row' => $row,
                'documents' => [
                    'official_receipt' => ['original_name' => 'row-'.$row.'-or.pdf', 'mime_type' => 'application/pdf'],
                    'certificate_of_registration' => ['original_name' => 'row-'.$row.'-cr.pdf', 'mime_type' => 'application/pdf'],
                ],
            ]);
        }
        $stagedFiles = $this->stagedFiles();
        $this->assertCount(22, $stagedFiles);
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());

        // Final confirmation contains only the token, never twenty-two uploaded files.
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success')
            ->assertSessionMissing('lto_import');

        $this->assertDatabaseCount('lto_records', 11);
        $this->assertDatabaseCount('imported_registration_documents', 22);
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        foreach (LtoRecord::all() as $record) {
            $this->assertSame('Closed', $record->status);
            $this->assertSame('Closed', $record->yana_status);
            $this->assertSame($this->staff->id, $record->imported_closed_by);
            $this->assertNull($record->request_series_code);
            $this->assertSame(2, ImportedRegistrationDocument::where('lto_record_id', $record->id)->count());
        }
        foreach (ImportedRegistrationDocument::all() as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->assertCount(22, Storage::disk('registration_documents')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        Storage::disk('local')->assertDirectoryEmpty('vehicle-imports/'.$token);
    }

    public function test_uploading_a_pair_updates_only_the_server_preview_and_reload_shows_its_filenames(): void
    {
        $this->stage();

        $response = $this->uploadPair(2)->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('documents.official_receipt.original_name', 'row-2-or.pdf')
            ->assertJsonPath('documents.certificate_of_registration.original_name', 'row-2-cr.pdf');

        $this->assertArrayNotHasKey('path', $response->json('documents.official_receipt'));
        $this->assertArrayNotHasKey('path', $response->json('documents.certificate_of_registration'));
        $preview = $this->preview();
        $this->assertCount(2, $preview['registration_documents'][2]);
        foreach ($preview['registration_documents'][2] as $document) {
            Storage::disk('local')->assertExists($document['path']);
            $this->assertGreaterThan(0, $document['size']);
            $this->assertSame('application/pdf', $document['mime_type']);
        }
        $this->get(route('lto.import.review'))->assertOk()->assertSee('row-2-or.pdf')->assertSee('row-2-cr.pdf');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_confirmed_import_without_documents_remains_filterable_until_or_and_cr_are_uploaded(): void
    {
        $this->stage();
        $review = $this->get(route('lto.import.review'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($review->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//button[@id="confirmYanaImportButton" and not(@disabled)]')->length);
        $this->assertSame('0', $xpath->evaluate('string(//input[@name="import_without_documents"]/@value)'));

        $this->confirm(withoutDocuments: true)->assertRedirect(route('lto.index'))
            ->assertSessionHas('success')->assertSessionMissing('lto_import');
        $record = LtoRecord::where('cs_no', 'STAGED-001')->sole();
        $this->assertTrue($record->wasImportedClosed());
        $this->assertSame('Closed', $record->status);
        $this->assertSame('Closed', $record->yana_status);
        $this->assertSame($this->staff->id, $record->imported_closed_by);
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));

        foreach ([0 => null, 1 => 'official_receipt', 2 => 'certificate_of_registration'] as $count => $type) {
            if ($type) {
                $this->post(route('lto.imported-registration.upload', $record), [$type => $this->pdf($type.'.pdf')])
                    ->assertRedirect()->assertSessionHasNoErrors();
            }
            $this->assertSame($count, $record->importedRegistrationDocuments()->count());
            $response = $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload']))
                ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === ($count < 2 ? 1 : 0)
                    && ($count === 2 || $rows->sole()['record']->id === $record->id));
            if ($count < 2) {
                @$document->loadHTML($response->getContent());
                $xpath = new \DOMXPath($document);
                $this->assertSame((string) $count, $xpath->evaluate('string(//*[@role="progressbar"]/@aria-valuenow)'));
                $this->assertSame(1, $xpath->query('//a[@class="registration-progress-label" and @href="'.route('lto.show', $record).'#imported-registration-documents"]')->length);
            }
            $this->get(route('lto.index', ['unit_status' => 'completed']))->assertOk()
                ->assertViewHas('totalFilteredUnits', $count === 2 ? 1 : 0);
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_confirming_partial_documents_keeps_saved_files_and_filters_only_incomplete_imports(): void
    {
        $this->stage($this->rows(closed: 3));
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('only-or.pdf')])->assertOk();
        $this->uploadPair(3, files: ['certificate_of_registration' => $this->pdf('only-cr.pdf')])->assertOk();
        $this->uploadPair(4)->assertOk();

        $this->confirm(withoutDocuments: true)->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('imported_registration_documents', 4);
        foreach (ImportedRegistrationDocument::all() as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload']))->assertOk()
            ->assertViewHas('rows', function ($rows) {
                $this->assertEqualsCanonicalizing(['STAGED-001', 'STAGED-002'], $rows->pluck('record.cs_no')->all());

                return $rows->total() === 2;
            })->assertDontSee('STAGED-003');
        foreach ([['search' => 'STAGED-003'], ['brand' => 'HONDA'], ['area' => 'CEBU']] as $filters) {
            $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload', ...$filters]))
                ->assertOk()->assertViewHas('totalFilteredUnits', 0);
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_import_without_documents_confirmation_still_rejects_invalid_supplied_files(): void
    {
        $this->stage();
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('saved-or.pdf')])->assertOk();
        $this->post(route('lto.import.confirm'), [
            'token' => session('lto_import.token'), 'confirmed' => '1', 'import_without_documents' => '1',
            'closed_documents' => [2 => ['certificate_of_registration' => $this->file('bad-cr.pdf', 'Invalid PDF')]],
        ])->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors('closed_documents.2.certificate_of_registration')
            ->assertSessionHas('lto_import.token');
        $this->assertCount(1, $this->stagedFiles());
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_each_document_saves_independently_and_an_invalid_upload_keeps_the_saved_document(): void
    {
        $this->stage();

        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('or.pdf')])
            ->assertOk()->assertJsonPath('documents.official_receipt.original_name', 'or.pdf');
        $original = $this->preview()['registration_documents'][2];
        $this->assertCount(1, $this->stagedFiles());
        $this->confirm()->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors('closed_documents.2.certificate_of_registration');
        $this->uploadPair(2, files: [
            'official_receipt' => $this->pdf('or.pdf'),
            'certificate_of_registration' => $this->file('cr.pdf', 'This is plain text.'),
        ])->assertUnprocessable()->assertJsonValidationErrors('closed_documents.2.certificate_of_registration');

        $this->assertCount(1, $this->stagedFiles());
        $this->assertSame($original, $this->preview()['registration_documents'][2]);
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_an_invalid_replacement_keeps_the_previously_staged_pair_available(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $original = $this->preview()['registration_documents'][2];

        $this->uploadPair(2, files: [
            'official_receipt' => $this->pdf('replacement-or.pdf'),
            'certificate_of_registration' => $this->file('bad-cr.pdf', 'Invalid PDF content'),
        ])->assertUnprocessable()->assertJsonValidationErrors('closed_documents.2.certificate_of_registration');

        $this->assertSame($original, $this->preview()['registration_documents'][2]);
        $this->assertCount(2, $this->stagedFiles());
        foreach ($original as $document) {
            Storage::disk('local')->assertExists($document['path']);
        }
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_staging_rejects_unknown_rows_and_for_request_rows_even_with_forged_closed_status(): void
    {
        $this->stage();

        $this->uploadPair(999)->assertUnprocessable()->assertJsonValidationErrors('row');
        $this->postJson(route('lto.import.documents'), [
            'token' => session('lto_import.token'), 'row' => 3, 'status' => 'Closed',
            'closed_documents' => [3 => $this->pair(3)],
        ])->assertUnprocessable()->assertJsonValidationErrors('row');

        $this->assertSame([], $this->stagedFiles());
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_invalid_workbook_rows_cannot_be_staged_without_a_reviewed_import(): void
    {
        $rows = $this->rows();
        $rows[1][0] = 'FORGED BRANCH';
        $this->upload($rows)->assertRedirect(route('lto.index'))->assertSessionMissing('lto_import');

        $this->uploadPair(2, token: (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors('token');

        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_wrong_tokens_and_another_user_cannot_attach_files_to_the_pending_import(): void
    {
        $token = $this->stage();
        $this->uploadPair(2)->assertOk();
        $originalFiles = $this->stagedFiles();

        $this->uploadPair(2, token: (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->actingAs($this->user());
        $this->uploadPair(2, token: $token)->assertUnprocessable()->assertJsonValidationErrors('token');

        $this->actingAs($this->staff);
        $this->assertSame($originalFiles, $this->stagedFiles());
        $this->assertSame($token, session('lto_import.token'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_cancel_removes_the_pending_manifest_and_all_staged_pairs(): void
    {
        $token = $this->stage($this->rows(closed: 2));
        $this->uploadPair(2)->assertOk();
        $this->uploadPair(3)->assertOk();
        $this->assertCount(4, $this->stagedFiles());

        $this->post(route('lto.import.cancel'), ['token' => $token])->assertRedirect(route('lto.index'))
            ->assertSessionMissing('lto_import');

        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_only_active_lto_staff_can_upload_pending_registration_documents(): void
    {
        $token = $this->stage();
        foreach ([User::ROLE_LTO_SUPERVISOR, User::ROLE_DEALERS, User::ROLE_GM, User::ROLE_IT_ADMIN] as $role) {
            $this->actingAs($this->user(role: $role));
            $this->uploadPair(2, token: $token)->assertForbidden();
        }
        $this->staff->update(['status' => 'inactive']);
        $this->actingAs($this->staff);
        $this->uploadPair(2, token: $token)->assertForbidden();

        $this->assertSame([], $this->stagedFiles());
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_a_missing_staged_document_requires_a_replacement_before_import(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $metadata = $this->preview()['registration_documents'][2];
        Storage::disk('local')->delete($metadata['official_receipt']['path']);

        $this->confirm()->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors('closed_documents.2.official_receipt')
            ->assertSessionHas('lto_import.token');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');

        $this->uploadPair(2)->assertOk();
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_expired_import_removes_staged_documents_and_cannot_be_confirmed(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $this->travel(8)->days();

        $this->get(route('lto.import.review'))->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors')->assertSessionMissing('lto_import');

        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_new_workbook_keeps_the_old_draft_and_documents_with_separate_tokens(): void
    {
        $oldToken = $this->stage();
        $this->uploadPair(2)->assertOk();
        $oldPaths = $this->stagedFiles();

        $newToken = $this->stage($this->rows(prefix: 'REPLACEMENT'), filename: 'replacement-vehicles.xlsx');

        $this->assertNotSame($oldToken, $newToken);
        foreach ($oldPaths as $path) {
            Storage::disk('local')->assertExists($path);
        }
        Storage::disk('local')->assertExists('vehicle-imports/'.$oldToken.'.json');
        $this->assertSame([], $this->stagedFiles());
        $this->get(route('lto.import.review', ['token' => $oldToken]))->assertOk()->assertSee('row-2-or.pdf');
        $this->get(route('lto.import.review', ['token' => $newToken]))->assertOk()->assertDontSee('row-2-or.pdf');
        $this->assertDatabaseCount('vehicle_import_drafts', 2);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_confirming_one_draft_keeps_the_other_workbook_and_its_documents(): void
    {
        $first = $this->stage($this->rows(prefix: 'FIRST'));
        $this->uploadPair(2)->assertOk();
        $second = $this->stage($this->rows(prefix: 'SECOND'), filename: 'second-vehicles.xlsx');
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('second-or.pdf')])->assertOk();
        $secondDocument = $this->preview()['registration_documents'][2]['official_receipt'];

        // Confirm from an older tab while the second draft is the session's current draft.
        $this->post(route('lto.import.confirm'), ['token' => $first, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'FIRST-001']);
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'SECOND-001']);
        Storage::disk('local')->assertMissing('vehicle-imports/'.$first.'.json');
        Storage::disk('local')->assertExists($secondDocument['path']);
        $this->get(route('lto.import.review', ['token' => $second]))->assertOk()
            ->assertSee('SECOND-001')->assertSee('second-or.pdf')
            ->assertSee('1 saved draft(s)');

        $this->post(route('lto.import.cancel'), ['token' => $second])->assertRedirect(route('lto.index'));
        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertDatabaseCount('lto_records', 5);
    }

    public function test_minimized_drafts_can_be_switched_after_login_and_cancelled_individually(): void
    {
        $first = $this->stage($this->rows(prefix: 'DRAFT-A'));
        $this->uploadPair(2)->assertOk();
        $second = $this->stage($this->rows(prefix: 'DRAFT-B'), filename: 'draft-b.xlsx');
        $this->post(route('lto.import.minimize'), ['token' => $second, 'return_to' => 'lto'])
            ->assertRedirect(route('lto.index'));
        $this->get(route('lto.index'))->assertOk()->assertSee('data-import-draft-count>2</strong>', false)
            ->assertSee(route('lto.import.review', ['token' => $first]))
            ->assertSee(route('lto.import.review', ['token' => $second]));
        $this->post(route('logout'))->assertRedirect('/');
        $this->actingAs($this->staff)->get(route('lto.import.review', ['token' => $first]))->assertOk()
            ->assertSee('DRAFT-A-001')->assertSee('row-2-or.pdf');

        // Cancel the second draft while the first draft is selected.
        $this->post(route('lto.import.cancel'), ['token' => $second])->assertRedirect(route('lto.index'));
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
        $this->get(route('lto.import.review', ['token' => $first]))->assertOk()->assertSee('row-2-cr.pdf');
        $this->get(route('lto.index'))->assertOk()->assertSee('data-import-draft-count>1</strong>', false);
    }

    public function test_expiring_one_draft_preserves_the_newer_draft(): void
    {
        $first = $this->stage();
        $this->uploadPair(2)->assertOk();
        $this->travel(6)->days();
        $second = $this->stage($this->rows(prefix: 'NEWER'), filename: 'newer-vehicles.xlsx');
        $this->travel(2)->days();

        $this->get(route('lto.index'))->assertOk()->assertSee('data-import-draft-count>1</strong>', false)
            ->assertViewHas('importDrafts', fn ($drafts) => count($drafts) === 1 && $drafts[0]['token'] === $second);
        Storage::disk('local')->assertMissing('vehicle-imports/'.$first.'.json');
        Storage::disk('local')->assertExists('vehicle-imports/'.$second.'.json');
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
    }

    public function test_a_workbook_without_warnings_can_be_saved_as_an_additional_draft(): void
    {
        $first = $this->stage();
        $this->upload($this->rows(closed: 0, prefix: 'FOR-REQUEST'), saveAsDraft: true, filename: 'for-request.xlsx')->assertOk()
            ->assertViewIs('lto.import-review')->assertSee('Minimize')
            ->assertSee('FOR-REQUEST-001')->assertSee('2 saved draft(s)');
        $this->assertDatabaseCount('vehicle_import_drafts', 2);
        $this->assertDatabaseEmpty('lto_records');
        Storage::disk('local')->assertExists('vehicle-imports/'.$first.'.json');
    }

    public function test_pruning_an_abandoned_manifest_also_removes_its_staged_document_folder(): void
    {
        $this->stage();
        $this->travel(7 * 24 * 60 - 1)->minutes();
        $this->uploadPair(2)->assertOk();
        // Uploading documents must not extend the workbook's original deadline.
        $this->travel(2)->minutes();

        app(PendingVehicleImport::class)->pruneExpired();

        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_incomplete_confirmation_keeps_uploaded_pairs_for_the_next_attempt(): void
    {
        $this->stage($this->rows(closed: 2));
        $this->uploadPair(2)->assertOk();
        $originalFiles = $this->stagedFiles();

        $this->confirm()->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.3.official_receipt', 'closed_documents.3.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $this->assertSame($originalFiles, $this->stagedFiles());
        foreach ($originalFiles as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->uploadPair(3)->assertOk();
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseCount('imported_registration_documents', 4);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_failed_persistence_keeps_staged_proofs_and_can_retry_without_reuploading(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $originalFiles = $this->stagedFiles();
        new ImportedRegistrationDocument;
        $dispatcher = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $dispatcher);
        try {
            ImportedRegistrationDocument::creating(function (ImportedRegistrationDocument $document) {
                if ($document->document_type === 'certificate_of_registration') {
                    throw new \RuntimeException('Simulated document persistence failure.');
                }
            });
            $this->confirm()->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))->assertSessionHasErrors('closed_documents');
        } finally {
            Model::setEventDispatcher($dispatcher);
        }

        $this->assertSame($originalFiles, $this->stagedFiles());
        foreach ($originalFiles as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());

        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_historical_cancelled_rfp_does_not_add_pending_approval_steps_to_imported_registration(): void
    {
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'cs_no' => 'STAGED-001', 'customer' => 'Historical customer',
            'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $cancelled = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'request_series_code' => 'MG NCR 10 001 26', 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'requested_date' => '2026-10-21',
            'total_amount' => 800, 'status' => 'Cancelled',
        ]);
        $cancelled->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Cancelled registration', 'amount' => 800]);
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');

        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $this->staff);

        $this->assertSame(['Imported as Registered', 'OR and CR on File'], array_column($steps, 'title'));
        $this->assertSame(['completed', 'completed'], array_column($steps, 'status'));
        $this->assertSame('Cancelled', $cancelled->fresh()->status);
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertTrue($record->fresh()->paymentRequests()->whereKey($cancelled->id)->exists());
    }

    public function test_review_has_two_drop_containers_and_file_pickers_without_a_save_pair_button(): void
    {
        $this->upload($this->rows())->assertOk()
            ->assertSee('data-document-drop-zone="official_receipt"', false)
            ->assertSee('data-document-drop-zone="certificate_of_registration"', false)
            ->assertSee('type="file"', false)
            ->assertSee('Each document saves automatically.')
            ->assertDontSee('data-save-closed-documents', false)
            ->assertDontSee('Save OR / CR pair');
    }

    public function test_partial_document_progress_survives_logout_and_returns_on_the_account_dashboard(): void
    {
        $token = $this->stage();
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('saved-before-logout.pdf')])->assertOk();
        $original = $this->preview()['registration_documents'][2]['official_receipt'];
        $this->post(route('logout'))->assertRedirect('/')->assertSessionMissing('lto_import');
        $this->assertDatabaseHas('vehicle_import_drafts', ['user_id' => $this->staff->id, 'token' => $token]);

        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()
            ->assertDontSee('Continue your unfinished import')->assertSee('Saved drafts')
            ->assertSee('Continue import')->assertSee('Cancel import')
            ->assertSee('0 of 1 Closed vehicles have OR and CR saved')
            ->assertViewHas('importDraft', fn ($draft) => $draft['token'] === $token && $draft['row_count'] === 5);
        $this->assertSame($token, session('lto_import.token'));
        $this->get(route('lto.import.review'))->assertOk()->assertSee('saved-before-logout.pdf');
        $this->uploadPair(2, files: ['certificate_of_registration' => $this->pdf('cr-after-login.pdf')])->assertOk();
        $this->assertSame($original, $this->preview()['registration_documents'][2]['official_receipt']);
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertDatabaseCount('lto_records', 5);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Continue your unfinished import');
    }

    public function test_minimizing_keeps_saved_documents_and_offers_the_draft_in_lto_across_login(): void
    {
        $token = $this->stage();
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('minimized-or.pdf')])->assertOk();
        $original = $this->preview()['registration_documents'][2]['official_receipt'];
        $this->get(route('lto.import.review', ['token' => $token]))->assertOk()->assertSee('Minimize');

        $this->post(route('lto.import.minimize'), ['token' => $token])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Continue your unfinished import')
            ->assertSee('Draft: 1 saved import drafts');
        $this->get(route('lto.index'))->assertOk()->assertSee('data-import-draft-count>1</strong>', false)
            ->assertSee('Saved drafts')->assertSee('Continue import')->assertSee('Cancel import')
            ->assertViewHas('importDraft', fn ($draft) => $draft['minimized'] && $draft['token'] === $token
                && $draft['row_count'] === 5 && $draft['ready_count'] === 0);
        $this->assertSame($original, $this->preview()['registration_documents'][2]['official_receipt']);
        Storage::disk('local')->assertExists($original['path']);
        $this->assertDatabaseEmpty('lto_records');

        $this->post(route('logout'))->assertRedirect('/');
        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->assertDontSee('Continue your unfinished import');
        $this->get(route('lto.index'))->assertOk()->assertSee('Saved drafts');
        $this->get(route('lto.import.review'))->assertOk()->assertSee('minimized-or.pdf');

        $this->post(route('lto.import.cancel'), ['token' => $token])->assertRedirect(route('lto.index'));
        $this->get(route('lto.index'))->assertOk()->assertDontSee('data-import-draft-count', false);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->stage();
        $this->get(route('dashboard'))->assertOk()->assertSee('Saved drafts')->assertDontSee('Continue your unfinished import');
    }

    public function test_minimizing_requires_the_owners_valid_token_and_import_permission(): void
    {
        $token = $this->stage();
        $this->postJson(route('lto.import.minimize'), ['token' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->actingAs($this->user())->get(route('lto.index'))->assertOk()
            ->assertDontSee('data-import-draft-count', false)->assertDontSee($token);
        $this->postJson(route('lto.import.minimize'), ['token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors('token');

        $this->actingAs($this->user(role: User::ROLE_IT_ADMIN));
        $this->postJson(route('lto.import.minimize'), ['token' => $token])->assertForbidden();
        $this->staff->update(['status' => 'inactive']);
        $this->actingAs($this->staff);
        $this->postJson(route('lto.import.minimize'), ['token' => $token])->assertForbidden();
        $this->staff->update(['status' => 'active']);
        $this->get(route('dashboard'))->assertOk()->assertSee('Saved drafts')->assertDontSee('Continue your unfinished import');
    }

    public function test_another_account_cannot_view_continue_or_cancel_the_owners_draft(): void
    {
        $token = $this->stage();
        $this->uploadPair(2)->assertOk();
        $this->actingAs($this->user());
        $this->get(route('dashboard'))->assertOk()->assertViewHas('importDraft', null)
            ->assertDontSee('Continue your unfinished import')->assertDontSee($token);
        $this->get(route('lto.import.review'))->assertRedirect(route('lto.index'));
        $this->postJson(route('lto.import.cancel'), ['token' => $token])->assertUnprocessable()
            ->assertJsonValidationErrors('token');
        $this->assertDatabaseHas('vehicle_import_drafts', ['user_id' => $this->staff->id, 'token' => $token]);
        Storage::disk('local')->assertExists('vehicle-imports/'.$token.'.json');
        $this->actingAs($this->staff)->get(route('lto.import.review'))->assertOk()->assertSee('row-2-or.pdf');
    }

    public function test_cancelling_from_dashboard_removes_the_draft_and_documents_and_returns_to_dashboard(): void
    {
        $token = $this->stage();
        $this->uploadPair(2)->assertOk();
        session()->forget('lto_import');
        $this->post(route('lto.import.cancel'), ['token' => $token, 'return_to' => 'dashboard'])
            ->assertRedirect(route('dashboard'))->assertSessionMissing('lto_import');
        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Continue your unfinished import');
    }

    public function test_expired_account_drafts_are_removed_instead_of_offering_dashboard_continue(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        session()->forget('lto_import');
        $this->travel(8)->days();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('importDraft', null)
            ->assertDontSee('Continue your unfinished import')->assertSessionMissing('lto_import');
        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_replacing_only_one_document_keeps_the_other_saved_document(): void
    {
        $this->stage();
        $this->uploadPair(2)->assertOk();
        $original = $this->preview()['registration_documents'][2];
        $this->uploadPair(2, files: ['official_receipt' => $this->pdf('replacement-only-or.pdf')])->assertOk();
        $updated = $this->preview()['registration_documents'][2];
        $this->assertSame('replacement-only-or.pdf', $updated['official_receipt']['original_name']);
        $this->assertSame($original['certificate_of_registration'], $updated['certificate_of_registration']);
        $this->confirm()->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->assertDatabaseCount('imported_registration_documents', 2);
    }

    private function preview(): array
    {
        return json_decode(Storage::disk('local')->get(session('lto_import.path')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function stagedFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('local')->allFiles('vehicle-imports/'.session('lto_import.token')),
            fn ($path) => in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png'], true)
        ));
    }

    private function stage(?array $rows = null, string $filename = 'registered-vehicles.xlsx'): string
    {
        $this->upload($rows ?? $this->rows(), filename: $filename)->assertOk()->assertViewIs('lto.import-review');

        return session('lto_import.token');
    }

    private function uploadPair(int $row, ?string $token = null, ?array $files = null, ?bool $hasPhysicalPlate = true): TestResponse
    {
        return $this->postJson(route('lto.import.documents'), array_filter([
            'token' => $token ?? session('lto_import.token'), 'row' => $row,
            'closed_documents' => [$row => $files ?? $this->pair($row)],
            'has_physical_plate' => $hasPhysicalPlate !== null ? ($hasPhysicalPlate ? '1' : '0') : null,
        ], fn ($val) => $val !== null));
    }

    private function confirm(bool $withoutDocuments = false): TestResponse
    {
        return $this->post(route('lto.import.confirm'), [
            'token' => session('lto_import.token'), 'confirmed' => '1',
            'import_without_documents' => $withoutDocuments ? '1' : '0',
        ]);
    }

    private function rows(int $count = 5, int $closed = 1, string $prefix = 'STAGED'): array
    {
        $rows = [self::HEADERS];
        for ($index = 1; $index <= $count; $index++) {
            $identity = sprintf('%03d', $index);
            $rows[] = ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-20', $prefix.'-'.$identity,
                'ENGINE-'.$identity, 'CHASSIS-'.$identity, 'CUSTOMER '.$identity,
                $index <= $closed ? 'Closed' : 'For Request'];
        }

        return $rows;
    }

    private function user(string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'LTO NCR Department',
        ]);
    }

    private function pair(int $row): array
    {
        return [
            'official_receipt' => $this->pdf('row-'.$row.'-or.pdf'),
            'certificate_of_registration' => $this->pdf('row-'.$row.'-cr.pdf'),
        ];
    }

    private function pdf(string $name): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'staged-registration-');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    private function upload(array $rows, bool $saveAsDraft = false, string $filename = 'registered-vehicles.xlsx'): TestResponse
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'staged-import-');
        try {
            (new Xlsx($book))->save($path);

            return $this->post(route('lto.import'), [
                'file' => new UploadedFile($path, $filename, null, null, true),
                'save_as_draft' => $saveAsDraft,
            ]);
        } finally {
            $book->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
