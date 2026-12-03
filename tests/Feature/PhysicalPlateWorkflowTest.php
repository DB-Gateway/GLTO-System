<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RegistrationDocumentText;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhysicalPlateWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('registration_documents');
        $this->staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF,
            'status' => 'active', 'region' => 'NCR', 'brand' => 'MG', 'branch' => 'MG OTIS']);
        $this->actingAs($this->staff);
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->andReturnUsing(
            fn ($path) => explode("\n%TEXT\n", file_get_contents($path), 2)[1] ?? ''
        );
        \App\Models\ModelFeeReference::create(['brand' => 'MG', 'model' => 'MG 5', 'region' => 'NCR', 'lto_fee' => 1000]);
    }

    #[DataProvider('rolesAndAnswers')]
    public function test_cr_upload_saves_explicit_yes_and_no_for_staff_and_supervisors(string $role, string $answer): void
    {
        $this->staff->update(['role' => $role]);
        [$rfp, $item] = $this->rfp();
        $item->record->update(['has_physical_plate' => $answer === '0']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => $answer,
        ])->assertOk();
        $this->assertSame($answer === '1', $item->record->fresh()->has_physical_plate);
        $this->assertSame($answer === '1', $item->fresh()->has_physical_plate);
        $this->assertSame($answer === '1' ? 'Registered' : 'Processing', $rfp->fresh()->status);
        $this->assertSame($answer === '1' ? 'REGISTERED' : 'Partially Registered', $rfp->fresh()->displayStatus());
    }

    public static function rolesAndAnswers(): array
    {
        return [[User::ROLE_LTO_STAFF, '0'], [User::ROLE_LTO_STAFF, '1'],
            [User::ROLE_LTO_SUPERVISOR, '0'], [User::ROLE_LTO_SUPERVISOR, '1']];
    }

    #[DataProvider('missingOrInvalidAnswers')]
    public function test_cr_with_an_invalid_answer_rejects_all_files_and_preserves_plate_status(mixed $answer): void
    {
        [$rfp, $item] = $this->rfp();
        $item->record->update(['has_physical_plate' => true]);
        $payload = ['certificate_of_registration' => $this->document(), 'official_receipt' => $this->document(false)];
        if ($answer !== null) {
            $payload['has_physical_plate'] = $answer;
        }
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('has_physical_plate');
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertNull($item->fresh()->has_physical_plate);
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    public static function missingOrInvalidAnswers(): array
    {
        return [['yes'], ['2'], [[]]];
    }

    public function test_cr_upload_without_a_plate_answer_is_partially_completed_and_can_be_transmitted(): void
    {
        [$rfp, $item] = $this->rfp();
        $item->record->update(['transmittal_type' => 'Cash']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(),
        ])->assertOk();

        $record = $item->record->fresh();
        $this->assertFalse($record->has_physical_plate);
        $this->assertFalse($item->fresh()->has_physical_plate);
        $this->assertSame('Partially Registered', $rfp->fresh()->displayStatus());

        $workflow = app(\App\Services\CustomerTransmittalWorkflow::class);
        $this->assertTrue($workflow->eligible($record, $this->staff));
        $form = $workflow->create($this->staff, [$record->id]);
        $workflow->upload($form, $this->staff, UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned transmittal"));

        $this->assertFalse($form->fresh()->vehicles[0]['has_physical_plate']);
        $this->assertTrue($form->fresh()->isTransmitted());
        $this->assertSame('Pending Transmittal', $record->fresh()->customerTransmittalStatus());
    }

    public function test_or_only_replacement_does_not_reconfirm_physical_plate_availability(): void
    {
        [$rfp, $item] = $this->rfp();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => '1',
        ])->assertOk();
        $receipt = $item->registrationDocuments()->where('document_type', 'official_receipt')->sole();
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $receipt]))->assertOk();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false), 'has_physical_plate' => '1',
        ])->assertOk();
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertFalse($item->fresh()->has_physical_plate);
        $this->assertSame('Processing', $rfp->fresh()->status);

        $this->patchJson(route('lto.physical-plate.update', $item->record), [
            'has_physical_plate' => '1', 'physical_plate_confirmed' => '1',
        ])->assertOk();
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertSame('Registered', $rfp->fresh()->status);
    }

    public function test_snapshot_only_cr_upload_retains_answer_without_a_linked_record(): void
    {
        [$rfp, $item] = $this->rfp(snapshotOnly: true);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => '1',
        ])->assertOk();
        $this->assertTrue($item->fresh()->has_physical_plate);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_mismatched_cr_does_not_change_the_physical_plate_answer(): void
    {
        [$rfp, $item] = $this->rfp();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(engine: 'WRONG'), 'has_physical_plate' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('certificate_of_registration');
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertNull($item->fresh()->has_physical_plate);
    }

    #[DataProvider('plateAnswers')]
    public function test_imported_cr_replacement_uses_saved_availability_without_asking_again(string $answer): void
    {
        $savedAvailability = $answer === '1';
        $record = LtoRecord::create([...$this->vehicle(), 'status' => 'Closed', 'yana_status' => 'Closed',
            'imported_closed_at' => now(), 'created_by' => $this->staff->id, 'has_physical_plate' => ! $savedAvailability]);
        $this->postJson(route('lto.imported-registration.upload', $record), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(),
        ])->assertOk();
        $this->assertSame(! $savedAvailability, $record->fresh()->has_physical_plate);
        $this->put(route('lto.update', $record), [...$this->vehicle(), 'yana_status' => 'Closed',
            'has_physical_plate' => $answer, 'physical_plate_confirmed' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $document = $record->importedRegistrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->postJson(route('lto.imported-registration.undo', [$record, $document]))->assertOk();
        $this->assertSame($savedAvailability, $record->fresh()->has_physical_plate);
        $this->get(route('lto.edit', $record))->assertOk()
            ->assertSee('data-physical-plate-editor', false)
            ->assertSee('Choose both OR and CR to check that they match each other and the vehicle details.')
            ->assertDontSee('Does this vehicle have a physical plate yet?')
            ->assertDontSee('data-physical-plate-select', false);
        $this->postJson(route('lto.imported-registration.upload', $record), [
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => $savedAvailability ? '0' : '1',
        ])->assertOk();
        $this->assertSame($savedAvailability, $record->fresh()->has_physical_plate);
        $this->assertSame(2, $record->importedRegistrationDocuments()->count());
    }

    public static function plateAnswers(): array
    {
        return [['0'], ['1']];
    }

    public function test_edit_page_saves_confirmed_states_only_for_authorized_visible_records(): void
    {
        [$rfp, $item] = $this->rfp();
        $record = $item->record;
        foreach (['1' => true, '0' => false] as $answer => $expected) {
            $this->put(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => $answer, 'physical_plate_confirmed' => '1'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($expected, $record->fresh()->has_physical_plate);
        }
        $otherStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'CEBU']);
        $this->actingAs($otherStaff)->putJson(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => 1, 'physical_plate_confirmed' => '1'])
            ->assertNotFound();
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($supervisor)->put(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => 1, 'physical_plate_confirmed' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->has_physical_plate);
        $this->assertSame($supervisor->id, $record->fresh()->updated_by);
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    #[DataProvider('forbiddenRoles')]
    public function test_other_roles_cannot_change_plate_status(string $role): void
    {
        [, $item] = $this->rfp();
        $viewer = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($viewer)->putJson(route('lto.update', $item->record), [...$this->vehicle(), 'has_physical_plate' => 1, 'physical_plate_confirmed' => '1'])
            ->assertForbidden();
        $this->assertFalse($item->record->fresh()->has_physical_plate);
    }

    public static function forbiddenRoles(): array
    {
        return [[User::ROLE_DEALERS], [User::ROLE_IT_ADMIN], [User::ROLE_LTO_ADMIN], [User::ROLE_GM]];
    }

    public function test_supervisor_cannot_set_physical_plate_via_an_out_of_area_rfp_upload(): void
    {
        $this->staff->update(['role' => User::ROLE_LTO_SUPERVISOR]);
        [$rfp, $item] = $this->rfp();
        $rfp->update(['from_region' => 'SOUTH LUZON']);
        $item->record->update(['region' => 'SOUTH LUZON']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => '1',
        ])->assertForbidden();
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertNull($item->fresh()->has_physical_plate);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_edit_requires_explicit_boolean_and_undoing_cr_resets_physical_plate_availability(): void
    {
        [$rfp, $item] = $this->rfp();
        $this->putJson(route('lto.update', $item->record), [...$this->vehicle(), 'has_physical_plate' => 'yes', 'physical_plate_confirmed' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('has_physical_plate');
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->document(false),
            'certificate_of_registration' => $this->document(), 'has_physical_plate' => '1',
        ])->assertOk();
        $document = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $document]))->assertOk();
        $this->assertFalse($item->record->fresh()->has_physical_plate);
        $this->assertFalse($item->fresh()->has_physical_plate);
        $this->assertSame(['official_receipt'], $item->registrationDocuments()->pluck('document_type')->all());
    }

    #[DataProvider('plateAnswers')]
    public function test_changing_physical_plate_in_edit_requires_confirmation_in_both_directions(string $answer): void
    {
        [, $item] = $this->rfp();
        $record = $item->record;
        $previous = $answer !== '1';
        $record->update(['has_physical_plate' => $previous]);
        $this->putJson(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => $answer, 'physical_plate_confirmed' => '0'])
            ->assertUnprocessable()->assertJsonValidationErrors('physical_plate_confirmed');
        $this->assertSame($previous, $record->fresh()->has_physical_plate);
        $this->put(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => $answer, 'physical_plate_confirmed' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($answer === '1', $record->fresh()->has_physical_plate);
    }

    public function test_edit_page_has_the_plate_field_and_unchanged_value_needs_no_confirmation(): void
    {
        [, $item] = $this->rfp();
        $record = $item->record;
        $record->update(['status' => 'Closed']);
        $this->get(route('lto.edit', $record))->assertOk()
            ->assertSee('data-physical-plate-editor', false)
            ->assertSee('name="physical_plate_confirmed" value="0"', false)
            ->assertSee('data-physical-plate-checkbox', false)
            ->assertSee('No - No physical plate yet')
            ->assertSee('lto-physical-plate-edit.js');
        $this->put(route('lto.update', $record), [...$this->vehicle(), 'has_physical_plate' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->has_physical_plate);
        $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('physical_plate_confirmed');
        $this->assertFalse($record->fresh()->has_physical_plate);
    }

    private function rfp(bool $snapshotOnly = false): array
    {
        $record = $snapshotOnly ? null : LtoRecord::create([...$this->vehicle(),
            'status' => 'Under Registration', 'created_by' => $this->staff->id]);
        $rfp = PaymentRequest::create(['rfp_number' => 'PLATE-'.Str::uuid(),
            'request_type' => 'LTO Registration Fees', 'requested_by' => $this->staff->id,
            'brand' => 'MG', 'from_region' => 'NCR', 'status' => 'Approved', 'total_amount' => 1000]);
        $item = $rfp->items()->create(['lto_record_id' => $record?->id, 'unit_snapshot' => $this->vehicle(),
            'item_description' => 'Registration fees', 'amount' => 1000]);

        return [$rfp, $item];
    }

    private function vehicle(): array
    {
        return ['brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'color' => 'White', 'customer' => 'JUAN DELA CRUZ', 'cs_no' => 'PLATE-001',
            'engine_no' => 'ENGINE001', 'chassis_no' => 'CHASSIS001', 'mv_file_no' => '000123456',
            'plate_assignment' => 'ABC 1234', 'address' => '22 SAMPLE ST, MAKATI CITY', 'yana_status' => 'For Request'];
    }

    private function document(bool $cr = true, string $engine = 'ENGINE001'): UploadedFile
    {
        $vehicle = $this->vehicle();
        $text = ($cr ? "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: " : "OFFICIAL RECEIPT\nRECEIVED FROM: ").$vehicle['customer'];
        $text .= "\nADDRESS: ".$vehicle['address']."\nPLATE NO.: ".$vehicle['plate_assignment']."\nFILE NO.: ".$vehicle['mv_file_no'];
        if ($cr) {
            $text .= "\nENGINE NO.: ".$engine."\nCHASSIS NO.: ".$vehicle['chassis_no'];
        }
        $path = tempnam(sys_get_temp_dir(), 'physical-plate-');
        file_put_contents($path, "%PDF-1.4\n%%EOF\n%TEXT\n".$text);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $vehicle['customer'].($cr ? ' CR' : ' OR').'.pdf', 'application/pdf', null, true);
    }
}
