<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\RegistrationDocumentText;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Mockery;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationDocumentVerificationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('local');
        Storage::fake('registration_documents');
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
        $this->actingAs($this->staff);

        // Replace only OCR/text extraction; actual filename, field and workflow validation still run.
        $reader = Mockery::mock(RegistrationDocumentText::class);
        $reader->shouldReceive('extract')->andReturnUsing(function (string $path): string {
            $parts = explode("\n%TEST-TEXT\n", file_get_contents($path), 2);

            return $parts[1] ?? '';
        });
        $this->instance(RegistrationDocumentText::class, $reader);
    }

    public function test_rfp_pair_can_be_checked_before_uploading_without_saving_files_or_changing_workflow(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $requestBefore = $rfp->fresh()->toArray();
        $itemBefore = $item->fresh()->toArray();
        $recordBefore = $item->record->fresh()->toArray();

        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(withPhysicalPlate: false), 'validation_only' => '1',
        ])->assertOk()->assertJson(['success' => true, 'validated' => true]);

        $this->assertSame($requestBefore, $rfp->fresh()->toArray());
        $this->assertSame($itemBefore, $item->fresh()->toArray());
        $this->assertSame($recordBefore, $item->record->fresh()->toArray());
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_rfp_precheck_rejects_mismatched_documents(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $this->postJson($url, [
            ...$this->pair(['chassis_no' => 'WRONG-CHASSIS'], withPhysicalPlate: false), 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('certificate_of_registration');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_rfp_precheck_uses_a_saved_counterpart_without_storing_the_selected_replacement(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $this->postJson($url, $this->pair())->assertOk();
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $certificate]))->assertOk();
        $filesBefore = Storage::disk('registration_documents')->allFiles();

        $this->postJson($url, [
            'certificate_of_registration' => $this->pdf('certificate_of_registration'), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true);

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame(1, $item->registrationDocuments()->count());
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());
    }

    public function test_rfp_precheck_and_accepted_mismatches_never_change_saved_vehicle_details(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $documents = fn () => [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'GREEN', 'address' => '789 OR STREET, MAKATI CITY', 'mv_file_no' => '9988776655', 'plate_assignment' => 'NEW 6789']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['color' => 'BLUE', 'address' => '456 CR STREET, MAKATI CITY', 'mv_file_no' => '9988776655', 'plate_assignment' => 'NEW 6789']),
        ];
        $this->postJson($url, [...$documents(), 'validation_only' => '1'])
            ->assertUnprocessable()->assertJsonPath('mismatch_required', true)->assertJsonCount(2, 'mismatches')
            ->assertJsonPath('mismatches.0.document_type', 'official_receipt')
            ->assertJsonPath('mismatches.1.document_type', 'certificate_of_registration');
        $this->postJson($url, [...$documents(), 'validation_only' => '1', 'mismatch_acknowledged' => '1'])
            ->assertOk()->assertJsonPath('validated', true);
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertSame($this->vehicle()['address'], $item->record->fresh()->address);
        $this->assertSame($this->vehicle()['address'], $item->fresh()->unit_snapshot['address']);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());

        $this->postJson($url, [...$documents(), 'mismatch_acknowledged' => '1', 'has_physical_plate' => '1'])->assertOk();
        $this->assertSame('White', $item->record->fresh()->color);
        $this->assertSame('White', $item->fresh()->unit_snapshot['color']);
        $this->assertSame('456 CR STREET, MAKATI CITY', $item->record->fresh()->address);
        $this->assertSame('456 CR STREET, MAKATI CITY', $item->fresh()->unit_snapshot['address']);
        $this->assertSame('9988776655', $item->record->fresh()->mv_file_no);
        $this->assertSame('9988776655', $item->fresh()->unit_snapshot['mv_file_no']);
        $this->assertSame('NEW 6789', $item->record->fresh()->plate_assignment);
        $this->assertSame('NEW 6789', $item->fresh()->unit_snapshot['plate_assignment']);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertOk();
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertOk();
        $this->assertSame('Finished', $rfp->fresh()->status);
    }

    #[DataProvider('recordModes')]
    public function test_rfp_precheck_and_upload_ignore_model_differences_without_changing_the_model(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest(snapshotOnly: $snapshotOnly);
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $documents = fn () => [
            'official_receipt' => $this->pdf('official_receipt', ['model' => 'OR MODEL']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['model' => 'DIFFERENT CR MODEL']),
        ];
        $this->postJson($url, [...$documents(), 'validation_only' => '1'])
            ->assertOk()->assertJsonPath('validated', true)->assertJsonMissingPath('mismatches');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->postJson($url, [...$documents(), 'has_physical_plate' => '0'])->assertOk()
            ->assertJsonPath('values.model', $this->vehicle()['model']);
        $this->assertSame($this->vehicle()['model'], $item->fresh()->unit_snapshot['model']);
        if (! $snapshotOnly) {
            $this->assertSame($this->vehicle()['model'], $item->record->fresh()->model);
        }
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_import_review_ignores_model_differences_during_precheck_staging_and_confirmation(): void
    {
        $token = $this->stageImport();
        $payload = fn () => ['token' => $token, 'row' => 2, 'closed_documents' => [2 => [
            'official_receipt' => $this->pdf('official_receipt', ['model' => 'OR MODEL']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['model' => 'DIFFERENT CR MODEL']),
        ]]];
        $this->postJson(route('lto.import.documents'), [...$payload(), 'validation_only' => '1'])
            ->assertOk()->assertJsonPath('validated', true)->assertJsonMissingPath('mismatches');
        $this->postJson(route('lto.import.documents'), [...$payload(), 'has_physical_plate' => '0'])->assertOk();
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->assertSame($this->vehicle()['model'], LtoRecord::where('cs_no', 'IMPORT-2')->sole()->model);
    }

    public function test_import_review_lists_each_document_mismatch_and_preserves_workbook_values_after_confirmation(): void
    {
        $token = $this->stageImport();
        $payload = fn () => ['token' => $token, 'row' => 2, 'closed_documents' => [2 => [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'GREEN', 'address' => '789 OR STREET, MAKATI CITY']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['color' => 'BLUE', 'address' => '456 CR STREET, MAKATI CITY']),
        ]]];
        $url = route('lto.import.documents');
        $this->postJson($url, [...$payload(), 'validation_only' => '1'])
            ->assertUnprocessable()->assertJsonPath('mismatch_required', true)->assertJsonCount(4, 'mismatches')
            ->assertJsonPath('mismatches.0.proposed', '789 OR STREET, MAKATI CITY')
            ->assertJsonPath('mismatches.1.proposed', '456 CR STREET, MAKATI CITY');
        $this->postJson($url, [...$payload(), 'validation_only' => '1', 'mismatch_acknowledged' => '1'])
            ->assertOk()->assertJsonPath('validated', true);
        $this->assertDatabaseEmpty('lto_records');
        $this->postJson($url, [...$payload(), 'has_physical_plate' => '0', 'mismatch_acknowledged' => '1'])
            ->assertOk()->assertJsonPath('values.color', 'White')->assertJsonPath('values.address', $this->vehicle()['address']);
        $preview = json_decode(Storage::disk('local')->get('vehicle-imports/'.$token.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('registration_overrides', $preview);
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $record = LtoRecord::where('cs_no', 'IMPORT-2')->sole();
        $this->assertSame('White', $record->color);
        $this->assertSame($this->vehicle()['address'], $record->address);
        $this->assertDatabaseCount('imported_registration_documents', 2);
    }

    public function test_rfp_precheck_enforces_request_scope_ownership_and_upload_status(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        [$otherRfp, $otherItem] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $otherItem]), [
            ...$this->pair(), 'validation_only' => '1',
        ])->assertNotFound();
        $rfp->update(['status' => 'Rejected']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(), 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('registration');
        $outsider = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'CEBU']);
        $this->actingAs($outsider)->postJson(route('rfp.registration.upload', [$otherRfp, $otherItem]), [
            ...$this->pair(), 'validation_only' => '1',
        ])->assertForbidden();
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_mismatched_cr_rejects_the_entire_pair_without_files_or_workflow_changes(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair([
            'chassis_no' => 'DIFFERENT-CHASSIS',
        ]))->assertUnprocessable()->assertJsonValidationErrors('certificate_of_registration');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_at);
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_redirected_upload_validation_preserves_separate_document_errors_for_the_modal(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $messages = [
            'official_receipt' => [
                'Plate number on the document does not match the entered vehicle information.',
                'Address on the document does not match the entered vehicle information.',
            ],
            'certificate_of_registration' => [
                'Engine number on the document does not match the entered vehicle information.',
                'Chassis number on the document does not match the entered vehicle information.',
                'Address on the document does not match the entered vehicle information.',
            ],
            'has_physical_plate' => ['Select Yes or No to indicate whether this vehicle has a physical plate.'],
        ];

        $response = $this->withSession([
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($messages)),
            '_old_input' => ['registration_item_id' => (string) $item->id],
        ])->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('id="rfp-registration-validation-modal"', false)
            ->assertSee('role="tablist" aria-label="Document validation errors"', false)
            ->assertSee('css/registration-validation.css', false)
            ->assertSee('js/registration-validation.js', false)
            ->assertDontSee('Please check the following errors:');

        $html = $response->getContent();
        $this->assertSame(1, preg_match('/<script[^>]*id="rfp-registration-initial-errors"[^>]*>(.*?)<\/script>/s', $html, $matches));
        $this->assertSame([
            'itemId' => (string) $item->id,
            'errors' => $messages,
        ], json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR));

        // The modal receives every issue, while the page avoids repeating them in inline lists.
        foreach (array_unique(array_merge(...array_values($messages))) as $message) {
            $response->assertDontSee('<li>'.$message.'</li>', false)
                ->assertDontSee('<p class="rfp-registration-error" role="alert">'.$message.'</p>', false);
        }
    }

    public function test_unrelated_validation_errors_keep_the_normal_page_alert(): void
    {
        [$rfp] = $this->registrationRequest();
        $message = 'Confirm that you have verified all documents are accurate before finishing this request.';

        $this->withSession([
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['verified' => [$message]])),
            '_old_input' => ['verified' => '0'],
        ])->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('Please check the following errors:')
            ->assertSee('<li>'.$message.'</li>', false)
            ->assertDontSee('id="rfp-registration-initial-errors"', false);
    }

    public function test_redirected_imported_document_errors_use_the_modal_without_duplicate_page_alerts(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $this->post(route('lto.imported-registration.upload', $record), [
            ...$this->pair(['engine_no' => 'WRONG-ENGINE', 'address' => 'WRONG ADDRESS']),
            'return_to_edit' => '1',
        ])->assertRedirect(route('lto.edit', $record))
            ->assertSessionHasErrors('certificate_of_registration');
        $messages = session('errors')->getMessages();

        $response = $this->get(route('lto.edit', $record))->assertOk()
            ->assertSee('id="rfp-registration-validation-modal"', false)
            ->assertSee('js/registration-validation.js', false)
            ->assertSee('data-registration-validation-details', false)
            ->assertDontSee('Please check the following errors:')
            ->assertDontSee('data-upload-error', false)
            ->assertDontSee('data-document-error', false);
        $this->assertSame(1, preg_match('/<script[^>]*id="imported-registration-initial-errors"[^>]*>(.*?)<\/script>/s', $response->getContent(), $matches));
        $this->assertSame($messages, json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_manual_vehicle_errors_on_the_same_edit_page_keep_the_normal_alert(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $message = 'Confirm the change to physical plate availability before saving.';
        $this->withSession([
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['physical_plate_confirmed' => [$message]])),
        ])->get(route('lto.edit', $record))->assertOk()
            ->assertSee('Please check the following errors:')
            ->assertSee($message)
            ->assertDontSee('id="imported-registration-initial-errors"', false);
    }

    public function test_redirected_import_review_errors_use_the_document_modal_without_inline_duplicates(): void
    {
        $token = $this->stageImport();
        $this->post(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '0',
            'closed_documents' => [2 => $this->pair(['chassis_no' => 'WRONG-CHASSIS'], withPhysicalPlate: false)],
        ])->assertRedirect(route('lto.import.review', ['token' => $token]))
            ->assertSessionHasErrors('closed_documents.2.certificate_of_registration');
        $messages = session('errors')->getMessages();

        $response = $this->get(route('lto.import.review', ['token' => $token]))->assertOk()
            ->assertSee('id="rfp-registration-validation-modal"', false)
            ->assertSee('js/registration-validation.js', false)
            ->assertSee('data-registration-validation-details', false)
            ->assertDontSee('Please check the following errors:')
            ->assertDontSee('id="importErrorsModal"', false)
            ->assertDontSee('data-closed-document-error', false);
        $this->assertSame(1, preg_match('/<script[^>]*id="closed-registration-initial-errors"[^>]*>(.*?)<\/script>/s', $response->getContent(), $matches));
        $this->assertSame($messages, json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseEmpty('lto_records');
    }

    #[DataProvider('requiredIdentityFields')]
    public function test_each_entered_identity_field_is_required_before_accepting_documents(string $field): void
    {
        [$rfp, $item] = $this->registrationRequest([$field => '']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair())
            ->assertUnprocessable()->assertJsonValidationErrors('official_receipt');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public static function requiredIdentityFields(): array
    {
        return array_map(fn ($field) => [$field], [
            'customer', 'engine_no', 'chassis_no',
        ]);
    }

    #[DataProvider('invalidFilenames')]
    public function test_nonmatching_or_nonuppercase_filename_rejects_pair_atomically(string $filename): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $files = $this->pair();
        $files['official_receipt'] = $this->pdf('official_receipt', filename: $filename);
        $files['has_physical_plate'] = '0';
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $files)
            ->assertUnprocessable()->assertJsonValidationErrors('official_receipt');

        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public static function invalidFilenames(): array
    {
        return [
            'lowercase customer filename' => ['Abram Lance Cuvinar OR.pdf'],
            'another customer' => ['ANOTHER CUSTOMER OR.pdf'],
            'wrong document suffix' => ['ABRAM LANCE CUVINAR CR.pdf'],
        ];
    }

    #[DataProvider('recordModes')]
    public function test_matching_documents_complete_and_finish_live_and_snapshot_only_vehicles(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest(snapshotOnly: $snapshotOnly);
        $this->assertSame($snapshotOnly, $item->lto_record_id === null);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair())
            ->assertOk()->assertJsonPath('success', true);

        $this->assertSame('Closed', $rfp->fresh()->status);
        $this->assertNotNull($item->fresh()->registration_verified_at);
        $this->assertSame($this->staff->id, $item->fresh()->registration_verified_by);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        foreach ($item->registrationDocuments()->get() as $document) {
            Storage::disk($document->disk)->assertExists($document->path);
        }
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertOk();
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertOk();
        $this->assertSame('Finished', $rfp->fresh()->status);
        $this->assertNotNull($rfp->fresh()->finished_at);
    }

    public static function recordModes(): array
    {
        return ['live record' => [false], 'snapshot only' => [true]];
    }

    public function test_changed_vehicle_information_blocks_a_second_document_that_would_complete_a_stale_pair(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair())->assertOk();
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $certificate]))->assertOk();
        $filesBefore = Storage::disk('registration_documents')->allFiles();
        $item->record->update(['color' => 'BLACK']);

        // This CR matches current data; the already stored OR still carries the old color.
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['color' => 'BLACK']),
            'has_physical_plate' => '0',
        ])->assertUnprocessable();

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNull($item->fresh()->registration_verified_at);
        $this->assertDatabaseCount('vehicle_registration_documents', 1);
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());
    }

    public function test_changed_current_vehicle_information_prevents_review_and_final_signoff(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair())->assertOk();
        $verifiedAt = $item->fresh()->getRawOriginal('registration_verified_at');
        $item->record->update(['engine_no' => 'EDITED-ENGINE']);

        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertUnprocessable();
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertUnprocessable();

        $this->assertSame('Closed', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->finished_at);
        $this->assertSame($verifiedAt, $item->fresh()->getRawOriginal('registration_verified_at'));
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_import_staging_rejects_mismatched_pair_without_storing_either_document(): void
    {
        $token = $this->stageImport();
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2,
            'has_physical_plate' => '0',
            'closed_documents' => [2 => $this->pair(['mv_file_no' => 'DIFFERENT-FILE'], withPhysicalPlate: false)],
        ])->assertUnprocessable()->assertJsonValidationErrors('closed_documents.2.certificate_of_registration');

        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports/'.$token.'/2'));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    #[DataProvider('recordModes')]
    public function test_accepted_document_mismatches_preserve_live_and_snapshot_only_vehicles(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest(snapshotOnly: $snapshotOnly);
        $different = ['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY', 'plate_assignment' => 'NEW 6789', 'mv_file_no' => '9988776655'];
        $files = fn () => [
            'official_receipt' => $this->pdf('official_receipt', [...$different, 'model' => 'IGNORED MODEL']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', [...$different, 'model' => 'IGNORED MODEL']),
            'has_physical_plate' => '1',
        ];
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $files())
            ->assertUnprocessable()->assertJsonPath('mismatch_required', true)->assertJsonCount(2, 'mismatches');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$files(), 'mismatch_acknowledged' => '1', 'address' => 'UNTRUSTED CLIENT VALUE',
        ])->assertOk()->assertJsonPath('values.model', $this->vehicle()['model'])
            ->assertJsonPath('values.color', $this->vehicle()['color'])
            ->assertJsonPath('values.address', '456 NEW STREET, MAKATI CITY')
            ->assertJsonPath('values.plate_assignment', 'NEW 6789')
            ->assertJsonPath('values.mv_file_no', '9988776655');
        $this->assertSame($this->vehicle()['color'], $item->fresh()->unit_snapshot['color']);
        if (! $snapshotOnly) {
            $this->assertSame($this->vehicle()['color'], $item->record->fresh()->color);
        }
        foreach (['address', 'plate_assignment', 'mv_file_no'] as $field) {
            $this->assertSame($different[$field], $item->fresh()->unit_snapshot[$field]);
            if (! $snapshotOnly) {
                $this->assertSame($different[$field], $item->record->fresh()->{$field});
            }
        }
        $this->assertSame('Closed', $rfp->fresh()->status);
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertOk();
    }

    public function test_confirmation_accepts_readable_identity_differences_but_never_invalid_documents(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $this->postJson($url, [...$this->pair(['engine_no' => 'WRONG ENGINE']), 'mismatch_acknowledged' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('mismatch_acknowledged');
        $this->postJson($url, [
            ...$this->pair(), 'official_receipt' => $this->pdf('official_receipt', filename: 'WRONG CUSTOMER OR.pdf'),
            'mismatch_acknowledged' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('official_receipt')->assertJsonMissingPath('mismatch_required');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->postJson($url, [...$this->pair(['engine_no' => 'WRONG ENGINE']), 'mismatch_acknowledged' => '1'])->assertOk();
        $this->assertSame($this->vehicle()['engine_no'], $item->record->fresh()->engine_no);
        $this->assertSame($this->vehicle()['engine_no'], $item->fresh()->unit_snapshot['engine_no']);
    }

    public function test_import_pair_checks_immediately_without_a_physical_plate_answer_and_preserves_values_after_confirmation(): void
    {
        $token = $this->stageImport();
        $corrected = ['address' => '456 NEW STREET, MAKATI CITY'];
        $files = fn () => [2 => [
            'official_receipt' => $this->pdf('official_receipt', $corrected),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $corrected),
        ]];
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'validation_only' => '1', 'closed_documents' => $files(),
        ])->assertUnprocessable()->assertJsonPath('mismatches.0.field', 'address')
            ->assertJsonMissingPath('errors.has_physical_plate');
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'validation_only' => '1', 'closed_documents' => $files(),
            'mismatch_acknowledged' => '1',
        ])->assertOk()->assertJsonPath('validated', true);
        $preview = json_decode(Storage::disk('local')->get('vehicle-imports/'.$token.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->vehicle()['address'], $preview['rows'][0]['values']['address']);
        $this->assertArrayNotHasKey('registration_documents', $preview);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports/'.$token.'/2'));

        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'closed_documents' => $files(), 'mismatch_acknowledged' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('has_physical_plate');
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'closed_documents' => $files(), 'mismatch_acknowledged' => '1',
            'has_physical_plate' => '0',
        ])->assertOk()->assertJsonPath('values.address', $this->vehicle()['address']);
        $this->assertDatabaseEmpty('lto_records');
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])->assertRedirect(route('lto.index'));
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'IMPORT-2', 'address' => $this->vehicle()['address'], 'has_physical_plate' => false]);
    }

    public function test_imported_replacement_preserves_the_record_and_linked_snapshot_after_acceptance(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $record = $item->record;
        $record->update(['status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now()]);
        $corrected = ['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY', 'mv_file_no' => '9988776655', 'plate_assignment' => 'NEW 6789'];
        $files = fn () => [
            'official_receipt' => $this->pdf('official_receipt', $corrected),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $corrected),
        ];
        $this->postJson(route('lto.imported-registration.upload', $record), $files())->assertUnprocessable()
            ->assertJsonPath('mismatches.0.field', 'color');
        $this->assertSame($this->vehicle()['address'], $record->fresh()->address);
        $this->postJson(route('lto.imported-registration.upload', $record), [
            ...$files(), 'mismatch_acknowledged' => '1',
        ])->assertOk()->assertJsonPath('values.color', 'White')
            ->assertJsonPath('values.address', '456 NEW STREET, MAKATI CITY')
            ->assertJsonPath('values.mv_file_no', '9988776655')
            ->assertJsonPath('values.plate_assignment', 'NEW 6789');
        $this->assertSame('White', $record->fresh()->color);
        $this->assertSame('White', $item->fresh()->unit_snapshot['color']);
        foreach (['address', 'mv_file_no', 'plate_assignment'] as $field) {
            $this->assertSame($corrected[$field], $record->fresh()->{$field});
            $this->assertSame($corrected[$field], $item->fresh()->unit_snapshot[$field]);
        }
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public function test_an_accepted_mismatch_rolls_back_with_the_upload_when_document_metadata_cannot_be_saved(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        Event::listen('eloquent.creating: '.VehicleRegistrationDocument::class, function () {
            throw new \RuntimeException('Simulated document metadata failure');
        });
        $corrected = ['address' => '456 NEW STREET, MAKATI CITY'];
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('official_receipt', $corrected),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $corrected),
            'has_physical_plate' => '1', 'mismatch_acknowledged' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('registration');
        $this->assertSame($this->vehicle()['address'], $item->record->fresh()->address);
        $this->assertSame($this->vehicle()['address'], $item->fresh()->unit_snapshot['address']);
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_existing_imported_vehicle_preserves_fields_when_mismatched_documents_are_accepted(): void
    {
        $record = LtoRecord::create([...$this->vehicle(), 'cs_no' => 'IMPORT-2',
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        [$historical] = $this->registrationRequest();
        $historical->update(['status' => 'Cancelled']);
        $snapshot = $historical->items()->create([
            'lto_record_id' => $record->id, 'unit_snapshot' => $this->vehicle(),
            'item_description' => 'Historical fees', 'amount' => 0,
        ]);
        $token = $this->stageImport();
        $corrected = ['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY'];
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '0',
            'closed_documents' => [2 => [
                'official_receipt' => $this->pdf('official_receipt', $corrected),
                'certificate_of_registration' => $this->pdf('certificate_of_registration', $corrected),
            ]], 'mismatch_acknowledged' => '1',
        ])->assertOk();
        $this->assertSame($this->vehicle()['model'], $record->fresh()->model);
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        foreach ($corrected as $field => $value) {
            $this->assertSame($this->vehicle()[$field], $record->fresh()->{$field});
            $this->assertSame($this->vehicle()[$field], $snapshot->fresh()->unit_snapshot[$field]);
        }
    }

    #[DataProvider('changedApprovedDocumentFields')]
    public function test_final_import_rechecks_accepted_mismatches_against_exact_document_contents(bool $omitField): void
    {
        $record = LtoRecord::create([...$this->vehicle(), 'cs_no' => 'IMPORT-2',
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $token = $this->stageImport();
        $corrected = ['color' => 'BLACK'];
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '0',
            'closed_documents' => [2 => [
                'official_receipt' => $this->pdf('official_receipt', $corrected),
                'certificate_of_registration' => $this->pdf('certificate_of_registration', $corrected),
            ]], 'mismatch_acknowledged' => '1',
        ])->assertOk();
        $preview = json_decode(Storage::disk('local')->get('vehicle-imports/'.$token.'.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($omitField ? ['official_receipt', 'certificate_of_registration'] : ['certificate_of_registration'] as $type) {
            $contents = $this->contents($type, ['model' => 'ANOTHER MODEL', 'color' => 'BLUE']);
            if ($omitField) {
                $contents = str_replace("\nPLATE NO.: NAA 1234", '', $contents);
            }
            Storage::disk('local')->put($preview['registration_documents'][2][$type]['path'], $contents);
        }
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.import.review', ['token' => $token]))->assertSessionHasErrors();
        $this->assertSame($this->vehicle()['model'], $record->fresh()->model);
        $this->assertSame($this->vehicle()['color'], $record->fresh()->color);
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public static function changedApprovedDocumentFields(): array
    {
        return ['changed printed field' => [false], 'missing printed field' => [true]];
    }

    public function test_final_import_revalidates_staged_document_contents_before_creating_records(): void
    {
        $token = $this->stageImport();
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'closed_documents' => [2 => $this->pair(withPhysicalPlate: false)],
            'has_physical_plate' => '0',
        ])->assertOk();
        $preview = json_decode(Storage::disk('local')->get('vehicle-imports/'.$token.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $path = $preview['registration_documents'][2]['certificate_of_registration']['path'];
        Storage::disk('local')->put($path, $this->contents('certificate_of_registration', ['engine_no' => 'CHANGED-ENGINE']));

        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect()->assertSessionHasErrors('closed_documents.2.certificate_of_registration');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
        $this->assertCount(2, Storage::disk('local')->allFiles('vehicle-imports/'.$token.'/2'));
    }

    public function test_imported_document_replacement_mismatch_preserves_existing_pair_and_private_files(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $this->postJson(route('lto.imported-registration.upload', $record), $this->pair())->assertOk();
        $documentsBefore = $record->importedRegistrationDocuments()->orderBy('id')->get()->toArray();
        $filesBefore = Storage::disk('registration_documents')->allFiles();

        $this->postJson(route('lto.imported-registration.upload', $record), [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'BLACK']),
        ])->assertUnprocessable()->assertJsonValidationErrors('official_receipt');

        $this->assertSame($documentsBefore, $record->importedRegistrationDocuments()->orderBy('id')->get()->toArray());
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());
        $this->assertSame('On Going', $record->fresh()->status);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_imported_document_precheck_validates_without_saving_or_changing_record_state(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $recordBefore = $record->fresh()->toArray();

        $this->postJson(route('lto.imported-registration.upload', $record), [
            ...$this->pair(), 'validation_only' => '1',
        ])->assertOk()->assertJson(['success' => true, 'validated' => true]);

        $this->assertSame($recordBefore, $record->fresh()->toArray());
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_imported_document_precheck_requires_confirmation_for_mismatches_without_saving(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $url = route('lto.imported-registration.upload', $record);
        $files = fn () => [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY']),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', ['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY']),
            'validation_only' => '1',
        ];

        $this->postJson($url, $files())->assertUnprocessable()
            ->assertJsonPath('mismatch_required', true)->assertJsonPath('mismatches.0.field', 'color');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());

        $this->postJson($url, [...$files(), 'mismatch_acknowledged' => '1'])
            ->assertOk()->assertJson(['success' => true, 'validated' => true]);
        $this->assertSame($this->vehicle()['address'], $record->fresh()->address);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_valid_partial_imported_replacement_is_rejected_when_the_stored_counterpart_is_stale(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id,
        ]);
        $this->postJson(route('lto.imported-registration.upload', $record), $this->pair())->assertOk();
        $documentsBefore = $record->importedRegistrationDocuments()->orderBy('id')->get()->toArray();
        $filesBefore = Storage::disk('registration_documents')->allFiles();
        $record->update(['color' => 'BLACK']);

        // The new OR matches the edited vehicle; its stored CR still has the previous color.
        $this->postJson(route('lto.imported-registration.upload', $record), [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'BLACK']),
            'validation_only' => '1',
        ])->assertUnprocessable();
        $this->assertSame($documentsBefore, $record->importedRegistrationDocuments()->orderBy('id')->get()->toArray());
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());

        $this->postJson(route('lto.imported-registration.upload', $record), [
            'official_receipt' => $this->pdf('official_receipt', ['color' => 'BLACK']),
        ])->assertUnprocessable();

        $this->assertSame($documentsBefore, $record->importedRegistrationDocuments()->orderBy('id')->get()->toArray());
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());
        $this->assertSame('BLACK', $record->fresh()->color);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_missing_imported_counterpart_reports_the_document_and_can_be_recovered_after_undo(): void
    {
        $record = LtoRecord::create([...$this->vehicle(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'created_by' => $this->staff->id, 'has_physical_plate' => true,
        ]);
        $this->postJson(route('lto.imported-registration.upload', $record), $this->pair())->assertOk();
        $receipt = $record->importedRegistrationDocuments()->where('document_type', 'official_receipt')->sole();
        $certificate = $record->importedRegistrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        Storage::disk($receipt->disk)->delete($receipt->path);
        $this->postJson(route('lto.imported-registration.undo', [$record, $certificate]))->assertOk();

        $response = $this->postJson(route('lto.imported-registration.upload', $record), [
            'certificate_of_registration' => $this->pdf('certificate_of_registration'),
        ])->assertUnprocessable()->assertJsonValidationErrors('official_receipt');
        $this->assertSame('Saved document not clear. Upload it again.', $response->json('errors.official_receipt.0'));
        $this->assertSame(1, $record->importedRegistrationDocuments()->count());
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
        $this->assertTrue($record->fresh()->has_physical_plate);

        $this->postJson(route('lto.imported-registration.undo', [$record, $receipt]))->assertOk();
        $this->postJson(route('lto.imported-registration.upload', $record), $this->pair())->assertOk();
        $this->assertSame(2, $record->importedRegistrationDocuments()->count());
        $this->assertTrue($record->fresh()->has_physical_plate);
    }

    public function test_missing_rfp_counterpart_reports_the_document_without_storing_the_new_upload(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair())->assertOk();
        $receipt = $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        Storage::disk($receipt->disk)->delete($receipt->path);
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $certificate]))->assertOk();

        $response = $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'certificate_of_registration' => $this->pdf('certificate_of_registration'),
            'has_physical_plate' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('official_receipt');
        $this->assertSame('Saved document not clear. Upload it again.', $response->json('errors.official_receipt.0'));
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame(1, $item->registrationDocuments()->count());
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public function test_last_vehicle_upload_cannot_close_request_when_an_earlier_vehicle_document_is_stale(): void
    {
        [$rfp, $first] = $this->registrationRequest();
        $secondVehicle = [...$this->vehicle(), 'cs_no' => 'VERIFY-002',
            'engine_no' => 'ENGINE-002', 'chassis_no' => 'CHASSIS-002',
            'mv_file_no' => '00234567890', 'plate_assignment' => 'NBB 2345'];
        $secondRecord = LtoRecord::create([
            ...$secondVehicle, 'status' => 'Under Registration', 'created_by' => $this->staff->id,
        ]);
        $second = $rfp->items()->create([
            'lto_record_id' => $secondRecord->id, 'unit_snapshot' => $secondVehicle,
            'item_description' => 'Second vehicle registration fees', 'amount' => 1000,
        ]);
        $this->postJson(route('rfp.registration.upload', [$rfp, $first]), $this->pair())->assertOk();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNotNull($first->fresh()->registration_verified_at);
        $filesBefore = Storage::disk('registration_documents')->allFiles();
        $first->record->update(['engine_no' => 'EDITED-ENGINE']);

        // Both second-vehicle files match; closure must also recheck the first vehicle's files.
        $this->postJson(route('rfp.registration.upload', [$rfp, $second]), [
            'official_receipt' => $this->pdf('official_receipt', $secondVehicle),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $secondVehicle),
            'has_physical_plate' => '1',
        ])->assertUnprocessable()->assertJsonMissingPath('mismatches');

        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_at);
        $this->assertNull($second->fresh()->registration_verified_at);
        $this->assertSame(0, $second->registrationDocuments()->count());
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        $this->assertSame($filesBefore, Storage::disk('registration_documents')->allFiles());
    }

    #[DataProvider('changedAcceptedPairs')]
    public function test_saved_confirmation_cannot_accept_later_vehicle_or_file_changes(bool $changeFile): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY']), 'mismatch_acknowledged' => '1',
        ])->assertOk();
        foreach ($item->registrationDocuments()->get() as $document) {
            $this->assertNotNull($document->mismatch_accepted_signature);
        }
        if ($changeFile) {
            $document = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
            Storage::disk($document->disk)->put($document->path,
                $this->contents('certificate_of_registration', ['color' => 'BLUE', 'address' => '789 CHANGED STREET, MAKATI CITY']));
        } else {
            $item->record->update(['engine_no' => 'EDITED-ENGINE']);
        }
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertUnprocessable();
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertUnprocessable();
        $this->assertNull($rfp->fresh()->finished_at);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public static function changedAcceptedPairs(): array
    {
        return ['current vehicle edited' => [false], 'saved file changed' => [true]];
    }

    public function test_staged_confirmation_cannot_accept_later_changes_to_workbook_values(): void
    {
        $token = $this->stageImport();
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '0', 'mismatch_acknowledged' => '1',
            'closed_documents' => [2 => $this->pair(['address' => '456 NEW STREET, MAKATI CITY'], withPhysicalPlate: false)],
        ])->assertOk();
        $path = 'vehicle-imports/'.$token.'.json';
        $preview = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        $preview['rows'][0]['values']['engine_no'] = 'EDITED-ENGINE';
        Storage::disk('local')->put($path, json_encode($preview, JSON_THROW_ON_ERROR));
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.import.review', ['token' => $token]))->assertSessionHasErrors();
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_legacy_override_fields_cannot_accept_mismatches_or_update_saved_values(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLACK', 'address' => '456 NEW STREET, MAKATI CITY']), 'override_fields' => ['color', 'address'],
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true);
        $this->assertSame($this->vehicle()['address'], $item->record->fresh()->address);
        $this->assertSame($this->vehicle()['address'], $item->fresh()->unit_snapshot['address']);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_legacy_pending_document_overrides_restore_workbook_values_before_import(): void
    {
        $token = $this->stageImport();
        $path = 'vehicle-imports/'.$token.'.json';
        $preview = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        $preview['registration_overrides'][2]['color'] = ['original' => 'White', 'value' => 'BLACK'];
        $preview['registration_overrides'][2]['address'] = ['original' => $this->vehicle()['address'], 'value' => '456 NEW STREET, MAKATI CITY'];
        $preview['rows'][0]['values']['color'] = 'BLACK';
        $preview['rows'][0]['values']['address'] = '456 NEW STREET, MAKATI CITY';
        Storage::disk('local')->put($path, json_encode($preview, JSON_THROW_ON_ERROR));
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1', 'import_without_documents' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $record = LtoRecord::where('cs_no', 'IMPORT-2')->sole();
        $this->assertSame('White', $record->color);
        $this->assertSame($this->vehicle()['address'], $record->address);
    }

    public function test_independent_upload_of_or_and_cr_and_confirming_physical_plate_without_cr(): void
    {
        $token = $this->stageImport();
        $corrected = ['address' => '456 NEW STREET, MAKATI CITY'];

        // 1. Confirm physical plate without uploading CR file
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '1',
        ])->assertOk()->assertJsonPath('has_physical_plate', true);

        // 2. Validate and upload OR independently
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'validation_only' => '1',
            'closed_documents' => [2 => ['official_receipt' => $this->pdf('official_receipt', $corrected)]],
        ])->assertUnprocessable()->assertJsonPath('mismatches.0.field', 'address');

        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2,
            'closed_documents' => [2 => ['official_receipt' => $this->pdf('official_receipt')]],
        ])->assertOk()->assertJsonStructure(['documents' => ['official_receipt']]);

        // 3. Validate and upload CR independently
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2,
            'closed_documents' => [2 => ['certificate_of_registration' => $this->pdf('certificate_of_registration')]],
        ])->assertOk()->assertJsonStructure(['documents' => ['certificate_of_registration']]);

        // 4. Confirm import
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'));

        $this->assertDatabaseHas('lto_records', [
            'cs_no' => 'IMPORT-2',
            'has_physical_plate' => true,
        ]);
        $record = LtoRecord::where('cs_no', 'IMPORT-2')->sole();
        $this->assertSame(2, $record->importedRegistrationDocuments()->count());
    }

    private function registrationRequest(array $overrides = [], bool $snapshotOnly = false): array
    {
        $vehicle = [...$this->vehicle(), ...$overrides];
        $record = $snapshotOnly ? null : LtoRecord::create([
            ...$vehicle, 'status' => 'Under Registration', 'created_by' => $this->staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'VERIFY-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'MG NCR 10 001 26', 'brand' => 'MG', 'from_region' => 'NCR',
            'requested_by' => $this->staff->id, 'payment_mode' => 'Check',
            'total_amount' => 1000, 'status' => 'Approved',
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => $vehicle,
            'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        return [$rfp, $item];
    }

    private function vehicle(): array
    {
        return [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'color' => 'White', 'customer' => 'ABRAM LANCE CUVINAR', 'cs_no' => 'VERIFY-001',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'mv_file_no' => '00123456789', 'plate_assignment' => 'NAA 1234',
            'address' => '123 SAMPLE STREET, MAKATI CITY', 'yana_status' => 'For Request',
        ];
    }

    private function pair(array $crOverrides = [], bool $withPhysicalPlate = true): array
    {
        return [
            'official_receipt' => $this->pdf('official_receipt'),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $crOverrides),
            ...($withPhysicalPlate ? ['has_physical_plate' => '1'] : []),
        ];
    }

    private function pdf(string $type, array $overrides = [], ?string $filename = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'registration-verification-');
        file_put_contents($path, $this->contents($type, $overrides));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
        $filename ??= 'ABRAM LANCE CUVINAR '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf';

        return new UploadedFile($path, $filename, 'application/pdf', null, true);
    }

    private function contents(string $type, array $overrides = []): string
    {
        $vehicle = [...$this->vehicle(), ...$overrides];
        $text = $type === 'official_receipt' ? "OFFICIAL RECEIPT\nRECEIVED FROM: " : "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: ";
        $text .= $vehicle['customer']."\nADDRESS: ".$vehicle['address'].
            "\nMODEL: ".$vehicle['model']."\nCOLOR: ".$vehicle['color'].
            "\nPLATE NO.: ".$vehicle['plate_assignment']."\nFILE NO.: ".$vehicle['mv_file_no'];
        if ($type !== 'official_receipt') {
            $text .= "\nENGINE NO.: ".$vehicle['engine_no']."\nCHASSIS NO.: ".$vehicle['chassis_no'];
        }

        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n%TEST-TEXT\n".$text;
    }

    private function stageImport(): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(VehicleFields::headers(), null, 'A1');
        for ($row = 2; $row <= 6; $row++) {
            $vehicle = [...$this->vehicle(), 'cs_no' => 'IMPORT-'.$row,
                'yana_status' => $row === 2 ? 'Closed' : 'For Request'];
            $sheet->fromArray(array_map(fn ($field) => $vehicle[$field] ?? null, array_keys(VehicleFields::definitions())), null, 'A'.$row);
        }
        $path = tempnam(sys_get_temp_dir(), 'verification-import-');
        try {
            (new Xlsx($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
            $this->post(route('lto.import'), ['file' => $file])->assertOk()->assertViewIs('lto.import-review');

            return session('lto_import.token');
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
