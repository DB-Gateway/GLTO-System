<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\ManualVehicleEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegionalAreaVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisors_see_all_regional_work_while_staff_only_see_their_own_regional_work(): void
    {
        $creator = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR']);
        $record = $this->record('NCR', $creator);
        $foreign = $this->record('CEBU', $creator);
        $request = $this->payment($record, $creator);
        $foreignRequest = $this->payment($foreign, $creator);
        $workflow = app(LtoRequestWorkflow::class);

        // The staff member who created/imported the NCR record sees only their own NCR record, never CEBU.
        $this->assertTrue($workflow->visibleRecords($creator)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->visibleRecords($creator)->whereKey($foreign->id)->exists());
        $this->assertTrue($workflow->visibleRequests($creator)->whereKey($request->id)->exists());
        $this->assertFalse($workflow->visibleRequests($creator)->whereKey($foreignRequest->id)->exists());
        $this->actingAs($creator)->get(route('lto.show', $record))->assertOk();
        $this->get(route('lto.show', $foreign))->assertNotFound();
        $this->followingRedirects()->get(route('rfp.show', $request))->assertOk();
        $this->get(route('rfp.show', $foreignRequest))->assertForbidden();

        // Another LTO Staff in the same region cannot see a colleague's NCR record or any foreign region record.
        $colleague = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => ' ncr ']);
        $this->assertFalse($workflow->visibleRecords($colleague)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->visibleRecords($colleague)->whereKey($foreign->id)->exists());
        $this->assertFalse($workflow->visibleRequests($colleague)->whereKey($request->id)->exists());
        $this->assertFalse($workflow->visibleRequests($colleague)->whereKey($foreignRequest->id)->exists());
        $this->actingAs($colleague)->get(route('lto.show', $record))->assertNotFound();
        $this->get(route('lto.show', $foreign))->assertNotFound();
        $this->get(route('rfp.show', $request))->assertForbidden();
        $this->get(route('rfp.show', $foreignRequest))->assertForbidden();
        $colleague->update(['region' => null]);
        $this->assertSame(0, $workflow->visibleRecords($colleague)->count());
        $this->assertSame(0, $workflow->visibleRequests($colleague)->count());

        // The LTO Supervisor for NCR sees all records and requests in NCR, and none in CEBU.
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => ' ncr ']);
        $this->assertTrue($workflow->visibleRecords($supervisor)->whereKey($record->id)->exists());
        $this->assertFalse($workflow->visibleRecords($supervisor)->whereKey($foreign->id)->exists());
        $this->assertTrue($workflow->visibleRequests($supervisor)->whereKey($request->id)->exists());
        $this->assertFalse($workflow->visibleRequests($supervisor)->whereKey($foreignRequest->id)->exists());
        $this->actingAs($supervisor)->get(route('lto.show', $record))->assertOk();
        $this->get(route('lto.show', $foreign))->assertNotFound();
        $this->followingRedirects()->get(route('rfp.show', $request))->assertOk();
        $this->get(route('rfp.show', $foreignRequest))->assertForbidden();
        $supervisor->update(['region' => null]);
        $this->assertSame(0, $workflow->visibleRecords($supervisor)->count());
        $this->assertSame(0, $workflow->visibleRequests($supervisor)->count());

        $creator->update(['region' => null]);
        $this->assertSame(0, $workflow->visibleRecords($creator)->count());
        $this->assertSame(0, $workflow->visibleRequests($creator)->count());
    }

    public function test_admins_see_records_and_transfer_details_from_all_areas(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('transfer.pdf', 'test-document');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR']);
        $first = $this->record('NCR', $staff);
        $second = $this->record('CEBU', $staff);
        $request = $this->payment($second, $staff);
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $first->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $staff->id,
        ]);
        $document = $transfer->documents()->create([
            'disk' => 'registration_documents', 'path' => 'transfer.pdf', 'original_name' => 'transfer.pdf',
            'mime_type' => 'application/pdf', 'size' => 13, 'uploaded_by' => $staff->id,
        ]);

        foreach ([User::ROLE_IT_ADMIN, User::ROLE_LTO_ADMIN] as $role) {
            $admin = User::factory()->create(['role' => $role, 'region' => 'DAVAO']);
            $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 2)
                ->assertViewHas('incomingTransferCount', 1);
            $this->followingRedirects()->get(route('rfp.show', $request))->assertOk();
            $this->get(route('transfers.index'))->assertOk()->assertSee($first->cs_no);
            $this->followingRedirects()->get(route('transfers.show', $transfer))->assertOk();
            $this->get(route('transfers.documents.download', [$transfer, $document]))->assertOk();
        }
    }

    public function test_staff_and_supervisors_cannot_encode_a_branch_outside_their_assigned_area(): void
    {
        Storage::fake('registration_documents');

        foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR] as $role) {
            $this->flushSession();
            $user = User::factory()->create(['role' => $role, 'region' => 'NCR', 'branch' => 'GEELY Cainta']);
            $this->actingAs($user)->get(route('lto.create'))->assertOk()
                ->assertSee('Mitsubishi Sucat')->assertDontSee('GEELY Cainta');

            $token = (string) Str::uuid();
            $orPath = "manual-drafts/{$user->id}/{$token}-official_receipt.pdf";
            $crPath = "manual-drafts/{$user->id}/{$token}-certificate_of_registration.pdf";
            Storage::disk('registration_documents')->put($orPath, '%PDF-1.4 OR');
            Storage::disk('registration_documents')->put($crPath, '%PDF-1.4 CR');

            $this->withSession([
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
            ])->post(route('lto.store'), [
                'document_token' => $token,
                'entry_reviewed' => 1,
                'bu' => 'GC01',
                'site' => 'GC01-Vehicle',
                'release_date' => '2026-11-10',
                'model' => 'COOLRAY SPORT',
                'color' => 'White',
                'cs_no' => 'OUTSIDE'.strtoupper(Str::random(6)),
                'engine_no' => 'ENG-OUT-1',
                'chassis_no' => 'CHS-OUT-1',
                'financing_company' => 'N/A',
                'customer' => 'TEST CUSTOMER',
                'business_unit' => 'GEELY Cainta',
                'outstanding_balance' => '0.00',
                'transmittal_type' => 'Cash',
                'yana_status' => 'For Request',
            ])->assertSessionHasErrors('region');
        }
        $this->assertDatabaseCount('lto_records', 0);
    }

    private function record(string $area, User $creator): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'cs_no' => 'REGION-'.uniqid(), 'customer' => 'TEST CUSTOMER', 'region' => $area,
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $creator->id,
        ]);
    }

    private function payment(LtoRecord $record, User $creator): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => uniqid('RFP-'), 'request_series_code' => uniqid('SERIES-'),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA',
            'from_region' => $record->region, 'status' => 'Processing', 'total_amount' => 1,
            'requested_by' => $creator->id,
        ]);
        $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1]);

        return $request;
    }
}
