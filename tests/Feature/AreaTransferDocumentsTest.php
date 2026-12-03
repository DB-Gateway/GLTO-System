<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\ResetLtoData;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class AreaTransferDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private ?User $requester = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function supervisor(string $region): User
    {
        return User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'region' => $region, 'status' => 'active',
        ]);
    }

    private function staff(string $region): User
    {
        return $this->requester = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'region' => $region, 'status' => 'active',
        ]);
    }

    private function vehicle(string $csNo = 'TRANSFER-DOCS'): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => $csNo, 'customer' => 'Transfer Customer',
            'branch' => 'NCR', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $this->requester?->id,
        ]);
    }

    private function documents(int $count = 2): array
    {
        return array_map(fn ($index) => UploadedFile::fake()->create('support-'.$index.'.pdf', 50, 'application/pdf'), range(1, $count));
    }

    public function test_vehicle_transfer_accepts_ten_documents_and_displays_them_in_both_areas(): void
    {
        $source = $this->staff('NCR');
        $destination = $this->supervisor('CEBU');
        $vehicle = $this->vehicle();

        $this->actingAs($source)->get(route('transfers.index'))->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)->assertSee('name="documents[]"', false);
        $this->get(route('lto.show', $vehicle))->assertOk()
            ->assertSee('name="documents[]"', false)->assertSee('transfer-documents.js');

        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(10),
        ])->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

        $transfer = AreaTransferRequest::sole();
        $this->assertCount(10, $transfer->documents);
        foreach ($transfer->documents as $document) {
            Storage::disk('local')->assertExists($document->path);
            $this->assertSame('application/pdf', $document->mime_type);
            $this->assertSame(50 * 1024, (int) $document->size);
        }
        foreach ([$source, $destination] as $user) {
            $this->actingAs($user)->get(route('transfers.index'))->assertOk()
                ->assertSee('Supporting Documents (10)')
                ->assertSee('support-10.pdf')
                ->assertSee(route('transfers.documents.download', [$transfer, $transfer->documents->first()]), false);
        }
    }

    public function test_payment_request_transfer_cannot_bypass_eligibility_by_uploading_documents(): void
    {
        $user = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-TRANSFER-DOCS', 'from_region' => 'NCR', 'brand' => 'HONDA',
            'request_type' => 'LTO Registration Fees', 'requested_date' => '2026-10-27',
            'payment_mode' => 'Check', 'total_amount' => 100, 'amount_in_words' => 'ONE HUNDRED PESOS ONLY',
            'status' => 'For Approval',
            'requested_by' => $user->id,
        ]);
        $rfp->items()->create(['lto_record_id' => $vehicle->id, 'item_description' => 'Registration fees', 'amount' => 100]);

        $this->actingAs($user)->get(route('rfp.show', $rfp))->assertOk()
            ->assertDontSee('id="transferModal_payment_request_'.$rfp->id.'"', false);
        $this->post(route('transfers.store'), [
            'target_type' => 'payment_request', 'target_id' => $rfp->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(),
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('area_transfer_documents');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull($rfp->fresh()->transfer_status);
        $this->assertNull($vehicle->fresh()->transfer_status);
    }

    public function test_more_than_ten_documents_are_rejected_without_creating_a_transfer(): void
    {
        $user = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $this->actingAs($user)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(11),
        ])->assertSessionHasErrors('documents');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('area_transfer_documents');
        $this->assertNull($vehicle->fresh()->transfer_status);
        $this->assertSame([], Storage::disk('local')->allFiles('transfer-documents'));
    }

    public function test_invalid_and_oversized_documents_are_rejected(): void
    {
        $user = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $invalidFiles = [
            UploadedFile::fake()->create('script.php', 1, 'application/x-httpd-php'),
            UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf'),
        ];
        foreach ($invalidFiles as $file) {
            $this->actingAs($user)->post(route('transfers.store'), [
                'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
                'documents' => [$file],
            ])->assertSessionHasErrors('documents.0');
        }
        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('area_transfer_documents');
    }

    public function test_documents_are_downloadable_only_by_authorized_source_destination_or_admin_users(): void
    {
        $source = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $this->actingAs($source)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(1),
        ])->assertSessionHas('success');
        $transfer = AreaTransferRequest::sole();
        $document = $transfer->documents()->sole();
        $url = route('transfers.documents.download', [$transfer, $document]);

        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'CEB', 'status' => 'active']);
        foreach ([$source, $this->supervisor('CEBU'), $staff, $admin] as $user) {
            $this->actingAs($user)->get($url)->assertOk()->assertDownload('support-1.pdf')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }
        $this->actingAs($this->supervisor('DAVAO'))->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_DEALERS, 'region' => 'NCR', 'status' => 'active']))
            ->get($url)->assertForbidden();
        $this->actingAs($source->forceFill(['status' => 'inactive']))->get($url)->assertForbidden();
    }

    public function test_document_cannot_be_downloaded_through_another_transfer_or_when_missing(): void
    {
        $user = $this->staff('NCR');
        foreach (['FIRST', 'SECOND'] as $csNo) {
            $vehicle = $this->vehicle($csNo);
            $this->actingAs($user)->post(route('transfers.store'), [
                'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
                'documents' => $this->documents(1),
            ])->assertSessionHas('success');
        }
        $transfers = AreaTransferRequest::orderBy('id')->get();
        $document = $transfers[0]->documents()->sole();
        $this->get(route('transfers.documents.download', [$transfers[1], $document]))->assertNotFound();
        Storage::disk('local')->delete($document->path);
        $this->get(route('transfers.documents.download', [$transfers[0], $document]))->assertNotFound();
    }

    public function test_upload_failure_rolls_back_transfer_metadata_and_removes_already_uploaded_files(): void
    {
        $user = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $storage = Storage::disk('local');
        $failingStorage = Mockery::mock(FilesystemAdapter::class);
        $attempts = 0;
        $failingStorage->shouldReceive('putFileAs')->twice()->andReturnUsing(function (...$arguments) use ($storage, &$attempts) {
            return ++$attempts === 1 ? $storage->putFileAs(...$arguments) : false;
        });
        $failingStorage->shouldReceive('delete')->twice()->andReturnUsing(fn ($path) => $storage->delete($path));
        Storage::shouldReceive('disk')->with('local')->andReturn($failingStorage);

        $this->actingAs($user)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(),
        ])->assertSessionHasErrors('documents');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('area_transfer_documents');
        $this->assertNull($vehicle->fresh()->transfer_status);
        $this->assertSame([], $storage->allFiles('transfer-documents'));
    }

    public function test_reset_cleans_up_transfer_documents(): void
    {
        $user = $this->staff('NCR');
        $vehicle = $this->vehicle();
        $this->actingAs($user)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $vehicle->id, 'to_area' => 'CEBU',
            'documents' => $this->documents(),
        ])->assertSessionHas('success');

        $counts = app(ResetLtoData::class)->reset();
        $this->assertSame(2, $counts['area_transfer_documents']);
        $this->assertDatabaseEmpty('area_transfer_documents');
        $this->assertSame([], Storage::disk('local')->allFiles('transfer-documents'));
    }
}
