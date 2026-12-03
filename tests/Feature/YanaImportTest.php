<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class YanaImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'REGION', 'MODEL', 'CS NO', 'CUSTOMER NAME', 'STATUS'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake(config('registration-documents.disk', 'registration_documents'));
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs($this->user());
    }

    public function test_five_for_request_rows_import_immediately_without_creating_a_pending_review(): void
    {
        $this->upload([self::HEADERS, ...$this->rows('READY')])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        foreach (LtoRecord::all() as $record) {
            $this->assertSame('For Request', $record->yana_status);
            $this->assertSame('Encoded', $record->status);
        }
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertNull(session('lto_import'));
    }

    #[DataProvider('invalidImportStatuses')]
    public function test_invalid_status_fails_the_whole_upload_and_opens_the_error_modal(string $status, string $hint): void
    {
        $response = $this->upload([
            self::HEADERS, $this->row('BAD-STATUS', $status), ...$this->rows('VALID', count: 4),
        ])->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $errors = session('vehicle_import_errors');
        $this->assertCount(1, $errors['rows']);
        $this->assertSame(2, $errors['rows'][0]['row']);
        $this->assertSame('BAD-STATUS', $errors['rows'][0]['cs_no']);
        $this->assertStringContainsString('For Request', implode(' ', $errors['rows'][0]['reasons']));
        $this->assertStringContainsString($hint, implode(' ', $errors['rows'][0]['hints']));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertNull(session('lto_import'));
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee('id="importErrorsModal"', false)->assertSee('data-auto-open-dialog', false)
            ->assertSee('Import failed')->assertSee('Worksheet row 2')->assertSee('No records were saved.')
            ->assertSee('BAD-STATUS')->assertSee($hint);
    }

    public static function invalidImportStatuses(): array
    {
        return [
            'upper case' => ['FOR REQUEST', 'Did you mean "For Request"?'],
            'lower case' => ['for request', 'Did you mean "For Request"?'],
            'extra internal spaces' => ['For   Request', 'Did you mean "For Request"?'],
            'misspelling' => ['For Reqeust', 'Did you mean "For Request"?'],
            'misspelled closed' => ['Clsoed', 'Did you mean "Closed"?'],
            'blank' => ['', 'Use "For Request" or "Closed".'],
        ];
    }

    public function test_fewer_than_five_rows_fail_without_counting_titles_headers_or_empty_rows(): void
    {
        $this->upload([
            ['Daily YANA releases'], self::HEADERS, ...$this->rows('TOO-FEW', count: 4), [], [],
        ])->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors', function ($errors) {
            return str_contains(implode(' ', $errors['messages']), 'Minimum 5 importing requests.');
        });
        $this->assertDatabaseEmpty('lto_records');
        $this->assertNull(session('lto_import'));
    }

    public function test_missing_status_column_fails_instead_of_assuming_or_requesting_a_status(): void
    {
        $rows = array_map(fn ($row) => array_slice($row, 0, 5), $this->rows('MISSING'));
        $this->upload([['BRANCH', 'REGION', 'MODEL', 'CS NO', 'CUSTOMER NAME'], ...$rows])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $errors = session('vehicle_import_errors');
        $this->assertCount(5, $errors['rows']);
        $this->assertSame([2, 3, 4, 5, 6], array_column($errors['rows'], 'row'));
        $this->assertStringContainsString('STATUS is required', implode(' ', $errors['rows'][0]['reasons']));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertNull(session('lto_import'));
    }

    public function test_invalid_status_must_be_corrected_in_a_reuploaded_workbook(): void
    {
        $this->upload([
            self::HEADERS, $this->row('CORRECTED-001', 'Pending Finance'), ...$this->rows('UNCHANGED', count: 4),
        ])->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertNull(session('lto_import'));
        $this->upload([
            self::HEADERS, $this->row('CORRECTED-001', 'For Request'), ...$this->rows('UNCHANGED', count: 4),
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'CORRECTED-001', 'yana_status' => 'For Request']);
    }

    public function test_closed_rows_pause_the_whole_import_and_show_physical_workbook_rows(): void
    {
        $existing = $this->record('EXISTING-001');
        $before = $existing->getRawOriginal();
        $response = $this->upload([
            ['Daily YANA releases'], self::HEADERS,
            $this->row('EXISTING-001', 'For Request', 'Changed Customer'), [],
            $this->row('CLOSED-001', 'Closed', 'Closed Customer'), ...$this->rows('PHYSICAL-FILL', count: 3),
        ])->assertOk()->assertViewIs('lto.import-review')
            ->assertSee('CLOSED-001')->assertSee('Closed Customer')->assertSee('Closed')->assertSee('Continue');
        $response->assertSee('Imported as Registered')->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="closed_documents[5][official_receipt]"', false)
            ->assertSee('name="closed_documents[5][certificate_of_registration]"', false);
        $warnings = $response->viewData('preview')['warnings'];
        $this->assertCount(2, $warnings);
        $this->assertSame(3, $warnings[0]['row']);
        $this->assertNotEmpty($warnings[0]['duplicate_prompt']);
        $this->assertSame(5, $warnings[1]['row']);
        $this->assertFalse($warnings[1]['requires_status']);
        $response->assertDontSee('name="statuses[', false);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_closed_upload_cannot_bypass_an_existing_active_rfp_or_change_its_snapshots(): void
    {
        $existing = $this->record('EXISTING-001');
        $payment = PaymentRequest::create([
            'rfp_number' => 'YANA-PRESERVED', 'brand' => 'MG', 'from_region' => 'NCR',
            'total_amount' => 800, 'status' => 'Approved', 'rate_snapshot' => ['lto_fee' => 650],
        ]);
        $item = $payment->items()->create([
            'lto_record_id' => $existing->id, 'amount' => 800,
            'item_description' => 'Saved registration fees',
            'unit_snapshot' => ['customer' => 'Original Customer', 'cs_no' => $existing->cs_no],
        ]);
        $paymentBefore = $payment->fresh()->getRawOriginal();
        $itemBefore = $item->fresh()->getRawOriginal();
        $before = $existing->getRawOriginal();
        $this->upload([
            self::HEADERS, $this->row('EXISTING-001', 'Closed', 'Updated Customer'), ...$this->rows('NEW', count: 4),
        ])->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertStringContainsString('already has an active RFP', implode(' ', session('vehicle_import_errors.rows.0.reasons')));
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertSame($paymentBefore, $payment->fresh()->getRawOriginal());
        $this->assertSame($itemBefore, $item->fresh()->getRawOriginal());
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertNull(session('lto_import'));
    }

    public function test_confirm_imports_closed_rows_as_registered_with_documents_and_keeps_completed_payment_snapshots(): void
    {
        $existing = $this->record('EXISTING-001');
        $payment = PaymentRequest::create([
            'rfp_number' => 'YANA-COMPLETED', 'brand' => 'MG', 'from_region' => 'NCR',
            'total_amount' => 800, 'status' => 'Closed', 'rate_snapshot' => ['lto_fee' => 650],
        ]);
        $item = $payment->items()->create([
            'lto_record_id' => $existing->id, 'amount' => 800,
            'item_description' => 'Completed registration fees',
            'unit_snapshot' => ['customer' => 'Original Customer', 'cs_no' => $existing->cs_no],
        ]);
        $paymentBefore = $payment->fresh()->getRawOriginal();
        $itemBefore = $item->fresh()->getRawOriginal();
        $response = $this->upload([
            self::HEADERS, $this->row('EXISTING-001', 'Closed', 'Updated Customer'), ...$this->rows('NEW', count: 4),
        ])->assertOk();
        $this->confirm($response->viewData('token'), [2])->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $existing->refresh();
        $this->assertSame('Closed', $existing->yana_status);
        $this->assertSame('Closed', $existing->status);
        $this->assertSame('Updated Customer', $existing->customer);
        $this->assertTrue($existing->wasImportedClosed());
        $this->assertNotNull($existing->imported_closed_at);
        $this->assertSame(auth()->id(), $existing->imported_closed_by);
        $this->assertSame('Mg NCR 10 008 26', $existing->request_series_code);
        $this->assertSame($paymentBefore, $payment->fresh()->getRawOriginal());
        $this->assertSame($itemBefore, $item->fresh()->getRawOriginal());
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        foreach ($existing->importedRegistrationDocuments as $document) {
            $this->assertSame(auth()->id(), $document->uploaded_by);
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'NEW-001', 'yana_status' => 'For Request', 'status' => 'Encoded']);
        $this->assertNull(session('lto_import'));
    }

    public function test_cancel_discards_the_pending_upload_without_importing_any_rows(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('CANCEL', 'Closed')])->assertOk();
        $pendingPath = session('lto_import.path');
        Storage::disk('local')->assertExists($pendingPath);
        $this->post(route('lto.import.cancel'), ['token' => $response->viewData('token')])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertNull(session('lto_import'));
        Storage::disk('local')->assertMissing($pendingPath);
    }

    #[DataProvider('unrecognizedVehicleValues')]
    public function test_unknown_model_or_color_still_requires_acknowledgment_for_an_otherwise_valid_upload(string $model, ?string $color, string $issue): void
    {
        $unknown = $this->row('UNKNOWN-VEHICLE', 'For Request');
        $unknown[2] = $model;
        $unknown[] = $color;
        $response = $this->upload([[...self::HEADERS, 'COLOR'], $unknown, ...$this->rows('KNOWN', count: 4)])
            ->assertOk()->assertViewIs('lto.import-review')->assertSee('Model or color not found');
        $unrecognized = $response->viewData('preview')['unrecognized'];
        $this->assertCount(1, $unrecognized);
        $this->assertSame($issue, $unrecognized[0]['issue']);
        $this->assertSame(2, $unrecognized[0]['row']);
        $this->assertDatabaseEmpty('lto_records');
        $this->post(route('lto.import.confirm'), ['token' => $response->viewData('token')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseEmpty('lto_records');
        $this->confirm($response->viewData('token'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'UNKNOWN-VEHICLE', 'model' => $model, 'color' => $color]);
    }

    public static function unrecognizedVehicleValues(): array
    {
        return [
            'unknown model' => ['UNLISTED FUTURE VEHICLE', null, 'model'],
            'unknown color' => ['MG 5', 'Unlisted Violet Finish', 'color'],
        ];
    }

    public function test_new_upload_preserves_prior_review_and_selecting_each_draft_uses_its_own_token(): void
    {
        $first = $this->upload([self::HEADERS, ...$this->rows('OLD-UPLOAD', 'Closed')])->assertOk();
        $oldToken = $first->viewData('token');
        $oldPath = session('lto_import.path');
        Storage::disk('local')->assertExists($oldPath);
        $second = $this->upload([self::HEADERS, ...$this->rows('NEW-UPLOAD', 'Closed')])->assertOk();
        $newToken = $second->viewData('token');
        $this->assertNotSame($oldToken, $newToken);
        Storage::disk('local')->assertExists($oldPath);
        Storage::disk('local')->assertExists(session('lto_import.path'));
        $this->get(route('lto.import.review', ['token' => $oldToken]))->assertOk()->assertViewHas('token', $oldToken)
            ->assertSee('OLD-UPLOAD-001')->assertDontSee('NEW-UPLOAD-001');
        $this->assertDatabaseEmpty('lto_records');
        $this->get(route('lto.import.review', ['token' => $newToken]))->assertOk()->assertViewHas('token', $newToken)
            ->assertSee('NEW-UPLOAD-001')->assertDontSee('OLD-UPLOAD-001');
        $this->confirm($newToken, range(2, 6))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'NEW-UPLOAD-001']);
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'OLD-UPLOAD-001']);
        Storage::disk('local')->assertExists($oldPath);
        $this->assertDatabaseHas('vehicle_import_drafts', ['token' => $oldToken]);
    }

    public function test_invalid_upload_keeps_the_old_pending_review(): void
    {
        $first = $this->upload([self::HEADERS, ...$this->rows('OLD-REVIEW', 'Closed')])->assertOk();
        $oldPath = session('lto_import.path');
        $this->upload([self::HEADERS, ...$this->rows('INVALID-REPLACEMENT', 'Pending Finance')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        Storage::disk('local')->assertExists($oldPath);
        $this->assertSame($first->viewData('token'), session('lto_import.token'));
        $this->get(route('lto.import.review', ['token' => $first->viewData('token')]))->assertOk()->assertSee('OLD-REVIEW-001');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_downloaded_template_leaves_import_preset_instructions_on_the_website(): void
    {
        $contents = $this->get(route('lto.template'))->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'yana-template-');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::load($path);
            try {
                $sheet = $book->getSheetByName('Proposed template');
                $this->assertNotNull($sheet);
                $this->assertSame('STATUS', $sheet->getCell('J1')->getValue());
                $this->assertSame([], $sheet->getDataValidationCollection());
                $this->assertNull($book->getSheetByName('Guide - Branches'));
                foreach ($book->getAllSheets() as $bookSheet) {
                    $text = json_encode($bookSheet->toArray());
                    $this->assertStringNotContainsString('Minimum 5', $text);
                    $this->assertStringNotContainsString('approved preset', $text);
                }
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_confirm_requires_acknowledgment_and_ignores_submitted_vehicle_and_status_overrides(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('ORIGINAL', 'Closed')])->assertOk();
        $token = $response->viewData('token');
        $this->post(route('lto.import.confirm'), ['token' => $token])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors', function ($errors) {
                return str_contains(implode(' ', $errors['messages']), 'confirmed');
            });
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame($token, session('lto_import.token'));
        $this->post(route('lto.import.confirm'), [
            'token' => $token, 'confirmed' => 1,
            'rows' => [['cs_no' => 'FORGED-001', 'yana_status' => 'For Request']],
            'statuses' => [2 => 'Pending Finance', 3 => 'For Request'],
            'statuses_json' => '{"2":"For Request","3":"Pending Finance"}',
            'closed_documents' => $this->closedDocuments(range(2, 6)),
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame(['Closed'], LtoRecord::distinct()->pluck('yana_status')->all());
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'ORIGINAL-001', 'yana_status' => 'Closed']);
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'FORGED-001']);
        $this->assertSame(['Closed'], LtoRecord::distinct()->pluck('status')->all());
        $this->assertSame(5, LtoRecord::whereNotNull('imported_closed_at')->where('imported_closed_by', auth()->id())->count());
        $this->assertDatabaseCount('imported_registration_documents', 10);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_invalid_token_does_not_import_or_consume_the_valid_pending_upload(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('TOKEN', 'Closed')])->assertOk();
        $token = $response->viewData('token');
        $this->confirm('00000000-0000-4000-8000-000000000000')
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame($token, session('lto_import.token'));
        $this->confirm($token, range(2, 6))->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect(route('lto.index'));
        $this->assertDatabaseCount('lto_records', 5);
    }

    public function test_expired_pending_upload_cannot_be_confirmed_and_its_file_is_deleted(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('EXPIRED', 'Closed')])->assertOk();
        $pendingPath = session('lto_import.path');
        $this->travel(8)->days();
        $this->confirm($response->viewData('token'))->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                return str_contains(implode(' ', $errors['messages']), 'expired');
            });
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertNull(session('lto_import'));
        Storage::disk('local')->assertMissing($pendingPath);
    }

    public function test_another_user_cannot_confirm_pending_upload_from_the_same_session(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('OWNER', 'Closed')])->assertOk();
        $this->actingAs($this->user());
        $this->confirm($response->viewData('token'))->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_successfully_confirmed_token_cannot_be_replayed(): void
    {
        $response = $this->upload([self::HEADERS, ...$this->rows('ONCE', 'Closed')])->assertOk();
        $token = $response->viewData('token');
        $this->confirm($token, range(2, 6))->assertSessionHasNoErrors()->assertSessionHas('success');
        LtoRecord::where('cs_no', 'ONCE-001')->firstOrFail()->update(['customer' => 'Changed After Import']);
        $this->confirm($token)->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'ONCE-001', 'customer' => 'Changed After Import']);
    }

    public function test_large_valid_upload_preserves_the_last_closed_status_and_physical_row(): void
    {
        $response = $this->upload([
            self::HEADERS, ...$this->rows('LARGE', count: 199), $this->row('LARGE-200', 'Closed'),
        ])->assertOk();
        $this->assertCount(200, $response->viewData('preview')['rows']);
        $this->assertSame([201], array_column($response->viewData('preview')['warnings'], 'row'));
        $this->assertDatabaseEmpty('lto_records');
        $this->confirm($response->viewData('token'), [201])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 200);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'LARGE-200', 'yana_status' => 'Closed']);
        $registered = LtoRecord::where('cs_no', 'LARGE-200')->firstOrFail();
        $this->assertTrue($registered->wasImportedClosed());
        $this->assertCount(2, $registered->importedRegistrationDocuments);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_dealer_cannot_start_or_confirm_vehicle_import(): void
    {
        $this->actingAs($this->user(User::ROLE_DEALERS));
        $this->upload([self::HEADERS, ...$this->rows('DEALER', 'Closed')])->assertForbidden();
        $this->post(route('lto.import.confirm'), [
            'token' => 'forged-token', 'confirmed' => 1, 'statuses' => [2 => 'Closed'],
        ])->assertForbidden();
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    #[DataProvider('invalidManualStatuses')]
    public function test_editing_vehicle_status_accepts_only_for_request_or_closed(mixed $status): void
    {
        $record = LtoRecord::create([
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS', 'model' => 'MG 5', 'cs_no' => 'MANUAL-001',
            'customer' => 'Manual Customer', 'yana_status' => 'For Request',
        ]);
        $this->put(route('lto.update', $record), [
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS', 'model' => 'MG 5', 'cs_no' => 'MANUAL-001',
            'customer' => 'Manual Customer', 'yana_status' => $status,
        ])->assertSessionHasErrors('yana_status');
        $this->assertSame('For Request', $record->fresh()->yana_status);
    }

    public static function invalidManualStatuses(): array
    {
        return [['Completed'], ['FOR REQUEST'], [''], [null], [['Closed']]];
    }

    public function test_manual_creation_starts_for_request_without_overriding_internal_workflow_status(): void
    {
        $this->post(route('lto.store'), [
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS', 'model' => 'MG 5', 'cs_no' => 'MANUAL-CLOSED',
            'customer' => 'MANUAL CUSTOMER', 'yana_status' => 'Closed', 'status' => 'Completed',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));
        $this->assertDatabaseHas('lto_records', [
            'cs_no' => 'MANUAL-CLOSED', 'yana_status' => 'For Request', 'status' => 'Encoded',
        ]);
    }

    private function upload(array $rows): TestResponse
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('YANA daily releases')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'yana-import-');
        try {
            (new Xlsx($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('yana-releases.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }

        return $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $file]);
    }

    private function confirm(string $token, array $closedRows = []): TestResponse
    {
        return $this->post(route('lto.import.confirm'), compact('token') + [
            'confirmed' => 1, 'closed_documents' => $this->closedDocuments($closedRows),
        ]);
    }

    private function closedDocuments(array $worksheetRows): array
    {
        $documents = [];
        foreach ($worksheetRows as $row) {
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $documents[$row][$type] = UploadedFile::fake()->createWithContent(
                    $type.'-row-'.$row.'.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"
                );
            }
        }

        return $documents;
    }

    private function rows(string $prefix, string $status = 'For Request', int $count = 5): array
    {
        return array_map(fn ($number) => $this->row($prefix.'-'.str_pad($number, 3, '0', STR_PAD_LEFT), $status), range(1, $count));
    }

    private function row(string $csNo, string $status, string $customer = 'YANA CUSTOMER'): array
    {
        return ['MG OTIS', 'NCR', 'MG 5', $csNo, $customer, $status];
    }

    private function user(string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => 'active', 'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
    }

    private function record(string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS', 'model' => 'MG 5',
            'cs_no' => $csNo, 'customer' => 'Original Customer', 'status' => 'Funds Requested',
            'yana_status' => 'For Request', 'request_series_code' => 'Mg NCR 10 008 26', ...$overrides,
        ])->fresh();
    }
}
