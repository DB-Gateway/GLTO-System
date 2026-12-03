<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\AdminRecordMaintenance;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationUndoPlateAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('documentUndoCases')]
    public function test_undoing_either_document_resets_plate_availability_in_step_two(string $type, bool $admin, bool $snapshotOnly): void
    {
        $actor = User::factory()->create([
            'role' => $admin ? User::ROLE_IT_ADMIN : User::ROLE_LTO_STAFF,
            'status' => 'active', 'region' => 'NCR',
        ]);
        $vehicle = ['cs_no' => 'UNDO-PLATE', 'brand' => 'MG', 'model' => 'MG 5',
            'customer' => 'Undo Customer', 'branch' => 'MG OTIS', 'region' => 'NCR'];
        $record = $snapshotOnly ? null : LtoRecord::create([
            ...$vehicle, 'status' => 'Closed', 'yana_status' => 'Closed',
            'has_physical_plate' => true, 'created_by' => $actor->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-UNDO-PLATE', 'request_series_code' => 'UNDO-PLATE',
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'MG',
            'from_region' => 'NCR', 'total_amount' => 1, 'requested_by' => $actor->id,
            'status' => 'Closed', 'closed_by' => $actor->id, 'closed_at' => now(),
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => $vehicle,
            'item_description' => 'Registration', 'amount' => 1, 'has_physical_plate' => true,
            'registration_verified_by' => $actor->id, 'registration_verified_at' => now(),
        ]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $documentType) {
            Storage::disk('registration_documents')->put($documentType.'.pdf', 'document');
            $item->registrationDocuments()->create([
                'document_type' => $documentType, 'disk' => 'registration_documents',
                'path' => $documentType.'.pdf', 'original_name' => $documentType.'.pdf',
                'mime_type' => 'application/pdf', 'size' => 8, 'uploaded_by' => $actor->id,
            ]);
        }
        $document = $item->registrationDocuments()->where('document_type', $type)->sole();
        $otherDocument = $item->registrationDocuments()->where('document_type', '<>', $type)->sole();
        $timeline = app(RequestTimelineService::class);
        $this->assertSame('1 / 1', $timeline->getTimelineSteps($rfp->fresh(), $actor)[1]['requirements']['Physical Plate Available']);

        $this->actingAs($actor);
        if ($admin) {
            $this->post(route('rfp.admin-registration.undo', [$rfp, $item, 'document']), [
                'state_token' => app(AdminRecordMaintenance::class)->stateToken($rfp),
                'document_id' => $document->id, 'password' => 'password',
            ])->assertRedirect()->assertSessionHasNoErrors();
        } else {
            $this->postJson(route('rfp.registration.undo', [$rfp, $item, $document]))->assertOk();
        }

        $savedItem = $item->fresh();
        $this->assertFalse($savedItem->has_physical_plate);
        $this->assertFalse($savedItem->hasPhysicalPlateAvailable());
        $this->assertNull($savedItem->registration_verified_by);
        $this->assertNull($savedItem->registration_verified_at);
        if ($record) {
            $this->assertFalse($record->fresh()->has_physical_plate);
            $this->assertSame($actor->id, $record->fresh()->updated_by);
        }
        $this->assertModelMissing($document);
        $this->assertModelExists($otherDocument);
        $this->assertSame(1, $item->registrationDocuments()->count());
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNull($rfp->fresh()->closed_by);
        $this->assertNull($rfp->fresh()->closed_at);
        $this->assertSame('On Going', $rfp->fresh()->displayStatus());

        $step = $timeline->getTimelineSteps($rfp->fresh(), $actor)[1];
        $this->assertSame(2, $step['step_number']);
        $this->assertSame('Physical Plate, OR & CR Availability', $step['title']);
        $this->assertSame('current', $step['status']);
        $this->assertSame([
            'Physical Plate Available' => '0 / 1',
            'Official Receipt (OR)' => $type === 'official_receipt' ? '0 / 1' : '1 / 1',
            'Certificate of Registration (CR)' => $type === 'certificate_of_registration' ? '0 / 1' : '1 / 1',
        ], $step['requirements']);
        Storage::disk('registration_documents')->assertExists($otherDocument->path);
        if ($admin) {
            Storage::disk('registration_documents')->assertExists($document->path);
            $audit = DB::table('admin_timeline_undo_audits')->sole();
            $previous = json_decode($audit->previous_state, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('document', $audit->action);
            $this->assertTrue((bool) $previous['item']['has_physical_plate']);
            $this->assertTrue((bool) $previous['vehicle']['has_physical_plate']);
        }
    }

    public static function documentUndoCases(): array
    {
        return [
            'staff OR' => ['official_receipt', false, false],
            'staff CR' => ['certificate_of_registration', false, false],
            'admin OR' => ['official_receipt', true, false],
            'admin CR' => ['certificate_of_registration', true, false],
            'snapshot OR' => ['official_receipt', false, true],
            'snapshot CR' => ['certificate_of_registration', false, true],
        ];
    }
}
