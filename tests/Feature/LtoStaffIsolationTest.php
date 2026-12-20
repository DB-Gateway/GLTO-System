<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\ManualVehicleEntry;
use App\Services\RfpRates;
use App\Services\VehicleRegistrationWorkflow;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleBranches;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LtoStaffIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('registration_documents');
    }

    public static function areas(): array
    {
        return array_combine(User::REGIONS, array_map(fn ($area) => [$area], User::REGIONS));
    }

    #[DataProvider('areas')]
    public function test_every_area_isolates_staff_work_while_supervisor_oversees_responsible_staff(string $area): void
    {
        $staff = $this->staff($area);
        $colleague = $this->staff($area);
        $supervisor = $this->staff($area, ['role' => User::ROLE_LTO_SUPERVISOR]);
        $own = $this->record($staff, $area);
        $foreign = $area === 'NCR' ? 'CEBU' : 'NCR';
        $localColleague = $this->record($colleague, $area);
        $unowned = $this->record(null, $area);
        $hidden = [
            $this->record($staff, $foreign),
            $this->record($colleague, $foreign),
            $this->record($staff, null),
            $this->record($staff, ''),
        ];
        $incoming = $this->record($staff, $foreign, [
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_to_area' => $area,
        ]);
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertEqualsCanonicalizing([$own->id], $workflow->visibleRecords($staff)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$own->id], $workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $staff)->pluck('id')->all());
        $ownRfp = $this->rfp($staff, $area, $own);
        $colleagueRfp = $this->rfp($colleague, $area, $localColleague);
        $foreignRfp = $this->rfp($staff, $foreign, $hidden[0]);

        $this->assertEqualsCanonicalizing([$ownRfp->id], $workflow->visibleRequests($staff)->pluck('id')->all());
        $this->actingAs($staff)->get(route('lto.show', $own))->assertOk();
        $this->get(route('lto.show', $localColleague))->assertNotFound();
        foreach ($hidden as $record) {
            $this->get(route('lto.show', $record))->assertNotFound();
            $this->get(route('lto.edit', $record))->assertNotFound();
            $this->put(route('lto.update', $record), [])->assertNotFound();
        }
        $this->followingRedirects()->get(route('rfp.show', $ownRfp))->assertOk();
        $this->get(route('rfp.show', $colleagueRfp))->assertForbidden();
        foreach (['rfp.show', 'rfp.export', 'rfp.print'] as $route) {
            $this->get(route($route, $foreignRfp))->assertForbidden();
        }
        $this->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 1);
        $this->get(route('lto.index'))->assertOk()->assertSee($own->cs_no)->assertDontSee($localColleague->cs_no)->assertDontSee($hidden[0]->cs_no);
        $this->get(route('rfp.timeline', ['timeline_area' => $area]))->assertOk()
            ->assertViewHas('timelineRequests', fn ($requests) => $requests->contains('id', $ownRfp->id) && ! $requests->contains('id', $colleagueRfp->id));
        $response = $this->get(route('lto.export'))->assertOk();
        $rows = $this->excelRows($response->streamedContent());
        $this->assertStringContainsString($own->cs_no, json_encode($rows));
        $this->assertStringNotContainsString($localColleague->cs_no, json_encode($rows));
        $this->assertStringNotContainsString($hidden[0]->cs_no, json_encode($rows));

        // Supervisor sees all requests and records in the area and sees who is responsible for each
        $this->assertEqualsCanonicalizing([$own->id, $localColleague->id, $unowned->id, $incoming->id], $workflow->visibleRecords($supervisor)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ownRfp->id, $colleagueRfp->id], $workflow->visibleRequests($supervisor)->pluck('id')->all());
        $this->actingAs($supervisor)->followingRedirects()->get(route('rfp.show', $ownRfp))->assertOk()
            ->assertSee('Responsible:')
            ->assertSee($staff->staffLabel());
        $this->followingRedirects()->get(route('rfp.show', $colleagueRfp))->assertOk()
            ->assertSee('Responsible:')
            ->assertSee($colleague->staffLabel());
        $this->get(route('rfp.timeline', ['timeline_area' => $area]))->assertOk()
            ->assertSee($staff->staffLabel())
            ->assertSee($colleague->staffLabel());
    }

    public static function invalidAreas(): array
    {
        return ['missing' => [null], 'empty' => [''], 'whitespace' => ['   '], 'unsupported' => ['OTHER']];
    }

    #[DataProvider('invalidAreas')]
    public function test_staff_without_a_valid_area_get_no_records_or_requests_and_cannot_save_or_import(?string $area): void
    {
        $staff = $this->staff($area);
        $record = $this->record($staff, 'NCR');
        $rfp = $this->rfp($staff, 'NCR', $record);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame(0, $workflow->visibleRecords($staff)->count());
        $this->assertSame(0, $workflow->visibleRequests($staff)->count());
        $this->actingAs($staff)->get(route('lto.show', $record))->assertNotFound();
        $this->get(route('rfp.show', $rfp))->assertForbidden();
        [$session, $payload] = $this->manualSubmission($staff, 'INVALIDAREA1');
        $this->withSession($session)->post(route('lto.store'), $payload)->assertSessionHasErrors('region');
        $this->post(route('lto.import'), ['file' => $this->workbook()])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');
        $this->assertDatabaseCount('lto_records', 1);
    }

    public function test_recognized_area_aliases_share_the_same_region(): void
    {
        $staff = $this->staff(' cam sur ');
        $colleague = $this->staff('CAMARINES SUR');
        $supervisor = $this->staff('CAMARINES SUR', ['role' => User::ROLE_LTO_SUPERVISOR]);
        $own = $this->record($staff, ' cam ');
        $local = $this->record($colleague, 'CAMARINES SUR');
        $rfp = $this->rfp($staff, ' CAM SUR ', $own);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertEqualsCanonicalizing([$own->id], $workflow->visibleRecords($staff)->pluck('id')->all());
        $this->assertSame([$rfp->id], $workflow->visibleRequests($staff)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$own->id, $local->id], $workflow->visibleRecords($supervisor)->pluck('id')->all());
    }

    public function test_dashboard_series_fallback_never_links_to_a_colleagues_payment_request(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $own = $this->record($staff, 'NCR', [
            'status' => 'Funds Requested', 'yana_status' => null, 'request_series_code' => 'LEGACY-COLLISION',
        ]);
        $foreignRfp = $this->rfp($colleague, 'NCR', $this->record($colleague, 'NCR'));
        $foreignRfp->update(['request_series_code' => $own->request_series_code]);
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertDontSee(route('rfp.show', $foreignRfp), false);
        $this->assertNull($own->latestPaymentRequest());
    }

    public function test_staff_can_create_requests_and_upload_view_and_undo_their_own_documents(): void
    {
        $verification = \Mockery::mock(\App\Services\RegistrationDocumentVerification::class);
        $verification->shouldReceive('validateFiles')->andReturn([]);
        $verification->shouldReceive('vehicleForItem')->andReturn([]);
        $verification->shouldReceive('mismatchesForFiles')->andReturn([]);
        $verification->shouldReceive('extractedVehicleAttributes')->andReturn([]);
        $this->instance(\App\Services\RegistrationDocumentVerification::class, $verification);

        $staff = $this->staff('NCR');
        $foreignStaff = $this->staff('NCR');
        $this->ensureModelFeeReference('MG', 'MG 5');
        $record = $this->record($staff, 'NCR');
        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id], 'requested_by' => $foreignStaff->id,
        ])->assertSessionHasNoErrors();
        $rfp = PaymentRequest::sole();
        $this->assertSame($staff->id, $rfp->requested_by);
        $item = $rfp->items()->sole();
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF";
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => UploadedFile::fake()->createWithContent('receipt.pdf', $pdf),
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('certificate.pdf', $pdf),
            'has_physical_plate' => 0,
            'mismatch_acknowledged' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $documents = $item->registrationDocuments()->get();
        $this->assertCount(2, $documents);
        foreach ($documents as $document) {
            foreach (['rfp.registration.preview', 'rfp.registration.download'] as $route) {
                $this->get(route($route, [$rfp, $item, $document]))->assertOk();
            }
            $this->post(route('rfp.registration.undo', [$rfp, $item, $document]))->assertSessionHasNoErrors();
        }
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame($staff->id, $record->fresh()->created_by);
    }

    public function test_duplicate_area_columns_cannot_hide_a_foreign_area_cell(): void
    {
        $staff = $this->staff('NCR');
        $headers = [...$this->yanaHeaders(), 'Description (BU) (Business Unit)'];
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            $headers,
            ['MS01', 'MS01-Vehicle', '2026-10-01', 'L300 FB EXCEED 2026', 'White', 'DOUBLEAREA1', 'ENG1', 'CHS1', 'N/A', 'CUSTOMER ONE', 'Mitsubishi Sucat', '0', 'GEELY Cainta'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'duplicate-area-');
        try {
            (new Xlsx($book))->save($path);
            $this->actingAs($staff)->post(route('lto.import'), [
                'file' => UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path)),
            ])->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), 'exactly one column'));
            $this->assertDatabaseEmpty('lto_records');
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_manual_entry_and_edits_cannot_forge_ownership_or_move_areas_through_an_assigned_branch(): void
    {
        $staff = $this->staff('NCR', ['branch' => 'GEELY Cainta']);
        $colleague = $this->staff('NCR');
        $this->actingAs($staff);
        [$session, $payload] = $this->manualSubmission($staff, 'MANUALOWN1');
        $this->withSession($session)->post(route('lto.store'), $payload + ['created_by' => $colleague->id, 'updated_by' => $colleague->id])
            ->assertSessionHasNoErrors();
        $record = LtoRecord::sole();
        $this->assertSame($staff->id, $record->created_by);
        $this->put(route('lto.update', $record), [...$this->editPayload('MANUALOWN1'), 'customer' => 'UPDATED CUSTOMER'])
            ->assertSessionHasNoErrors();
        $this->assertSame($staff->id, $record->fresh()->created_by);
        $this->assertSame($staff->id, $record->fresh()->updated_by);
        $foreignEdit = [...$this->editPayload('MANUALOWN1'), 'brand' => 'GEELY', 'branch' => 'GEELY Cainta', 'region' => 'SOUTH LUZON'];
        $this->put(route('lto.update', $record), $foreignEdit)->assertSessionHasErrors('region');
        [$foreignSession, $foreignPayload] = $this->manualSubmission($staff, 'MANUALFOREIGN1', [
            'business_unit' => 'GEELY Cainta',
            'model' => 'COOLRAY SPORT',
        ]);
        $this->withSession($foreignSession)->post(route('lto.store'), $foreignPayload)->assertSessionHasErrors('region');
        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertDatabaseCount('lto_records', 1);
    }

    #[DataProvider('areas')]
    public function test_import_area_cells_must_match_the_staff_area_even_when_the_branch_is_assigned(string $area): void
    {
        $entry = $this->branchForArea($area);
        $staff = $this->staff($area, ['branch' => 'GEELY Cainta']);
        $book = $this->workbook($area, $entry['branch'], 'VALID');
        $this->actingAs($staff)->post(route('lto.import'), ['file' => $book])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success')->assertSessionMissing('vehicle_import_errors');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame(5, app(LtoRequestWorkflow::class)->visibleRecords($staff)->where('region', $area)->count());
        $this->post(route('lto.import'), ['file' => $this->workbook('SOUTH LUZON', 'GEELY Cainta', 'WRONG')])
            ->assertRedirect(route('lto.index'));
        if ($area !== 'SOUTH LUZON') {
            $this->assertDatabaseCount('lto_records', 5);
            $this->assertSessionErrorsForImport();
        } else {
            $this->assertDatabaseCount('lto_records', 10);
        }
    }

    public function test_one_foreign_area_row_rejects_the_entire_workbook_and_keeps_existing_data(): void
    {
        $staff = $this->staff('NCR', ['branch' => 'GEELY Cainta']);
        $existing = $this->record($staff, 'NCR', [
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI SUCAT', 'model' => 'L300 FB EXCEED 2026',
            'cs_no' => 'UPLOAD1', 'color' => 'White', 'customer' => 'ORIGINAL CUSTOMER',
        ]);
        $book = $this->workbook(foreignLastRow: true);
        $this->actingAs($staff)->post(route('lto.import'), ['file' => $book])
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => count($errors['rows']) === 1
                && $errors['rows'][0]['row'] === 6
                && str_contains(implode(' ', $errors['rows'][0]['reasons']), 'assigned area: NCR'));
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertSame('ORIGINAL CUSTOMER', $existing->fresh()->customer);
    }

    public function test_manual_entry_and_edits_cannot_claim_another_accounts_cs_number_or_disclose_its_area(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('CEBU');
        $foreign = $this->record($colleague, 'CEBU', ['cs_no' => 'PRIVATECS1']);
        $own = $this->record($staff, 'NCR', [...$this->editPayload('OWNCS1')]);
        [$session, $payload] = $this->manualSubmission($staff, $foreign->cs_no);
        $this->actingAs($staff)->withSession($session)->post(route('lto.store'), $payload)
            ->assertSessionHasErrors(['cs_no' => 'This CS No. is already in use and is not available to your account.']);
        $this->put(route('lto.update', $own), $this->editPayload($foreign->cs_no))->assertSessionHasErrors('cs_no');
        $this->assertSame('OWNCS1', $own->fresh()->cs_no);
        $this->assertSame($colleague->id, $foreign->fresh()->created_by);
        $this->assertDatabaseCount('lto_records', 2);
    }

    public function test_staff_cannot_overwrite_a_colleagues_same_area_record_through_preview_or_an_unscoped_persist_query(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $foreign = $this->record($colleague, 'NCR', [
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI SUCAT', 'model' => 'L300 FB EXCEED 2026',
            'cs_no' => 'UPLOAD1', 'color' => 'White',
        ]);
        $importer = app(VehicleSpreadsheet::class);
        $preview = $importer->preview($this->workbook(), $staff);
        $this->assertCount(1, $preview['warnings']);
        $this->assertTrue($preview['warnings'][0]['owned_by_other_staff']);
        // Simulate a draft prepared before the CS number was claimed by another account.
        $unrestrictedPreview = $importer->preview($this->workbook());
        try {
            $importer->persist($unrestrictedPreview, $staff, LtoRecord::query());
            $this->fail('An unscoped caller must never allow overwriting another uploader.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.2', $exception->errors());
        }
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertSame($colleague->id, $foreign->fresh()->created_by);
    }

    public function test_confirmation_rechecks_area_assignment_and_duplicate_ownership_after_preview(): void
    {
        $staff = $this->staff('NCR');
        $response = $this->actingAs($staff)->post(route('lto.import'), ['file' => $this->workbook(), 'save_as_draft' => 1])->assertOk();
        $token = $response->viewData('token');
        $staff->update(['region' => 'SOUTH LUZON', 'branch' => 'GEELY Cainta']);
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => 1])
            ->assertSessionHasErrors('rows.2');
        $this->assertDatabaseEmpty('lto_records');
        $staff->update(['region' => 'NCR']);
        $colleague = $this->staff('NCR');
        $this->record($colleague, 'NCR', ['cs_no' => 'UPLOAD5']);
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => 1])
            ->assertSessionHasErrors('rows.6');
        $this->assertDatabaseCount('lto_records', 1);
    }

    public function test_own_imported_records_can_be_updated_without_changing_their_creator(): void
    {
        $staff = $this->staff('NCR');
        $this->actingAs($staff)->post(route('lto.import'), ['file' => $this->workbook()])->assertSessionHas('success');
        $ids = LtoRecord::orderBy('id')->pluck('id')->all();
        LtoRecord::query()->update(['customer' => 'OLD CUSTOMER']);
        $review = $this->post(route('lto.import'), ['file' => $this->workbook()])
            ->assertOk()->assertViewIs('lto.import-review')->assertSee('Existing CS No. detected');
        $this->post(route('lto.import.confirm'), ['token' => $review->viewData('token'), 'confirmed' => 1])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame($ids, LtoRecord::orderBy('id')->pluck('id')->all());
        $this->assertSame(5, LtoRecord::where('created_by', $staff->id)->where('updated_by', $staff->id)
            ->where('customer', 'IMPORTED CUSTOMER')->count());
    }

    public function test_import_persistence_never_accepts_forged_ownership_fields_from_a_reviewed_manifest(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $importer = app(VehicleSpreadsheet::class);
        $preview = $importer->preview($this->workbook(), $staff);
        foreach ($preview['rows'] as &$row) {
            $row['values']['created_by'] = $colleague->id;
            $row['values']['updated_by'] = $colleague->id;
        }
        unset($row);
        $importer->persist($preview, $staff, LtoRecord::query());
        $this->assertSame(5, app(LtoRequestWorkflow::class)->visibleRecords($staff)->count());
        $this->assertSame(0, app(LtoRequestWorkflow::class)->visibleRecords($colleague)->count());
        $importer->persist($preview, $staff, LtoRecord::query());
        $this->assertSame(5, LtoRecord::where('created_by', $staff->id)->where('updated_by', $staff->id)->count());
    }

    public function test_foreign_rfp_document_urls_and_mutations_are_denied_even_with_valid_ids(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $foreign = $this->record($colleague, 'NCR');
        $rfp = $this->rfp($colleague, 'NCR', $foreign);
        $item = $rfp->items()->sole();
        Storage::disk('registration_documents')->put('secret.pdf', '%PDF-1.4 secret');
        $document = $item->registrationDocuments()->create([
            'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'secret.pdf',
            'original_name' => 'secret.pdf', 'mime_type' => 'application/pdf', 'size' => 16, 'uploaded_by' => $colleague->id,
        ]);
        $this->actingAs($staff);
        foreach (['rfp.registration.preview', 'rfp.registration.download'] as $route) {
            $this->get(route($route, [$rfp, $item, $document]))->assertForbidden();
        }
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('cr.pdf', '%PDF-1.4 test'),
        ])->assertForbidden();
        $this->post(route('rfp.registration.undo', [$rfp, $item, $document]))->assertForbidden();
        $this->post(route('rfp.registration.verify', [$rfp, $item]))->assertForbidden();
        $this->post(route('rfp.registration.close', $rfp))->assertForbidden();
        $this->post(route('rfp.finish', $rfp), ['verified' => 1])->assertForbidden();
        $this->post(route('rfp.paid', $rfp))->assertForbidden();
        $this->assertDatabaseCount('vehicle_registration_documents', 1);
        $this->assertSame('Processing', $rfp->fresh()->status);
        Storage::disk('registration_documents')->assertExists('secret.pdf');
    }

    public static function workflowActions(): array
    {
        return array_combine(['store', 'undo', 'verify', 'close', 'finish'], array_map(fn ($action) => [$action], ['store', 'undo', 'verify', 'close', 'finish']));
    }

    #[DataProvider('workflowActions')]
    public function test_registration_service_itself_rejects_foreign_staff_work(string $action): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $rfp = $this->rfp($colleague, 'NCR', $this->record($colleague, 'NCR'));
        $item = $rfp->items()->sole();
        $workflow = app(VehicleRegistrationWorkflow::class);
        try {
            match ($action) {
                'store' => $workflow->store($rfp, $item, [], $staff),
                'undo' => $workflow->undo($rfp, $item, new VehicleRegistrationDocument, $staff),
                'verify' => $workflow->verify($rfp, $item, $staff),
                'close' => $workflow->close($rfp, $staff),
                'finish' => $workflow->finish($rfp, $staff),
            };
            $this->fail('The workflow must reject a foreign request before processing it.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('Processing', $rfp->fresh()->status);
    }

    public function test_imported_registration_documents_are_private_to_the_record_uploader(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $record = $this->record($colleague, 'NCR', [
            'status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now(), 'imported_closed_by' => $colleague->id,
        ]);
        $document = $record->importedRegistrationDocuments()->create([
            'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'secret.pdf',
            'original_name' => 'secret.pdf', 'mime_type' => 'application/pdf', 'size' => 16, 'uploaded_by' => $colleague->id,
        ]);
        $this->actingAs($staff);
        foreach (['lto.imported-registration.preview', 'lto.imported-registration.download'] as $route) {
            $this->get(route($route, [$record, $document]))->assertForbidden();
        }
        $this->post(route('lto.imported-registration.upload', $record), [])->assertForbidden();
        $this->post(route('lto.imported-registration.undo', [$record, $document]))->assertForbidden();
        $this->assertDatabaseCount('imported_registration_documents', 1);
    }

    public function test_forged_rfp_selection_cannot_include_a_colleagues_vehicle_and_pdf_import_cannot_use_another_area(): void
    {
        $staff = $this->staff('NCR');
        $colleague = $this->staff('NCR');
        $own = $this->record($staff, 'NCR');
        $foreign = $this->record($colleague, 'NCR');
        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$own->id, $foreign->id],
        ])->assertSessionHasErrors('record_ids');
        $this->get(route('lto.index', ['compose_record' => $foreign->id]))->assertNotFound();
        $this->post(route('rfp.import.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'MG', 'from_region' => 'CEBU',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('CEBU')['payee'],
            'items' => [['item_description' => 'Foreign area request', 'amount' => '800.00']],
        ])->assertSessionHasErrors('from_region');
        $this->assertDatabaseEmpty('payment_requests');
    }

    #[DataProvider('areas')]
    public function test_imported_records_per_region_are_isolated_to_uploader_while_regional_supervisor_sees_all_in_region(string $area): void
    {
        $foreignArea = $area === 'NCR' ? 'CEBU' : 'NCR';
        $entry = $this->branchForArea($area);
        $foreignEntry = $this->branchForArea($foreignArea);

        $staffA = $this->staff($area);
        $staffB = $this->staff($area);
        $supervisor = $this->staff($area, ['role' => User::ROLE_LTO_SUPERVISOR]);
        $foreignStaff = $this->staff($foreignArea);
        $foreignSupervisor = $this->staff($foreignArea, ['role' => User::ROLE_LTO_SUPERVISOR]);

        $this->actingAs($staffA)->post(route('lto.import'), ['file' => $this->workbook($area, $entry['branch'], 'STAFFA')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->actingAs($staffB)->post(route('lto.import'), ['file' => $this->workbook($area, $entry['branch'], 'STAFFB')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->actingAs($supervisor)->post(route('lto.import'), ['file' => $this->workbook($area, $entry['branch'], 'SUP')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');
        $this->actingAs($foreignStaff)->post(route('lto.import'), ['file' => $this->workbook($foreignArea, $foreignEntry['branch'], 'FOREIGN')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('success');

        // Supervisor also cannot import records belonging to another region.
        $this->actingAs($supervisor)->post(route('lto.import'), ['file' => $this->workbook($foreignArea, $foreignEntry['branch'], 'ILLEGAL')])
            ->assertRedirect(route('lto.index'))->assertSessionHas('vehicle_import_errors');

        $this->assertDatabaseCount('lto_records', 20);
        $workflow = app(LtoRequestWorkflow::class);

        $staffAIds = LtoRecord::where('created_by', $staffA->id)->pluck('id')->all();
        $staffBIds = LtoRecord::where('created_by', $staffB->id)->pluck('id')->all();
        $supIds = LtoRecord::where('created_by', $supervisor->id)->pluck('id')->all();
        $foreignIds = LtoRecord::where('created_by', $foreignStaff->id)->pluck('id')->all();

        // Each staff member sees ONLY their own 5 imported records in their region.
        $this->assertEqualsCanonicalizing($staffAIds, $workflow->visibleRecords($staffA)->pluck('id')->all());
        $this->assertEqualsCanonicalizing($staffBIds, $workflow->visibleRecords($staffB)->pluck('id')->all());
        $this->assertEqualsCanonicalizing($foreignIds, $workflow->visibleRecords($foreignStaff)->pluck('id')->all());

        // Regional supervisor sees all 15 records in their region (Staff A + Staff B + Supervisor), never foreign region.
        $this->assertEqualsCanonicalizing([...$staffAIds, ...$staffBIds, ...$supIds], $workflow->visibleRecords($supervisor)->pluck('id')->all());
        $this->assertEqualsCanonicalizing($foreignIds, $workflow->visibleRecords($foreignSupervisor)->pluck('id')->all());

        // Verify live search, table, show, and export enforce the same isolation for Staff A vs Supervisor.
        $staffARecord = LtoRecord::findOrFail($staffAIds[0]);
        $staffBRecord = LtoRecord::findOrFail($staffBIds[0]);
        $supRecord = LtoRecord::findOrFail($supIds[0]);
        $foreignRecord = LtoRecord::findOrFail($foreignIds[0]);

        $this->actingAs($staffA)->get(route('lto.show', $staffARecord))->assertOk();
        $this->get(route('lto.show', $staffBRecord))->assertNotFound();
        $this->get(route('lto.show', $supRecord))->assertNotFound();
        $this->get(route('lto.show', $foreignRecord))->assertNotFound();
        $this->getJson(route('lto.search', ['search' => $staffBRecord->cs_no]))
            ->assertOk()->assertJsonCount(0, 'vehicles');
        $this->getJson(route('lto.search', ['search' => $foreignRecord->cs_no]))
            ->assertOk()->assertJsonCount(0, 'vehicles');
        $this->getJson(route('lto.search', ['search' => $staffARecord->cs_no]))
            ->assertOk()->assertJsonCount(1, 'vehicles');

        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 15);
        $this->get(route('lto.show', $staffARecord))->assertOk();
        $this->get(route('lto.show', $staffBRecord))->assertOk();
        $this->get(route('lto.show', $supRecord))->assertOk();
        $this->get(route('lto.show', $foreignRecord))->assertNotFound();
        $this->getJson(route('lto.search', ['search' => $foreignRecord->cs_no]))
            ->assertOk()->assertJsonCount(0, 'vehicles');
    }

    public function test_grouped_rfp_mixing_two_staff_records_never_leaks_colleague_vehicle_to_either_staff(): void
    {
        $staffA = $this->staff('NCR');
        $staffB = $this->staff('NCR');
        $supervisor = $this->staff('NCR', ['role' => User::ROLE_LTO_SUPERVISOR]);
        $foreignSupervisor = $this->staff('CEBU', ['role' => User::ROLE_LTO_SUPERVISOR]);

        $recordA = $this->record($staffA, 'NCR', ['cs_no' => 'GROUPEDA1', 'customer' => 'CUSTOMER ALPHA']);
        $recordB = $this->record($staffB, 'NCR', ['cs_no' => 'GROUPEDB1', 'customer' => 'CUSTOMER BRAVO']);

        $mixedRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-MIXED-001',
            'request_series_code' => 'MG NCR 11 901 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'MG',
            'from_region' => 'NCR',
            'requested_by' => $supervisor->id,
            'total_amount' => 1600,
            'status' => 'Processing',
        ]);
        $itemA = $mixedRfp->items()->create([
            'lto_record_id' => $recordA->id, 'item_description' => 'Registration', 'amount' => 800,
            'unit_snapshot' => ['cs_no' => $recordA->cs_no, 'customer' => $recordA->customer],
        ]);
        $itemB = $mixedRfp->items()->create([
            'lto_record_id' => $recordB->id, 'item_description' => 'Registration', 'amount' => 800,
            'unit_snapshot' => ['cs_no' => $recordB->cs_no, 'customer' => $recordB->customer],
        ]);

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertFalse($workflow->visibleRequests($staffA)->whereKey($mixedRfp->id)->exists());
        $this->assertFalse($workflow->visibleRequests($staffB)->whereKey($mixedRfp->id)->exists());
        $this->assertTrue($workflow->visibleRequests($supervisor)->whereKey($mixedRfp->id)->exists());
        $this->assertFalse($workflow->visibleRequests($foreignSupervisor)->whereKey($mixedRfp->id)->exists());

        foreach ([$staffA, $staffB, $foreignSupervisor] as $restrictedUser) {
            $this->actingAs($restrictedUser);
            foreach (['rfp.show', 'rfp.print', 'rfp.export'] as $route) {
                $this->get(route($route, $mixedRfp))->assertForbidden();
            }
            $this->post(route('rfp.registration.upload', [$mixedRfp, $itemB]), [])->assertForbidden();
        }

        // Staff A still sees their own vehicle page without exposing Staff B's vehicle details.
        $this->actingAs($staffA)->get(route('lto.show', $recordA))->assertOk()
            ->assertSee($recordA->cs_no)
            ->assertDontSee($recordB->cs_no)
            ->assertDontSee($recordB->customer);

        // NCR Supervisor sees the complete grouped RFP.
        $this->actingAs($supervisor)->followingRedirects()->get(route('rfp.show', $mixedRfp))->assertOk()
            ->assertSee($recordA->cs_no)
            ->assertSee($recordB->cs_no);
        $this->get(route('rfp.print', $mixedRfp))->assertOk();
        $this->get(route('rfp.export', $mixedRfp))->assertOk();
    }

    public function test_transmittal_preview_and_create_never_leak_colleague_or_foreign_region_record_details(): void
    {
        $staffA = $this->staff('NCR');
        $staffB = $this->staff('NCR');
        $cebuStaff = $this->staff('CEBU');

        $transmittalB = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH, 'status' => 'Pending',
            'prepared_by' => $staffB->id, 'prepared_by_name' => $staffB->name,
            'records_count' => 1, 'vehicles' => [],
        ]);
        $recordB = $this->record($staffB, 'NCR', [
            'cs_no' => 'SECRETCSNCR9', 'customer' => 'SECRET NCR OWNER',
            'status' => 'Registered', 'customer_transmittal_id' => $transmittalB->id,
        ]);

        $transmittalC = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH, 'status' => 'Pending',
            'prepared_by' => $cebuStaff->id, 'prepared_by_name' => $cebuStaff->name,
            'records_count' => 1, 'vehicles' => [],
        ]);
        $recordC = $this->record($cebuStaff, 'CEBU', [
            'cs_no' => 'SECRETCSCEBU9', 'customer' => 'SECRET CEBU OWNER',
            'status' => 'Registered', 'customer_transmittal_id' => $transmittalC->id,
        ]);

        foreach ([$recordB, $recordC] as $hiddenRecord) {
            $previewResponse = $this->actingAs($staffA)
                ->get(route('customer-transmittals.create', ['record_ids' => [$hiddenRecord->id]]))
                ->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
                ->assertSessionHas('error');
            $previewError = (string) session('error');
            $this->assertStringNotContainsString($hiddenRecord->cs_no, $previewError);
            $this->assertStringNotContainsString($hiddenRecord->customerTransmittal->reference(), $previewError);

            $storeResponse = $this->actingAs($staffA)
                ->post(route('customer-transmittals.store'), ['record_ids' => [$hiddenRecord->id]])
                ->assertSessionHasErrors('record_ids');
            $storeError = implode(' ', $storeResponse->getSession()->get('errors')->all());
            $this->assertStringNotContainsString($hiddenRecord->cs_no, $storeError);
            $this->assertStringNotContainsString($hiddenRecord->customerTransmittal->reference(), $storeError);
        }
    }

    public function test_cross_region_duplicate_import_redacts_foreign_region_details_and_blocks_supervisor_overwrite(): void
    {
        $cebuStaff = $this->staff('CEBU', ['name' => 'Cebu Hidden Staff']);
        $ncrStaff = $this->staff('NCR');
        $ncrSupervisor = $this->staff('NCR', ['role' => User::ROLE_LTO_SUPERVISOR]);

        $cebuRecord = $this->record($cebuStaff, 'CEBU', [
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI TALISAY CEBU', 'model' => 'L300 FB EXCEED 2026',
            'cs_no' => 'CROSSDUP1', 'engine_no' => 'SECRETCEBUENG', 'chassis_no' => 'SECRETCEBUCHS',
            'customer' => 'SECRET CEBU CUSTOMER',
        ]);

        foreach ([$ncrStaff, $ncrSupervisor] as $ncrUser) {
            $book = $this->workbook('NCR', 'Mitsubishi Sucat', 'CROSSDUP');
            $importer = app(VehicleSpreadsheet::class);
            $preview = $importer->preview($book, $ncrUser);

            $this->assertCount(1, $preview['warnings']);
            $this->assertTrue($preview['warnings'][0]['restricted_region'] ?? false);
            $this->assertNull($preview['warnings'][0]['existing_record']);

            $response = $this->actingAs($ncrUser)->post(route('lto.import'), ['file' => $book, 'save_as_draft' => 1])
                ->assertOk()->assertViewIs('lto.import-review')
                ->assertSee('Restricted (other region)')
                ->assertDontSee('SECRET CEBU CUSTOMER')
                ->assertDontSee('SECRETCEBUENG')
                ->assertDontSee('SECRETCEBUCHS')
                ->assertDontSee('Cebu Hidden Staff')
                ->assertDontSee('MITSUBISHI TALISAY CEBU');

            // Even with an unscoped query passed to persist(), neither NCR Staff nor NCR Supervisor can overwrite CEBU's record.
            $unrestrictedPreview = $importer->preview($book);
            try {
                $importer->persist($unrestrictedPreview, $ncrUser, LtoRecord::query());
                $this->fail('Cross-region overwrite must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('rows.2', $exception->errors());
            }
        }

        // Manual entry by NCR Supervisor also must not disclose CEBU area.
        [$session, $payload] = $this->manualSubmission($ncrSupervisor, $cebuRecord->cs_no);
        $this->actingAs($ncrSupervisor)->withSession($session)->post(route('lto.store'), $payload)
            ->assertSessionHasErrors(['cs_no' => 'This CS No. is already in use and is not available to your account.']);

        $this->assertSame('CEBU', $cebuRecord->fresh()->region);
        $this->assertSame('SECRET CEBU CUSTOMER', $cebuRecord->fresh()->customer);
        $this->assertDatabaseCount('lto_records', 1);
    }

    public function test_staff_ignores_processor_filter_and_services_block_foreign_supervisors_and_staff(): void
    {
        $staffA = $this->staff('NCR');
        $staffB = $this->staff('NCR');
        $ncrSupervisor = $this->staff('NCR', ['role' => User::ROLE_LTO_SUPERVISOR]);
        $cebuStaff = $this->staff('CEBU');

        $own = $this->record($staffA, 'NCR', ['cs_no' => 'FILTEROWN1']);
        $colleague = $this->record($staffB, 'NCR', ['cs_no' => 'FILTERCOL1']);
        $cebuImported = $this->record($cebuStaff, 'CEBU', [
            'cs_no' => 'CEBUIMP1', 'status' => 'Closed', 'yana_status' => 'Registered',
            'imported_closed_at' => now(), 'imported_closed_by' => $cebuStaff->id,
        ]);
        $colleagueRfp = $this->rfp($staffB, 'NCR', $colleague);
        $colleagueItem = $colleagueRfp->items()->sole();
        $cebuRfp = $this->rfp($cebuStaff, 'CEBU', $cebuImported);
        $cebuItem = $cebuRfp->items()->sole();

        // Passing ?processor=unassigned or ?processor={colleagueId} as LTO Staff must be ignored.
        $this->actingAs($staffA)->get(route('lto.index', ['processor' => 'unassigned']))
            ->assertOk()->assertSee($own->cs_no)->assertDontSee($colleague->cs_no)->assertDontSee('Processor: Unassigned');
        $this->get(route('lto.index', ['processor' => $staffB->id]))
            ->assertOk()->assertSee($own->cs_no)->assertDontSee($colleague->cs_no);

        // ImportedRegistrationWorkflow service rejects an NCR Supervisor acting on a CEBU record.
        $importedWorkflow = app(ImportedRegistrationWorkflow::class);
        $newFiles = [];
        foreach (['attach', 'check'] as $op) {
            try {
                if ($op === 'attach') {
                    $importedWorkflow->attach($cebuImported, [], $ncrSupervisor, $newFiles);
                } else {
                    $importedWorkflow->checkDocuments($cebuImported, [], $ncrSupervisor);
                }
                $this->fail('ImportedRegistrationWorkflow must block foreign supervisor.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        // VehicleRegistrationWorkflow::updateOriginalCr rejects foreign staff and foreign supervisors.
        $regWorkflow = app(VehicleRegistrationWorkflow::class);
        foreach ([[$colleagueRfp, $colleagueItem, $staffA], [$cebuRfp, $cebuItem, $ncrSupervisor]] as [$rfp, $item, $actor]) {
            try {
                $regWorkflow->updateOriginalCr($rfp, $item, $actor, true);
                $this->fail('updateOriginalCr must reject unauthorized staff/supervisor.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    private function staff(?string $area, array $overrides = []): User
    {
        return User::factory()->create(array_replace([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => $area, 'branch' => 'Shared Branch',
        ], $overrides));
    }

    private function record(?User $owner, ?string $area, array $overrides = []): LtoRecord
    {
        // Set the area after creation so model defaults cannot fill an intentionally missing area.
        $record = LtoRecord::create(array_replace([
            'brand' => 'MG', 'branch' => 'Shared Branch', 'region' => $area, 'model' => 'MG 5',
            'customer' => 'CUSTOMER '.strtoupper(Str::random(6)), 'cs_no' => 'CS'.strtoupper(Str::random(8)),
            'created_by' => $owner?->id, 'status' => 'Encoded', 'yana_status' => 'For Request',
        ], $overrides));
        $record->update(['region' => $area]);

        return $record;
    }

    private function rfp(?User $owner, string $area, LtoRecord $record): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_series_code' => 'SERIES-'.Str::uuid(),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'MG', 'from_region' => $area,
            'requested_by' => $owner?->id, 'total_amount' => 800, 'status' => 'Processing',
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 800]);

        return $rfp;
    }

    private function branchForArea(string $area): array
    {
        $entry = collect(VehicleBranches::dealerEntries())
            ->first(fn ($item) => $item['region'] === $area && $item['brand'] !== 'FUSO');
        $this->assertNotNull($entry, "No dealer branch found for region {$area}.");

        return $entry;
    }

    private function yanaHeaders(): array
    {
        return array_values(array_map(fn (array $definition) => $definition['label'], VehicleFields::yanaDefinitions()));
    }

    private function ensureModelFeeReference(string $brand, string $model): void
    {
        ModelFeeReference::firstOrCreate(
            ['brand' => strtoupper($brand), 'model' => $model],
            ['lto_fee' => 1000, 'service_fee' => 200, 'pnp_fee' => 0, 'misc_fee' => 0]
        );
    }

    private function editPayload(string $csNo): array
    {
        return [
            'brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Sucat', 'region' => 'NCR',
            'model' => 'L300 FB EXCEED 2026', 'customer' => 'MANUAL CUSTOMER',
            'cs_no' => $csNo, 'yana_status' => 'For Request',
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function manualSubmission(User $user, string $csNo, array $overrides = []): array
    {
        $token = (string) Str::uuid();
        $orPath = "manual-drafts/{$user->id}/{$token}-official_receipt.pdf";
        $crPath = "manual-drafts/{$user->id}/{$token}-certificate_of_registration.pdf";
        Storage::disk('registration_documents')->put($orPath, '%PDF-1.4 OR');
        Storage::disk('registration_documents')->put($crPath, '%PDF-1.4 CR');

        $session = [
            ManualVehicleEntry::SESSION_KEY => [
                'token' => $token,
                'pair_verified' => true,
                'uploaded_by' => $user->id,
                'expires_at' => now()->addHours(2)->timestamp,
                'documents' => [
                    'official_receipt' => [
                        'disk' => 'registration_documents', 'path' => $orPath,
                        'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 11, 'uploaded_by' => $user->id,
                    ],
                    'certificate_of_registration' => [
                        'disk' => 'registration_documents', 'path' => $crPath,
                        'original_name' => 'cr.pdf', 'mime_type' => 'application/pdf', 'size' => 11, 'uploaded_by' => $user->id,
                    ],
                ],
            ],
        ];

        $payload = array_replace([
            'document_token' => $token,
            'entry_reviewed' => 1,
            'bu' => 'MS01',
            'site' => 'MS01-Vehicle',
            'release_date' => '2026-10-01',
            'model' => 'L300 FB EXCEED 2026',
            'color' => 'White',
            'cs_no' => $csNo,
            'engine_no' => 'ENG'.$csNo,
            'chassis_no' => 'CHS'.$csNo,
            'financing_company' => 'N/A',
            'customer' => 'MANUAL CUSTOMER',
            'business_unit' => 'Mitsubishi Sucat',
            'outstanding_balance' => '0.00',
            'transmittal_type' => 'Cash',
            'yana_status' => 'For Request',
        ], $overrides);

        return [$session, $payload];
    }

    private function workbook(string $area = 'NCR', ?string $branch = null, string $prefix = 'UPLOAD', bool $foreignLastRow = false): UploadedFile
    {
        $entry = $branch !== null
            ? collect(VehicleBranches::dealerEntries())->first(fn ($item) => strcasecmp($item['branch'], $branch) === 0)
            : $this->branchForArea($area);
        $entry ??= $this->branchForArea($area);
        $model = 'L300 FB EXCEED 2026';
        $this->ensureModelFeeReference($entry['brand'], $model);
        if ($foreignLastRow) {
            $this->ensureModelFeeReference('GEELY', $model);
        }

        $book = new Spreadsheet;
        $rows = [$this->yanaHeaders()];
        foreach (range(1, 5) as $index) {
            $rowBranch = $foreignLastRow && $index === 5 ? 'GEELY Cainta' : $entry['branch'];
            $rows[] = [
                'BU01', 'BU01-Vehicle', '2026-10-01', $model, 'White',
                $prefix.$index, 'ENGINE'.$index, 'CHASSIS'.$index,
                'N/A', 'IMPORTED CUSTOMER', $rowBranch, '0',
            ];
        }
        $book->getActiveSheet()->setTitle('YANA Report')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'staff-isolation-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function excelRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'staff-export-');
        try {
            file_put_contents($path, $content);
            $book = IOFactory::load($path);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }

    private function assertSessionErrorsForImport(): void
    {
        $this->assertNotEmpty(session('vehicle_import_errors.rows'));
    }
}
