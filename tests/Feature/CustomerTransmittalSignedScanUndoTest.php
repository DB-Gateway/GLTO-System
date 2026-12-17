<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\CustomerTransmittalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerTransmittalSignedScanUndoTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($this->disk);
    }

    public function test_lto_users_can_undo_signed_scans_from_dealer_and_cnc_modals_and_log_activity(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
            'name' => 'LTO Supervisor - NCR',
        ]);

        $record = $this->makeReadyVehicle($supervisor, 'LC824', outstandingBalance: 2342342.00);
        $workflow = app(CustomerTransmittalWorkflow::class);

        $dealerForm = $workflow->create($supervisor, [$record->id], CustomerTransmittal::TYPE_CASH, null, $supervisor->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => false,
        ]);
        $cncForm = $workflow->create($supervisor, [$record->id], CustomerTransmittal::TYPE_ORIGINAL_CR, null, $supervisor->name, [
            'destination' => 'cnc',
            'original_cr' => true,
            'physical_plate' => false,
        ]);

        foreach ([$dealerForm, $cncForm] as $form) {
            $this->actingAs($supervisor)
                ->post(route('customer-transmittals.upload', $form), [
                    'return_record_id' => $record->id,
                    'from' => 'transmittals',
                    'document' => UploadedFile::fake()->createWithContent('signed-'.$form->id.'.pdf', '%PDF-1.4 signed '.$form->id),
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $form->refresh();
            $this->assertSame(CustomerTransmittal::STATUS_TRANSMITTED, $form->status);
            $uploadedPath = $form->path;
            $this->assertNotNull($uploadedPath);
            Storage::disk($this->disk)->assertExists($uploadedPath);

            $this->actingAs($supervisor)
                ->post(route('customer-transmittals.undo', $form), [
                    'return_record_id' => $record->id,
                    'from' => 'transmittals',
                ])
                ->assertRedirect(route('lto.show', [
                    'record' => $record,
                    'section' => 'transmittal',
                    'transmittal_id' => $form->id,
                    'from' => 'transmittals',
                ]).'#section-transmittal')
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');

            $form->refresh();
            $this->assertSame(CustomerTransmittal::STATUS_PENDING, $form->status);
            $this->assertNull($form->disk);
            $this->assertNull($form->path);
            $this->assertNull($form->original_name);
            $this->assertNull($form->transmitted_at);
            Storage::disk($this->disk)->assertMissing($uploadedPath);

            $log = UserActivityLog::query()
                ->where('action', 'transmittal.signed_scan.undone')
                ->where('subject_id', $form->id)
                ->latest('id')
                ->first();
            $this->assertNotNull($log);
            $this->assertSame(CustomerTransmittal::STATUS_PENDING, $log->after_state['status'] ?? null);
        }
    }

    public function test_it_admin_can_undo_transmittal_signed_scan_and_restore_from_activity_log(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $itAdmin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'status' => 'active',
            'region' => 'NCR',
            'password' => bcrypt('secret123'),
        ]);

        $record = $this->makeReadyVehicle($staff, 'ADMUNDO1', outstandingBalance: 0.00);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_CASH, null, $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => true,
        ]);

        $this->actingAs($staff)
            ->post(route('customer-transmittals.upload', $form), [
                'document' => UploadedFile::fake()->createWithContent('admin-undo.pdf', '%PDF-1.4 signed'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $form->refresh();
        $this->assertSame(CustomerTransmittal::STATUS_TRANSMITTED, $form->status);

        $this->actingAs($itAdmin)
            ->post(route('customer-transmittals.admin.undo-scan', $form), [
                'password' => 'secret123',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $form->refresh();
        $this->assertSame(CustomerTransmittal::STATUS_PENDING, $form->status);
        $this->assertNull($form->path);

        $log = UserActivityLog::query()
            ->where('action', 'transmittal.signed_scan.admin_undone')
            ->where('subject_id', $form->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame(CustomerTransmittal::STATUS_PENDING, $log->after_state['status'] ?? null);

        $this->actingAs($itAdmin)
            ->post(route('admin.activity-logs.undo', $log), [
                'password' => 'secret123',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $form->refresh();
        $this->assertSame(CustomerTransmittal::STATUS_TRANSMITTED, $form->status);
        $this->assertNotNull($form->path);
    }

    private function makeReadyVehicle(User $creator, string $csNo, float $outstandingBalance): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'GEELY',
            'branch' => 'GEELY MANDALUYONG',
            'region' => 'NCR',
            'model' => 'MONJARO EM-I LUXURY',
            'color' => 'SUNLIGHT GOLD',
            'customer' => 'TEST CUSTOMER',
            'cs_no' => $csNo,
            'engine_no' => 'ENG-'.$csNo,
            'chassis_no' => 'CHS-'.$csNo,
            'status' => 'Registered',
            'yana_status' => 'For Request',
            'transmittal_type' => $outstandingBalance > 0 ? 'Financing' : 'Cash',
            'outstanding_balance' => $outstandingBalance,
            'financing_company' => $outstandingBalance > 0 ? 'Chinabank' : null,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $creator->id,
            'has_physical_plate' => true,
            'imported_closed_at' => now(),
            'imported_closed_by' => $creator->id,
            'created_by' => $creator->id,
        ]);

        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $path = 'imported/'.$record->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 20,
                'uploaded_by' => $creator->id,
            ]);
        }

        return $record;
    }
}
