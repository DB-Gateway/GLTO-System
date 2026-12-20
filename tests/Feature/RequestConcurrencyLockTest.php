<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RegistrationDocumentText;
use App\Services\RequestActivityLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestConcurrencyLockTest extends TestCase
{
    use RefreshDatabase;

    private User $staff1;
    private User $staff2;
    private User $supervisor;
    private User $otherAreaStaff;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        Storage::fake('registration_documents');

        $this->staff1 = User::factory()->create([
            'name' => 'Alice Staff',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'brand' => 'MG',
            'branch' => 'MG OTIS',
        ]);

        $this->staff2 = User::factory()->create([
            'name' => 'Bob Staff',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'brand' => 'MG',
            'branch' => 'MG OTIS',
        ]);

        $this->supervisor = User::factory()->create([
            'name' => 'Carol Supervisor',
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
            'brand' => 'MG',
            'branch' => 'MG OTIS',
        ]);

        $this->otherAreaStaff = User::factory()->create([
            'name' => 'Dave Cebu',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'CEBU',
            'brand' => 'MG',
            'branch' => 'MG CEBU',
        ]);

        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->andReturnUsing(
            fn ($path) => explode("\n%TEXT\n", file_get_contents($path), 2)[1] ?? ''
        );
    }

    private function createRfpWithVehicle(string $area = 'NCR', string $csNo = 'CONC-001'): array
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CONCURRENCY-'.Str::uuid(),
            'request_type' => 'LTO Registration Fees',
            'brand' => 'MG',
            'from_region' => $area,
            'requested_by' => $this->staff1->id,
            'payment_mode' => 'Check',
            'total_amount' => 1000,
            'status' => 'Approved',
        ]);

        $record = LtoRecord::create([
            'cs_no' => $csNo,
            'brand' => 'MG',
            'model' => 'MG 5',
            'color' => 'White',
            'customer' => 'JUAN DELA CRUZ',
            'engine_no' => 'ENGINE001',
            'chassis_no' => 'CHASSIS001',
            'mv_file_no' => '000123456',
            'plate_assignment' => 'ABC 1234',
            'address' => '22 SAMPLE ST, MAKATI CITY',
            'region' => $area,
            'branch' => 'MG OTIS',
            'status' => 'Processing',
            'has_physical_plate' => false,
            'created_by' => $this->staff1->id,
        ]);

        $item = $rfp->items()->create([
            'lto_record_id' => $record->id,
            'unit_snapshot' => [
                'brand' => 'MG',
                'region' => $area,
                'cs_no' => $csNo,
                'customer' => 'JUAN DELA CRUZ',
                'model' => 'MG 5',
                'color' => 'White',
                'address' => '22 SAMPLE ST, MAKATI CITY',
                'engine_no' => 'ENGINE001',
                'chassis_no' => 'CHASSIS001',
                'mv_file_no' => '000123456',
                'plate_assignment' => 'ABC 1234',
            ],
            'item_description' => 'Registration fees',
            'amount' => 1000,
            'has_physical_plate' => false,
        ]);

        return [$rfp, $item, $record];
    }

    private function dummyPdf(bool $cr = false): UploadedFile
    {
        $text = ($cr ? "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: " : "OFFICIAL RECEIPT\nRECEIVED FROM: ") . "JUAN DELA CRUZ";
        $text .= "\nADDRESS: 22 SAMPLE ST, MAKATI CITY\nPLATE NO.: ABC 1234\nFILE NO.: 000123456";
        $text .= "\nENGINE NO.: ENGINE001\nCHASSIS NO.: CHASSIS001";
        $path = tempnam(sys_get_temp_dir(), 'concurrency-test-');
        file_put_contents($path, "%PDF-1.4\n%%EOF\n%TEXT\n" . $text);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, 'JUAN DELA CRUZ ' . ($cr ? 'CR' : 'OR') . '.pdf', 'application/pdf', null, true);
    }

    public function test_rfp_activity_acquire_status_and_release_lifecycle(): void
    {
        [$rfp] = $this->createRfpWithVehicle();

        // 1. Initial status is free
        $this->actingAs($this->staff1)
            ->getJson(route('rfp.activity', $rfp))
            ->assertOk()
            ->assertJson(['in_conflict' => false, 'conflict' => null]);

        // 2. Staff 1 acquires the activity lock
        $this->actingAs($this->staff1)
            ->postJson(route('rfp.activity.acquire', $rfp), ['action' => 'uploading registration documents'])
            ->assertOk()
            ->assertJson(['success' => true, 'in_conflict' => false]);

        // 3. Staff 1 (holder) checks status -> not in conflict
        $this->actingAs($this->staff1)
            ->getJson(route('rfp.activity', $rfp))
            ->assertOk()
            ->assertJson(['in_conflict' => false]);

        // 4. Staff 2 checks status -> in conflict with Staff 1
        $response = $this->actingAs($this->staff2)
            ->getJson(route('rfp.activity', $rfp))
            ->assertOk()
            ->assertJson(['in_conflict' => true]);

        $this->assertSame($this->staff1->name, $response->json('conflict.user_name'));
        $this->assertSame('uploading registration documents', $response->json('conflict.action'));

        // 5. Staff 2 attempting to acquire lock gets 422
        $this->actingAs($this->staff2)
            ->postJson(route('rfp.activity.acquire', $rfp), ['action' => 'uploading registration documents'])
            ->assertStatus(422)
            ->assertJson(['in_conflict' => true]);

        // 6. Staff 1 releases lock
        $this->actingAs($this->staff1)
            ->postJson(route('rfp.activity.release', $rfp))
            ->assertOk();

        // 7. Status is now free for Staff 2
        $this->actingAs($this->staff2)
            ->getJson(route('rfp.activity', $rfp))
            ->assertOk()
            ->assertJson(['in_conflict' => false, 'conflict' => null]);
    }

    public function test_document_upload_is_prevented_when_another_user_holds_request_lock(): void
    {
        [$rfp, $item] = $this->createRfpWithVehicle();
        $lockService = app(RequestActivityLock::class);

        // Staff 1 acquires lease
        $lockService->acquireRequest($rfp, $this->staff1, 'uploading registration documents');

        // Staff 2 attempts to upload OR/CR on the request -> blocked with 422 and friendly message
        $response = $this->actingAs($this->staff2)
            ->postJson(route('rfp.registration.upload', [$rfp, $item]), [
                'official_receipt' => $this->dummyPdf(false),
                'certificate_of_registration' => $this->dummyPdf(true),
                'has_physical_plate' => '0',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('Alice Staff', $response->json('errors.registration.0'));
        $this->assertStringContainsString('currently uploading registration documents', $response->json('errors.registration.0'));

        // Staff 1 (the holder) is allowed to perform upload
        $this->actingAs($this->staff1)
            ->postJson(route('rfp.registration.upload', [$rfp, $item]), [
                'official_receipt' => $this->dummyPdf(false),
                'certificate_of_registration' => $this->dummyPdf(true),
                'has_physical_plate' => '0',
                'mismatch_acknowledged' => true,
            ])
            ->assertOk();
    }

    public function test_physical_plate_confirmation_is_blocked_when_another_user_is_active_on_linked_request(): void
    {
        [$rfp, $item, $record] = $this->createRfpWithVehicle();
        $lockService = app(RequestActivityLock::class);

        // Staff 1 acquires activity lock on the RFP
        $lockService->acquireRequest($rfp, $this->staff1, 'uploading registration documents');

        // Staff 2 attempts to update physical plate availability on the vehicle -> blocked
        $response = $this->actingAs($this->staff2)
            ->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('Alice Staff', $response->json('message'));
        $this->assertStringContainsString('currently uploading registration documents', $response->json('message'));

        // Release lock
        $lockService->releaseRequest($rfp, $this->staff1);

        // The lock is gone, but record ownership isolation still prevents a
        // colleague from editing Staff 1's vehicle directly.
        $this->actingAs($this->staff2)
            ->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => true,
                'physical_plate_confirmed' => true,
            ])
            ->assertNotFound();

        $this->assertFalse($record->fresh()->has_physical_plate);
    }

    public function test_rfp_approval_and_rejection_are_blocked_when_request_is_locked_by_staff(): void
    {
        [$rfp] = $this->createRfpWithVehicle();
        $rfp->update(['status' => PaymentRequest::STATUS_FOR_APPROVAL]);

        $lockService = app(RequestActivityLock::class);
        $lockService->acquireRequest($rfp, $this->staff1, 'editing vehicle registration data');

        // Supervisor attempts to approve -> blocked
        $this->actingAs($this->supervisor)
            ->post(route('rfp.approve', $rfp))
            ->assertSessionHas('error');

        // Supervisor attempts to reject -> blocked
        $this->actingAs($this->supervisor)
            ->post(route('rfp.reject', $rfp))
            ->assertSessionHas('error');

        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->fresh()->status);

        // Release lock
        $lockService->releaseRequest($rfp, $this->staff1);

        // Supervisor approves successfully
        $this->actingAs($this->supervisor)
            ->post(route('rfp.approve', $rfp))
            ->assertSessionHas('success');

        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public function test_area_import_concurrency_blocks_users_in_same_area_but_allows_other_areas(): void
    {
        $lockService = app(RequestActivityLock::class);

        // 1. Initially NCR import is free
        $this->actingAs($this->staff1)
            ->getJson(route('lto.import.activity'))
            ->assertOk()
            ->assertJson(['in_conflict' => false, 'area' => 'NCR']);

        // 2. Staff 1 in NCR runs an import holding the area lock
        $lockService->runWithAreaImportLock($this->staff1, 'importing vehicle records', function () {
            // Staff 2 in NCR checks activity -> in conflict
            $res = $this->actingAs($this->staff2)
                ->getJson(route('lto.import.activity'))
                ->assertOk()
                ->assertJson(['in_conflict' => true, 'area' => 'NCR']);

            $this->assertSame('Alice Staff', $res->json('conflict.user_name'));

            // Other area staff (CEBU) checks activity -> NOT in conflict
            $this->actingAs($this->otherAreaStaff)
                ->getJson(route('lto.import.activity'))
                ->assertOk()
                ->assertJson(['in_conflict' => false, 'area' => 'CEBU']);
        });

        // 3. After lock releases, NCR is free again
        $this->actingAs($this->staff2)
            ->getJson(route('lto.import.activity'))
            ->assertOk()
            ->assertJson(['in_conflict' => false]);
    }

    public function test_vehicle_update_and_delete_are_blocked_when_another_user_holds_request_lock(): void
    {
        [$rfp, $item, $record] = $this->createRfpWithVehicle();
        $lockService = app(RequestActivityLock::class);

        // Staff 1 is uploading registration documents on the request
        $lockService->acquireRequest($rfp, $this->staff1, 'uploading registration documents');

        // Staff 2 tries to update vehicle record -> blocked
        $this->actingAs($this->staff2)
            ->put(route('lto.update', $record), [
                'branch' => 'MG OTIS',
                'customer' => 'JUAN DELA CRUZ',
                'cs_no' => $record->cs_no,
                'model' => 'MG 5',
                'color' => 'White',
                'engine_no' => 'ENGINE001',
                'chassis_no' => 'CHASSIS001',
                'mv_file_no' => '000123456',
                'plate_assignment' => 'ABC 1234',
                'address' => '22 SAMPLE ST, MAKATI CITY',
                'status' => 'Processing',
                'has_physical_plate' => 0,
                'physical_plate_confirmed' => '1',
            ])
            ->assertSessionHasErrors('record');

        // Admin tries to delete vehicle record -> blocked
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin)
            ->delete(route('lto.destroy', $record), ['password' => 'password'])
            ->assertSessionHasErrors('record');

        $this->assertDatabaseHas('lto_records', ['id' => $record->id]);

        // When lock released, update succeeds
        $lockService->releaseRequest($rfp, $this->staff1);

        $this->actingAs($this->staff2)
            ->put(route('lto.update', $record), [
                'region' => 'NCR',
                'brand' => 'MG',
                'branch' => 'MG OTIS',
                'customer' => 'JUAN DELA CRUZ',
                'cs_no' => $record->cs_no,
                'model' => 'MG 5',
                'color' => 'White',
                'engine_no' => 'ENGINE001',
                'chassis_no' => 'CHASSIS001',
                'mv_file_no' => '000123456',
                'plate_assignment' => 'ABC 1234',
                'address' => '22 SAMPLE ST, MAKATI CITY',
                'status' => 'Processing',
                'has_physical_plate' => 0,
                'physical_plate_confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_batch_approval_and_rejection_skip_locked_requests(): void
    {
        [$rfp1] = $this->createRfpWithVehicle('NCR', 'BATCH-001');
        [$rfp2] = $this->createRfpWithVehicle('NCR', 'BATCH-002');
        $rfp1->update(['status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $rfp2->update(['status' => PaymentRequest::STATUS_FOR_APPROVAL]);

        $lockService = app(RequestActivityLock::class);
        // Lock rfp1 with Staff 1
        $lockService->acquireRequest($rfp1, $this->staff1, 'updating documents');

        // Supervisor runs batch approve on both
        $this->actingAs($this->supervisor)
            ->post(route('rfp.batch.approve'), [
                'rfp_ids' => [$rfp1->id, $rfp2->id],
            ])
            ->assertSessionHas('success');

        // rfp1 was skipped (remains For Approval)
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp1->fresh()->status);
        // rfp2 was approved
        $this->assertSame('Approved', $rfp2->fresh()->status);
    }
}
