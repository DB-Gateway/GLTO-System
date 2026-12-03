<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClosedVehicleImportTest extends TestCase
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

    public function test_closed_rows_are_staged_for_per_vehicle_documents_before_any_entries_are_saved(): void
    {
        $this->upload($this->rows())->assertOk()->assertViewIs('lto.import-review')
            ->assertSessionHas('lto_import.token')->assertSee('CLOSED-001')
            ->assertSee('closed_documents[2][official_receipt]', false)
            ->assertSee('closed_documents[2][certificate_of_registration]', false)
            ->assertSee('multipart/form-data', false);

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_review_reload_keeps_the_closed_document_requirement_and_original_physical_rows(): void
    {
        $rows = $this->rows();
        array_unshift($rows, ['Historical registered vehicles']);
        $this->stage($rows);

        $this->get(route('lto.import.review'))->assertOk()
            ->assertSee('closed_documents[3][official_receipt]', false)
            ->assertSee('closed_documents[3][certificate_of_registration]', false);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_missing_closed_documents_rejects_the_entire_mixed_batch(): void
    {
        $token = $this->stage();

        $this->confirm()->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.2.official_receipt', 'closed_documents.2.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $review = $this->get(route('lto.import.review'))->assertOk()
            ->assertSee('id="importErrorsModal"', false)->assertSee('data-auto-open-dialog', false)
            ->assertSee('Import failed')->assertSee('Your import and saved OR/CR pairs are still pending.')
            ->assertSee('Return to pending import')->assertDontSee('id="unrecognizedModal"', false)
            ->assertSee('closed_documents[2][official_receipt]', false)
            ->assertSee('closed_documents[2][certificate_of_registration]', false)
            ->assertSee('Row 2 (CS No. CLOSED-001): Official Receipt (OR) is required')
            ->assertSee('Row 2 (CS No. CLOSED-001): Certificate of Registration (CR) is required');
        $this->assertSame($token, session('lto_import.token'));

        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML($review->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $input = $xpath->query('//input[@name="closed_documents[2]['.$type.']"]')->item(0);
            $this->assertNotNull($input);
            $this->assertSame('true', $input->getAttribute('aria-invalid'));
        }
        $this->assertSame(2, $xpath->query('//article[@aria-labelledby="closed-import-heading-2"]//p[@role="alert" and not(@hidden)]')->length);

        $this->assertNothingImported();
    }

    public function test_a_receipt_without_its_certificate_does_not_complete_a_closed_row(): void
    {
        $this->stage();

        $this->confirm([2 => ['official_receipt' => $this->pdf('receipt.pdf')]])
            ->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.2.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $this->assertNothingImported();
    }

    public function test_each_closed_row_requires_its_own_pair_instead_of_sharing_another_rows_documents(): void
    {
        $this->stage($this->rows(closed: 2));

        $this->confirm([2 => $this->pair()])->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.3.official_receipt', 'closed_documents.3.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $this->assertNothingImported();
    }

    public function test_documents_keyed_to_a_different_physical_row_cannot_satisfy_the_closed_row(): void
    {
        $this->stage();

        $this->confirm([3 => $this->pair()])->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.2.official_receipt', 'closed_documents.2.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $this->assertNothingImported();
    }

    public static function invalidDocuments(): array
    {
        return [
            'plain text pretending to be PDF' => ['disguised'],
            'unsupported extension' => ['extension'],
            'over ten megabytes' => ['oversized'],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_proofs_reject_all_rows_before_saving_files(string $case): void
    {
        $this->stage();
        $bad = match ($case) {
            'disguised' => $this->file('receipt.pdf', 'This is a text file, not a PDF.'),
            'extension' => $this->pdf('receipt.exe'),
            'oversized' => UploadedFile::fake()->create('receipt.pdf', 10241, 'application/pdf'),
        };

        $this->confirm([2 => ['official_receipt' => $bad, 'certificate_of_registration' => $this->pdf('certificate.pdf')]])
            ->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.2.official_receipt'])
            ->assertSessionHas('lto_import.token');

        $this->assertNothingImported();
    }

    public function test_closed_confirmation_records_registration_proofs_and_provenance_without_an_rfp(): void
    {
        $this->stage();

        $this->confirm([2 => $this->pair()], ['imported_closed_by' => 99999, 'imported_closed_at' => '2000-01-01'])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success')->assertSessionMissing('lto_import');

        $this->assertDatabaseCount('lto_records', 5);
        $closed = $this->closed();
        $this->assertSame('Closed', $closed->status);
        $this->assertSame('Closed', $closed->yana_status);
        $this->assertSame($this->staff->id, $closed->imported_closed_by);
        $this->assertTrue($closed->imported_closed_at->isToday());
        $this->assertNull($closed->request_series_code);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        foreach (ImportedRegistrationDocument::all() as $document) {
            $this->assertSame($closed->id, $document->lto_record_id);
            $this->assertSame($this->staff->id, $document->uploaded_by);
            $this->assertSame('application/pdf', $document->mime_type);
            $this->assertGreaterThan(0, $document->size);
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        foreach (LtoRecord::where('cs_no', '<>', $closed->cs_no)->get() as $record) {
            $this->assertSame('For Request', $record->yana_status);
            $this->assertNull($record->imported_closed_at);
        }
    }

    public function test_a_fully_closed_batch_never_reserves_request_series_or_creates_approvals(): void
    {
        $this->stage($this->rows(closed: 5));
        $documents = [];
        foreach (range(2, 6) as $row) {
            $documents[$row] = $this->pair('row-'.$row);
        }

        $this->confirm($documents)->assertRedirect(route('lto.index'))->assertSessionHas('success');

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseCount('imported_registration_documents', 10);
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame(0, LtoRecord::whereNotNull('request_series_code')->count());
        foreach (LtoRecord::all() as $record) {
            $this->assertSame(2, ImportedRegistrationDocument::where('lto_record_id', $record->id)->count());
        }
    }

    public function test_registration_proofs_can_be_a_real_png_image_and_pdf(): void
    {
        $this->stage();
        $image = $this->file('receipt.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jB8sAAAAASUVORK5CYII='));

        $this->confirm([2 => ['official_receipt' => $image, 'certificate_of_registration' => $this->pdf('certificate.pdf')]])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');

        $this->assertDatabaseHas('imported_registration_documents', [
            'lto_record_id' => $this->closed()->id, 'document_type' => 'official_receipt', 'mime_type' => 'image/png',
        ]);
    }

    public function test_imported_registration_is_identifiable_on_the_table_and_vehicle_details(): void
    {
        $closed = $this->importClosed();

        $this->get(route('lto.index'))->assertOk()->assertSee('Imported as Registered');
        $this->get(route('lto.show', $closed))->assertOk()
            ->assertSee('Imported as Registered')->assertSee('receipt.pdf')->assertSee('certificate.pdf');
    }

    public function test_imported_registered_units_appear_in_closed_filter_and_can_start_only_short_payment(): void
    {
        $closed = $this->importClosed();
        $workflow = app(LtoRequestWorkflow::class);

        $this->get(route('lto.index', ['status' => 'Closed']))->assertOk()->assertSee($closed->cs_no);
        $this->assertFalse($workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $this->staff)->whereKey($closed->id)->exists());
        $this->assertTrue($workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $this->staff)->whereKey($closed->id)->exists());
    }

    public function test_imported_registrations_count_as_completed_units_without_inflating_rfp_counts(): void
    {
        $closed = $this->importClosed();
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertSame([$closed->id], $workflow->completedRegistrationUnits($workflow->visibleRecords($this->staff))->pluck('id')->all());
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('closedCount', 1)->assertViewHas('closedUnitCount', 1)
            ->assertViewHas('forRequestCount', 4)->assertViewHas('totalRfpCount', 0)
            ->assertViewHas('closedRfpCount', 0)->assertViewHas('activeRfpUnitCount', 0)
            ->assertSee('1 registered units');
        foreach (['lto.index', 'rfp.index'] as $route) {
            $this->followingRedirects()->get(route($route))->assertOk()
                ->assertViewHas('closedUnitCount', 1)->assertViewHas('forRequestCount', 4)
                ->assertViewHas('closedCount', 0)->assertViewHas('totalRfpCount', 0)
                ->assertViewHas('fundsRequestedCount', 0);
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_closed_unit_filters_on_both_tables_include_imported_registration_without_an_rfp(): void
    {
        $closed = $this->importClosed();

        foreach (['lto.index', 'rfp.index'] as $route) {
            $this->followingRedirects()->get(route($route, ['unit_status' => 'Closed', 'scope' => 'units']))->assertOk()
                ->assertViewHas('closedUnitCount', 1)->assertViewHas('totalFilteredUnits', 1)
                ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$closed->id])
                ->assertSee($closed->cs_no)->assertDontSee('CLOSED-002')
                ->assertSee('Imported as Registered');
        }
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_imported_registration_timeline_shows_only_the_completed_import_and_documents(): void
    {
        $closed = $this->importClosed();

        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($closed, $this->staff);

        $this->assertSame(['Imported as Registered', 'OR and CR on File'], array_column($steps, 'title'));
        $this->assertSame(['completed', 'completed'], array_column($steps, 'status'));
        $this->assertSame($this->staff->name, $steps[0]['actor']);
        $this->assertSame('Source status: Closed', $steps[0]['role_label']);
        $this->assertNotEmpty($steps[0]['date_time']);
        $documentsByType = array_column($steps[1]['sub_items'], 'name', 'type');
        $this->assertCount(2, $documentsByType);
        $this->assertSame('receipt.pdf', $documentsByType['Official Receipt (OR)']);
        $this->assertSame('certificate.pdf', $documentsByType['Certificate of Registration (CR)']);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_completed_imported_registration_appears_on_the_processing_timeline(): void
    {
        $closed = LtoRecord::create([
            'branch' => 'MG OTIS', 'region' => 'NCR', 'brand' => 'MG', 'model' => 'MG 5',
            'customer' => 'Timeline Customer', 'cs_no' => 'TIMELINE-IMPORTED-001',
            'status' => 'Closed', 'yana_status' => 'Closed', 'has_physical_plate' => true,
            'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $closed->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents',
                'path' => 'timeline/'.$type.'.pdf', 'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $this->staff->id,
            ]);
        }

        $this->get(route('rfp.timeline'))->assertOk()
            ->assertViewHas('timelineRequests', fn ($entries) => $entries->contains(
                fn ($entry) => $entry instanceof LtoRecord && $entry->is($closed)
            ))
            ->assertSee('Imported registration')
            ->assertSee($closed->cs_no)
            ->assertSee(route('lto.show', $closed));

        $this->get(route('rfp.timeline', ['timeline_status' => 'processed']))->assertOk()
            ->assertSee($closed->cs_no);
        $this->get(route('rfp.timeline', ['timeline_status' => 'processing']))->assertOk()
            ->assertDontSee($closed->cs_no);
    }

    public function test_confirm_uses_the_server_staged_status_instead_of_submitted_status_overrides(): void
    {
        $this->stage();

        $this->confirm([], ['statuses' => [2 => 'For Request'], 'rows' => [2 => ['yana_status' => 'For Request']]])
            ->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))
            ->assertSessionHasErrors(['closed_documents.2.official_receipt', 'closed_documents.2.certificate_of_registration'])
            ->assertSessionHas('lto_import.token');

        $this->assertNothingImported();
    }

    public function test_cancelling_a_closed_import_discards_the_review_without_documents_or_records(): void
    {
        $token = $this->stage();

        $this->post(route('lto.import.cancel'), ['token' => $token])->assertRedirect(route('lto.index'))
            ->assertSessionMissing('lto_import');

        $this->assertNothingImported();
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_closed_status_does_not_bypass_the_five_entry_minimum(): void
    {
        $this->upload($this->rows(count: 4, closed: 4))->assertRedirect(route('lto.index'))
            ->assertSessionMissing('lto_import')->assertSessionHas('vehicle_import_errors',
                fn ($errors) => str_contains(implode(' ', $errors['messages']), 'Minimum 5'));

        $this->assertNothingImported();
    }

    public function test_authorized_viewers_can_download_and_preview_private_imported_documents(): void
    {
        $closed = $this->importClosed();
        $document = ImportedRegistrationDocument::where('lto_record_id', $closed->id)->where('document_type', 'official_receipt')->sole();

        foreach ([$this->staff, $this->user(User::ROLE_LTO_SUPERVISOR), $this->user(User::ROLE_IT_ADMIN), $this->user(User::ROLE_DEALERS)] as $viewer) {
            $this->actingAs($viewer)->get(route('lto.imported-registration.download', [$closed, $document]))
                ->assertOk()->assertDownload('receipt.pdf');
            $this->get(route('lto.imported-registration.preview', [$closed, $document]))->assertOk();
        }
    }

    public function test_other_areas_cannot_read_or_replace_imported_documents(): void
    {
        $closed = $this->importClosed();
        $document = ImportedRegistrationDocument::where('lto_record_id', $closed->id)->firstOrFail();

        foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR, User::ROLE_DEALERS] as $role) {
            $this->actingAs($this->user($role, region: 'CEBU'));
            $this->get(route('lto.imported-registration.download', [$closed, $document]))->assertForbidden();
            $this->get(route('lto.imported-registration.preview', [$closed, $document]))->assertForbidden();
            if ($role === User::ROLE_LTO_STAFF) {
                $this->post(route('lto.imported-registration.upload', $closed), $this->pair())->assertForbidden();
            }
        }
        $this->assertDatabaseCount('imported_registration_documents', 2);
    }

    public function test_documents_cannot_be_downloaded_through_a_different_vehicle(): void
    {
        $closed = $this->importClosed();
        $other = LtoRecord::where('id', '<>', $closed->id)->firstOrFail();
        $document = ImportedRegistrationDocument::where('lto_record_id', $closed->id)->firstOrFail();

        $this->get(route('lto.imported-registration.download', [$other, $document]))->assertNotFound();
        $this->get(route('lto.imported-registration.preview', [$other, $document]))->assertNotFound();
    }

    public static function unauthorizedUploaders(): array
    {
        return [
            'supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active'],
            'administrator' => [User::ROLE_IT_ADMIN, 'active'],
            'dealer' => [User::ROLE_DEALERS, 'active'],
            'inactive staff' => [User::ROLE_LTO_STAFF, 'inactive'],
        ];
    }

    #[DataProvider('unauthorizedUploaders')]
    public function test_only_active_staff_can_replace_imported_registration_documents(string $role, string $status): void
    {
        $closed = $this->importClosed();

        $this->actingAs($this->user($role, $status))->post(route('lto.imported-registration.upload', $closed), $this->pair())
            ->assertForbidden();

        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertCount(2, Storage::disk('registration_documents')->allFiles());
    }

    public function test_a_failed_replacement_keeps_the_original_pair_and_stored_files(): void
    {
        $closed = $this->importClosed();
        $original = ImportedRegistrationDocument::where('lto_record_id', $closed->id)->get();

        $this->post(route('lto.imported-registration.upload', $closed), [
            'official_receipt' => $this->pdf('replacement.pdf'),
            'certificate_of_registration' => $this->file('invalid.pdf', 'Not a PDF'),
        ])->assertRedirect()->assertSessionHasErrors();

        $this->assertSame($original->modelKeys(), ImportedRegistrationDocument::where('lto_record_id', $closed->id)->pluck('id')->all());
        foreach ($original as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->assertCount(2, Storage::disk('registration_documents')->allFiles());
    }

    public function test_a_database_failure_rolls_back_the_whole_batch_and_removes_new_document_files(): void
    {
        $this->stage($this->rows(closed: 2));
        // Inject a late failure after another proof has already been stored.
        new ImportedRegistrationDocument;
        $dispatcher = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $dispatcher);
        try {
            ImportedRegistrationDocument::creating(function (ImportedRegistrationDocument $document) {
                if ($document->document_type === 'certificate_of_registration'
                    && LtoRecord::findOrFail($document->lto_record_id)->cs_no === 'CLOSED-002') {
                    throw new \RuntimeException('Simulated document database failure.');
                }
            });

            $this->confirm([2 => $this->pair('first'), 3 => $this->pair('second')])
                ->assertRedirect(route('lto.import.review', ['token' => session('lto_import.token')]))->assertSessionHasErrors(['closed_documents'])
                ->assertSessionHas('lto_import.token');
        } finally {
            Model::setEventDispatcher($dispatcher);
        }

        $this->assertNothingImported();
    }

    public function test_reimport_cannot_reopen_a_unit_previously_imported_as_registered(): void
    {
        $closed = $this->importClosed();
        $timestamp = $closed->getRawOriginal('imported_closed_at');

        $this->upload($this->rows(closed: 0))->assertRedirect()->assertSessionHas('vehicle_import_errors');

        $this->assertSame('Closed', $closed->fresh()->yana_status);
        $this->assertSame('Closed', $closed->fresh()->status);
        $this->assertSame($timestamp, $closed->fresh()->getRawOriginal('imported_closed_at'));
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertDatabaseCount('lto_records', 5);
    }

    public function test_closed_import_cannot_override_a_vehicle_with_an_existing_active_rfp(): void
    {
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'cs_no' => 'CLOSED-001', 'customer' => 'Existing customer',
            'status' => 'Funds Requested', 'yana_status' => 'For Request',
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'request_series_code' => 'MG NCR 10 001 26', 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'requested_date' => '2026-10-21',
            'total_amount' => 800, 'status' => 'Approved',
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => 800]);

        $response = $this->upload($this->rows());
        if ($response->status() === 200) {
            $response = $this->confirm([2 => $this->pair()]);
        }
        $response->assertRedirect()->assertSessionHas('vehicle_import_errors');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertSame('Funds Requested', $record->fresh()->status);
        $this->assertNull($record->fresh()->imported_closed_at);
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    private function importClosed(): LtoRecord
    {
        $this->stage();
        $this->confirm([2 => $this->pair()])->assertRedirect(route('lto.index'))->assertSessionHas('success');

        return $this->closed();
    }

    private function closed(): LtoRecord
    {
        return LtoRecord::where('cs_no', 'CLOSED-001')->sole();
    }

    private function stage(?array $rows = null): string
    {
        $this->upload($rows ?? $this->rows())->assertOk()->assertViewIs('lto.import-review');

        return session('lto_import.token');
    }

    private function confirm(array $documents = [], array $extra = []): TestResponse
    {
        return $this->post(route('lto.import.confirm'), [
            'token' => session('lto_import.token'), 'confirmed' => '1',
            'closed_documents' => $documents, ...$extra,
        ]);
    }

    private function assertNothingImported(): void
    {
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    private function rows(int $count = 5, int $closed = 1): array
    {
        $rows = [self::HEADERS];
        for ($index = 1; $index <= $count; $index++) {
            $identity = sprintf('%03d', $index);
            $rows[] = ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-20', 'CLOSED-'.$identity,
                'ENGINE-'.$identity, 'CHASSIS-'.$identity, 'Customer '.$identity,
                $index <= $closed ? 'Closed' : 'For Request'];
        }

        return $rows;
    }

    private function user(string $role = User::ROLE_LTO_STAFF, string $status = 'active', string $region = 'NCR'): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => $status, 'brand' => 'MG', 'region' => $region,
            'branch' => 'LTO '.$region.' Department',
        ]);
    }

    private function pair(?string $prefix = null): array
    {
        return [
            'official_receipt' => $this->pdf($prefix ? $prefix.'-receipt.pdf' : 'receipt.pdf'),
            'certificate_of_registration' => $this->pdf($prefix ? $prefix.'-certificate.pdf' : 'certificate.pdf'),
        ];
    }

    private function pdf(string $name): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'closed-registration-');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    private function upload(array $rows): TestResponse
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'closed-import-');
        try {
            (new Xlsx($book))->save($path);

            return $this->post(route('lto.import'), [
                'file' => new UploadedFile($path, 'registered-vehicles.xlsx', null, null, true),
            ]);
        } finally {
            $book->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
