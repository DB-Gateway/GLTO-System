<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MultiAreaSeamlessAccessAcrossTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'local']);
        Storage::fake('local');
        Storage::fake('registration_documents');
    }

    private function vehicle(string $region, string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'model' => 'CITY',
            'cs_no' => $csNo,
            'customer' => 'CUSTOMER '.$csNo,
            'branch' => $region === 'CEBU' ? 'HONDA CEBU' : ($region === 'NEGROS' ? 'HONDA NEGROS' : 'HONDA '.$region),
            'region' => $region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'lto_fee' => 7000,
            'pnp_fee' => 200,
            'misc_fee' => 670,
            'total_fee' => 7870,
        ], $attributes));
    }

    private function rfp(string $region, string $number, string $series, User $requester, LtoRecord $record, array $attributes = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_merge([
            'rfp_number' => $number,
            'request_series_code' => $series,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => $region,
            'brand' => $record->brand,
            'requested_date' => now('Asia/Manila')->format('Y-m-d'),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::ltoPayeeFor($region, $record->brand),
            'total_amount' => 7870,
            'status' => 'Processing',
            'requested_by' => $requester->id,
        ], $attributes));

        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: '.$record->cs_no,
            'amount' => 7870,
        ]);

        return $rfp;
    }

    private function signedTransmittal(LtoRecord $record, User $preparer, string $type = CustomerTransmittal::TYPE_CASH): CustomerTransmittal
    {
        Storage::disk('registration_documents')->put("transmittals/{$record->cs_no}.pdf", '%PDF-1.4 signed');

        $form = CustomerTransmittal::create([
            'type' => $type,
            'status' => CustomerTransmittal::STATUS_TRANSMITTED,
            'prepared_by' => $preparer->id,
            'prepared_by_name' => $preparer->name,
            'received_by' => 'Receiver '.$record->cs_no,
            'records_count' => 1,
            'vehicles' => [[
                'id' => $record->id,
                'cs_no' => $record->cs_no,
                'brand' => $record->brand,
                'model' => $record->model,
                'customer' => $record->customer,
                'has_original_cr' => (bool) $record->has_original_cr,
            ]],
            'disk' => 'registration_documents',
            'path' => "transmittals/{$record->cs_no}.pdf",
            'original_name' => "{$record->cs_no}.pdf",
            'mime_type' => 'application/pdf',
            'size' => 15,
            'transmitted_at' => now(),
            'uploaded_by' => $preparer->id,
        ]);

        $record->update([
            'customer_transmittal_id' => $form->id,
            'status' => 'Registered',
        ]);

        return $form;
    }

    private function pdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF");
    }

    public function test_multi_area_lto_supervisor_has_seamless_access_across_all_role_tabs(): void
    {
        $supervisor = User::factory()->create([
            'name' => 'Supervisor Negros Cebu',
            'role' => User::ROLE_LTO_SUPERVISOR,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $negrosOnlyStaff = User::factory()->create([
            'name' => 'Staff Negros Only',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS'],
            'branch' => 'LTO NEGROS Department',
            'status' => 'active',
        ]);
        $cebuOnlyStaff = User::factory()->create([
            'name' => 'Staff Cebu Only',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['CEBU'],
            'branch' => 'LTO CEBU Department',
            'status' => 'active',
        ]);
        $multiAreaStaff = User::factory()->create([
            'name' => 'Staff Multi Negros Cebu',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $davaoStaff = User::factory()->create([
            'name' => 'Staff Davao Foreign',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['DAVAO'],
            'branch' => 'LTO DAVAO Department',
            'status' => 'active',
        ]);
        $ncrStaff = User::factory()->create([
            'name' => 'Staff NCR Origin',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NCR'],
            'branch' => 'LTO NCR Department',
            'status' => 'active',
        ]);

        $negrosVeh = $this->vehicle('NEGROS', 'SUP-NEGROS-001', ['created_by' => $negrosOnlyStaff->id]);
        $cebuVeh = $this->vehicle('CEBU', 'SUP-CEBU-001', ['created_by' => $cebuOnlyStaff->id]);
        $davaoVeh = $this->vehicle('DAVAO', 'SUP-DAVAO-001', ['created_by' => $davaoStaff->id]);

        // Incoming transfer from NCR to CEBU (secondary accessible area)
        $incomingCebuVeh = $this->vehicle('NCR', 'SUP-INC-CEBU-001', [
            'created_by' => $ncrStaff->id,
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'CEBU',
        ]);
        $incomingCebuTransfer = AreaTransferRequest::create([
            'lto_record_id' => $incomingCebuVeh->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrStaff->id,
        ]);

        // RFPs for timeline & request visibility
        $negrosRfpVeh = $this->vehicle('NEGROS', 'SUP-RFP-NEG-01', ['created_by' => $negrosOnlyStaff->id, 'status' => 'Under Registration']);
        $cebuRfpVeh = $this->vehicle('CEBU', 'SUP-RFP-CEB-01', ['created_by' => $cebuOnlyStaff->id, 'status' => 'Under Registration']);
        $davaoRfpVeh = $this->vehicle('DAVAO', 'SUP-RFP-DVO-01', ['created_by' => $davaoStaff->id, 'status' => 'Under Registration']);
        $negrosRfp = $this->rfp('NEGROS', 'RFP-SUP-NEG-01', 'Hon NEG 10 001 26', $negrosOnlyStaff, $negrosRfpVeh);
        $cebuRfp = $this->rfp('CEBU', 'RFP-SUP-CEB-01', 'Hon CEB 10 002 26', $cebuOnlyStaff, $cebuRfpVeh);
        $davaoRfp = $this->rfp('DAVAO', 'RFP-SUP-DVO-01', 'Hon DVO 10 003 26', $davaoStaff, $davaoRfpVeh);

        // Transmittals for NEGROS, CEBU, and DAVAO
        $negrosTransVeh = $this->vehicle('NEGROS', 'SUP-TRM-NEG-01', ['created_by' => $negrosOnlyStaff->id]);
        $cebuTransVeh = $this->vehicle('CEBU', 'SUP-TRM-CEB-01', ['created_by' => $cebuOnlyStaff->id]);
        $davaoTransVeh = $this->vehicle('DAVAO', 'SUP-TRM-DVO-01', ['created_by' => $davaoStaff->id]);
        $negrosForm = $this->signedTransmittal($negrosTransVeh, $negrosOnlyStaff);
        $cebuForm = $this->signedTransmittal($cebuTransVeh, $cebuOnlyStaff);
        $davaoForm = $this->signedTransmittal($davaoTransVeh, $davaoStaff);

        // 1. Dashboard: includes NEGROS + CEBU units and incoming CEBU transfer, excludes DAVAO
        $this->actingAs($supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('incomingTransferCount', 1)
            ->assertDontSee('SUP-DAVAO-001');

        // 2. Vehicle Records (lto.index): regions dropdown, records, processor filter scoping
        $this->actingAs($supervisor)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertSee('SUP-NEGROS-001')
            ->assertSee('SUP-CEBU-001')
            ->assertSee('SUP-INC-CEBU-001')
            ->assertDontSee('SUP-DAVAO-001')
            ->assertViewHas('processors', function ($processors) use ($negrosOnlyStaff, $cebuOnlyStaff, $multiAreaStaff, $davaoStaff) {
                $ids = $processors->pluck('id')->all();

                return in_array($negrosOnlyStaff->id, $ids, true)
                    && in_array($cebuOnlyStaff->id, $ids, true)
                    && in_array($multiAreaStaff->id, $ids, true)
                    && ! in_array($davaoStaff->id, $ids, true);
            });

        // Filtering Vehicle Records by CEBU narrows records AND processor dropdown to CEBU-capable staff
        $this->actingAs($supervisor)
            ->get(route('lto.index', ['area' => 'CEBU']))
            ->assertOk()
            ->assertSee('SUP-CEBU-001')
            ->assertDontSee('SUP-NEGROS-001')
            ->assertDontSee('SUP-DAVAO-001')
            ->assertViewHas('processors', function ($processors) use ($negrosOnlyStaff, $cebuOnlyStaff, $multiAreaStaff, $davaoStaff) {
                $ids = $processors->pluck('id')->all();

                return in_array($cebuOnlyStaff->id, $ids, true)
                    && in_array($multiAreaStaff->id, $ids, true)
                    && ! in_array($negrosOnlyStaff->id, $ids, true)
                    && ! in_array($davaoStaff->id, $ids, true);
            });

        // Live search includes CEBU & NEGROS, excludes DAVAO
        $this->actingAs($supervisor)
            ->getJson(route('lto.search', ['search' => 'SUP-CEBU-001']))
            ->assertOk()
            ->assertJsonCount(1, 'vehicles');
        $this->actingAs($supervisor)
            ->getJson(route('lto.search', ['search' => 'SUP-DAVAO-001']))
            ->assertOk()
            ->assertJsonCount(0, 'vehicles');

        // Edit page for CEBU vehicle shows both accessible areas (NEGROS & CEBU)
        $this->actingAs($supervisor)
            ->get(route('lto.edit', $cebuVeh))
            ->assertOk()
            ->assertSee('NEGROS')
            ->assertSee('CEBU');

        // 3. RFP Create, Series lookup, and Import
        $this->actingAs($supervisor)
            ->get(route('rfp.create', ['region' => 'CEBU']))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertViewHas('region', 'CEBU');

        $this->actingAs($supervisor)
            ->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'CEBU']))
            ->assertOk();
        $this->actingAs($supervisor)
            ->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NEGROS']))
            ->assertOk();
        $this->actingAs($supervisor)
            ->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'DAVAO']))
            ->assertForbidden();

        $this->actingAs($supervisor)
            ->get(route('rfp.import'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertViewHas('payeesByArea', fn (array $map) => array_keys($map) === ['NEGROS', 'CEBU']);

        // 4. Processing Timeline: unlocked area dropdown with NEGROS + CEBU
        $this->actingAs($supervisor)
            ->get(route('rfp.timeline'))
            ->assertOk()
            ->assertViewHas('isAreaLocked', false)
            ->assertViewHas('timelineAreas', ['NEGROS', 'CEBU'])
            ->assertSee($negrosRfp->request_series_code)
            ->assertSee($cebuRfp->request_series_code)
            ->assertDontSee($davaoRfp->request_series_code);

        $this->actingAs($supervisor)
            ->get(route('rfp.timeline', ['timeline_area' => 'CEBU']))
            ->assertOk()
            ->assertSee($cebuRfp->request_series_code)
            ->assertDontSee($negrosRfp->request_series_code)
            ->assertDontSee($davaoRfp->request_series_code);

        // 5. Area Transfers: cannot assign CEBU incoming transfer to NEGROS-only staff, CAN assign to CEBU staff
        $this->actingAs($supervisor)
            ->post(route('transfers.accept', $incomingCebuTransfer), [
                'assigned_to' => $negrosOnlyStaff->id,
                'response_notes' => 'Wrong area staff',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('assigned_to');
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $incomingCebuTransfer->fresh()->status);

        $this->actingAs($supervisor)
            ->post(route('transfers.accept', $incomingCebuTransfer), [
                'assigned_to' => $cebuOnlyStaff->id,
                'response_notes' => 'Assigned to CEBU staff',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(AreaTransferRequest::STATUS_ACCEPTED, $incomingCebuTransfer->fresh()->status);
        $this->assertSame($cebuOnlyStaff->id, $incomingCebuTransfer->fresh()->assigned_to);

        // 6. Customer Transmittals: shows Area dropdown for NEGROS + CEBU and forms from both areas
        $this->actingAs($supervisor)
            ->get(route('customer-transmittals.index', ['view' => 'forms']))
            ->assertOk()
            ->assertViewHas('areas', ['NEGROS', 'CEBU'])
            ->assertDontSee('transmittal-toolbar-header--no-area', false)
            ->assertSee($negrosForm->reference())
            ->assertSee($cebuForm->reference())
            ->assertDontSee($davaoForm->reference());

        // 7. Import concurrency lock detects lock on secondary area (CEBU)
        $lockService = app(RequestActivityLock::class);
        $lockService->runWithAreaImportLock($cebuOnlyStaff, 'importing vehicles', function () use ($lockService, $supervisor) {
            $conflict = $lockService->checkAreaImport($supervisor);
            $this->assertNotNull($conflict);
            $this->assertSame('CEBU', $conflict['area']);
        });
    }

    public function test_multi_area_lto_supervisor_can_prepare_return_transmittal_between_two_of_their_own_areas(): void
    {
        $supervisor = User::factory()->create([
            'name' => 'Multi Supervisor',
            'role' => User::ROLE_LTO_SUPERVISOR,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $negrosStaff = User::factory()->create([
            'name' => 'Negros Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS'],
            'branch' => 'LTO NEGROS Department',
            'status' => 'active',
        ]);
        $cebuStaff = User::factory()->create([
            'name' => 'Cebu Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['CEBU'],
            'branch' => 'LTO CEBU Department',
            'status' => 'active',
        ]);

        // Vehicle transferred from NEGROS -> CEBU (supervisor has access to BOTH areas!)
        $record = $this->vehicle('CEBU', 'SELF-MULTI-RET-01', [
            'branch' => 'HONDA NEGROS',
            'created_by' => $negrosStaff->id,
            'status' => 'Registered',
            'transfer_status' => 'Transferred',
            'transfer_from_area' => 'NEGROS',
            'transfer_to_area' => 'CEBU',
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $cebuStaff->id,
            'has_physical_plate' => true,
            'physical_plate_confirmed_at' => now(),
            'physical_plate_confirmed_by' => $cebuStaff->id,
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'from_area' => 'NEGROS',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $negrosStaff->id,
            'responded_by' => $supervisor->id,
            'responded_at' => now(),
            'assigned_to' => $cebuStaff->id,
            'assigned_by' => $supervisor->id,
            'assigned_at' => now(),
            'assignment_version' => 1,
        ]);

        $rfp = $this->rfp('CEBU', 'RFP-RET-MULTI-01', 'Hon CEB 10 099 26', $cebuStaff, $record, [
            'status' => 'Registered',
        ]);
        $item = $rfp->items()->sole();
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            Storage::disk('local')->put("reg/{$docType}.pdf", '%PDF-1.4 reg');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $docType,
                'original_name' => "{$docType}.pdf",
                'disk' => 'local',
                'path' => "reg/{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 12,
                'uploaded_by' => $cebuStaff->id,
            ]);
        }

        // Supervisor sees the transferred unit ready for return transmittal preparation
        $this->actingAs($supervisor)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => 'transferred']))
            ->assertOk()
            ->assertSee('SELF-MULTI-RET-01');

        // Supervisor can preview and create the return transmittal from CEBU -> NEGROS
        $this->actingAs($supervisor)
            ->get(route('customer-transmittals.create', ['type' => 'transferred', 'record_ids' => [$record->id]]))
            ->assertOk()
            ->assertViewHas('type', CustomerTransmittal::TYPE_TRANSFERRED);

        $this->actingAs($supervisor)
            ->post(route('customer-transmittals.store'), [
                'type' => CustomerTransmittal::TYPE_TRANSFERRED,
                'record_ids' => [$record->id],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $form = $record->fresh()->transferredTransmittal;
        $this->assertNotNull($form);
        $this->assertSame($form->id, $transfer->fresh()->return_transmittal_id);
        $this->assertSame('CEBU', $form->document_plan['from_area']);
        $this->assertSame('NEGROS', $form->document_plan['to_area']);
    }

    public function test_multi_area_lto_staff_sees_own_records_and_works_across_all_accessible_areas(): void
    {
        $staff = User::factory()->create([
            'name' => 'Multi Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $peerStaff = User::factory()->create([
            'name' => 'Peer Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'LTO Multi-Area Department',
            'status' => 'active',
        ]);
        $davaoStaff = User::factory()->create([
            'name' => 'Davao Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['DAVAO'],
            'branch' => 'LTO DAVAO Department',
            'status' => 'active',
        ]);

        $ownNegros = $this->vehicle('NEGROS', 'STF-OWN-NEG-01', ['created_by' => $staff->id]);
        $ownCebu = $this->vehicle('CEBU', 'STF-OWN-CEB-01', ['created_by' => $staff->id]);
        $peerCebu = $this->vehicle('CEBU', 'STF-PEER-CEB-01', ['created_by' => $peerStaff->id]);
        $foreignDavao = $this->vehicle('DAVAO', 'STF-FOR-DVO-01', ['created_by' => $davaoStaff->id]);

        $ownCebuRfp = $this->rfp('CEBU', 'RFP-STF-CEB-01', 'Hon CEB 10 011 26', $staff, $ownCebu);
        $ownNegrosRfp = $this->rfp('NEGROS', 'RFP-STF-NEG-01', 'Hon NEG 10 012 26', $staff, $ownNegros);
        $peerCebuRfp = $this->rfp('CEBU', 'RFP-PEER-CEB-01', 'Hon CEB 10 013 26', $peerStaff, $peerCebu);

        // Vehicle Records: sees own NEGROS + CEBU only, with region dropdown ['NEGROS', 'CEBU']
        $this->actingAs($staff)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertSee('STF-OWN-NEG-01')
            ->assertSee('STF-OWN-CEB-01')
            ->assertDontSee('STF-PEER-CEB-01')
            ->assertDontSee('STF-FOR-DVO-01');

        // RFP Create & Series across both accessible areas, blocked on DAVAO
        $this->actingAs($staff)
            ->get(route('rfp.create', ['region' => 'CEBU']))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertViewHas('region', 'CEBU');
        $this->actingAs($staff)
            ->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'CEBU']))
            ->assertOk();
        $this->actingAs($staff)
            ->getJson(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'DAVAO']))
            ->assertForbidden();

        // Timeline: unlocked with NEGROS + CEBU, sees own RFPs in both areas, excludes peer
        $this->actingAs($staff)
            ->get(route('rfp.timeline'))
            ->assertOk()
            ->assertViewHas('isAreaLocked', false)
            ->assertViewHas('timelineAreas', ['NEGROS', 'CEBU'])
            ->assertSee($ownNegrosRfp->request_series_code)
            ->assertSee($ownCebuRfp->request_series_code)
            ->assertDontSee($peerCebuRfp->request_series_code);

        // Transmittals: unlocked Area dropdown with NEGROS + CEBU
        $this->actingAs($staff)
            ->get(route('customer-transmittals.index'))
            ->assertOk()
            ->assertViewHas('areas', ['NEGROS', 'CEBU']);
    }

    public function test_multi_area_lto_admin_is_scoped_across_all_tabs_including_schedule_of_fees(): void
    {
        RfpRates::ensureModelFeeReferences();

        $ltoAdmin = User::factory()->create([
            'name' => 'LTO Admin Negros Cebu',
            'role' => User::ROLE_LTO_ADMIN,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'Head Office',
            'status' => 'active',
        ]);
        $cebuStaff = User::factory()->create([
            'name' => 'Admin Test Cebu Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['CEBU'],
            'status' => 'active',
        ]);
        $davaoStaff = User::factory()->create([
            'name' => 'Admin Test Davao Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['DAVAO'],
            'status' => 'active',
        ]);
        $ncrStaff = User::factory()->create([
            'name' => 'Admin Test NCR Staff',
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NCR'],
            'status' => 'active',
        ]);

        $negrosVeh = $this->vehicle('NEGROS', 'ADM-NEG-001', ['created_by' => $cebuStaff->id]);
        $cebuVeh = $this->vehicle('CEBU', 'ADM-CEB-001', ['created_by' => $cebuStaff->id]);
        $davaoVeh = $this->vehicle('DAVAO', 'ADM-DVO-001', ['created_by' => $davaoStaff->id]);
        $incomingCebuVeh = $this->vehicle('NCR', 'ADM-INC-CEB-001', [
            'created_by' => $ncrStaff->id,
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'CEBU',
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $incomingCebuVeh->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrStaff->id,
        ]);

        $cebuRfp = $this->rfp('CEBU', 'RFP-ADM-CEB-01', 'Hon CEB 10 021 26', $cebuStaff, $cebuVeh);
        $davaoRfp = $this->rfp('DAVAO', 'RFP-ADM-DVO-01', 'Hon DVO 10 022 26', $davaoStaff, $davaoVeh);

        // Attach a registration doc on DAVAO RFP to verify area-restricted LTO Admin cannot download it
        Storage::disk('local')->put('reg/davao-or.pdf', '%PDF-1.4 davao');
        $davaoItem = $davaoRfp->items()->sole();
        $davaoDoc = VehicleRegistrationDocument::create([
            'payment_request_item_id' => $davaoItem->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'original_name' => 'davao-or.pdf',
            'disk' => 'local',
            'path' => 'reg/davao-or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 14,
            'uploaded_by' => $davaoStaff->id,
        ]);

        // 1. Dashboard: scoped to NEGROS + CEBU + incoming CEBU transfer
        $this->actingAs($ltoAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('incomingTransferCount', 1)
            ->assertDontSee('ADM-DVO-001');

        // 2. Vehicle Records: regions ['NEGROS', 'CEBU'], incoming transfer visible, processor filter scoped
        $this->actingAs($ltoAdmin)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertSee('ADM-NEG-001')
            ->assertSee('ADM-CEB-001')
            ->assertSee('ADM-INC-CEB-001')
            ->assertDontSee('ADM-DVO-001')
            ->assertViewHas('processors', function ($processors) use ($cebuStaff, $davaoStaff) {
                $ids = $processors->pluck('id')->all();

                return in_array($cebuStaff->id, $ids, true) && ! in_array($davaoStaff->id, $ids, true);
            });

        // Cannot download DAVAO registration document
        $this->actingAs($ltoAdmin)
            ->get(route('rfp.registration.download', [$davaoRfp, $davaoItem, $davaoDoc]))
            ->assertForbidden();

        // 3. Timeline: scoped to NEGROS + CEBU
        $this->actingAs($ltoAdmin)
            ->get(route('rfp.timeline'))
            ->assertOk()
            ->assertViewHas('timelineAreas', ['NEGROS', 'CEBU'])
            ->assertSee($cebuRfp->request_series_code)
            ->assertDontSee($davaoRfp->request_series_code);

        // 4. Transmittals: scoped to NEGROS + CEBU
        $cebuForm = $this->signedTransmittal($this->vehicle('CEBU', 'ADM-TRM-CEB-01'), $cebuStaff);
        $davaoForm = $this->signedTransmittal($this->vehicle('DAVAO', 'ADM-TRM-DVO-01'), $davaoStaff);
        $this->actingAs($ltoAdmin)
            ->get(route('customer-transmittals.index', ['view' => 'forms']))
            ->assertOk()
            ->assertViewHas('areas', ['NEGROS', 'CEBU'])
            ->assertSee($cebuForm->reference())
            ->assertDontSee($davaoForm->reference());

        // 5. Schedule of Fees: scoped index, update, area update, lookup, and export state
        $negrosFee = ModelFeeReference::query()->firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY 1.5 S CVT', 'region' => 'NEGROS'],
            ['lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 500, 'convenience_fee' => 60, 'lto_convenience_fee' => 60, 'is_custom_imported' => true]
        );
        $cebuFee = ModelFeeReference::query()->firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY 1.5 S CVT', 'region' => 'CEBU'],
            ['lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 500, 'convenience_fee' => 60, 'lto_convenience_fee' => 60, 'is_custom_imported' => true]
        );
        $davaoFee = ModelFeeReference::query()->firstOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY 1.5 S CVT', 'region' => 'DAVAO'],
            ['lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 500, 'convenience_fee' => 60, 'lto_convenience_fee' => 60, 'is_custom_imported' => true]
        );

        $this->actingAs($ltoAdmin)
            ->get(route('fees.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertViewHas('fees', function ($paginator) {
                return collect($paginator->items())->every(
                    fn ($row) => in_array(RfpRates::canonicalArea((string) $row->region), ['NEGROS', 'CEBU'], true)
                );
            });

        // Editing a CEBU fee row succeeds, DAVAO is forbidden
        $this->actingAs($ltoAdmin)
            ->put(route('fees.update', $cebuFee), [
                'channel' => 'lto',
                'lto_fee' => '7100.00',
                'pnp_fee' => '200.00',
                'misc_fee' => '500.00',
                'pnp_sop' => '0.00',
                'lto_sop' => '0.00',
                'lto_convenience_fee' => '60.00',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($ltoAdmin)
            ->put(route('fees.update', $davaoFee), [
                'channel' => 'lto',
                'lto_fee' => '7100.00',
                'pnp_fee' => '200.00',
                'misc_fee' => '500.00',
                'pnp_sop' => '0.00',
                'lto_sop' => '0.00',
                'lto_convenience_fee' => '60.00',
            ])
            ->assertForbidden();

        // Area preset update: CEBU succeeds, DAVAO forbidden
        $this->actingAs($ltoAdmin)
            ->patch(route('fees.area.update', ['area' => 'CEBU']), [
                'channel' => 'lto',
                'scope' => 'area',
                'pnp_fee' => '250.00',
                'misc_fee' => '600.00',
                'pnp_sop' => '0.00',
                'lto_sop' => '0.00',
                'lto_convenience_fee' => '60.00',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($ltoAdmin)
            ->patch(route('fees.area.update', ['area' => 'DAVAO']), [
                'channel' => 'lto',
                'scope' => 'area',
                'pnp_fee' => '250.00',
                'misc_fee' => '600.00',
            ])
            ->assertForbidden();

        // Fee lookup API: CEBU allowed, DAVAO forbidden
        $this->actingAs($ltoAdmin)
            ->getJson(route('fees.lookup', ['region' => 'CEBU', 'brand' => $cebuFee->brand, 'model' => $cebuFee->model]))
            ->assertOk()
            ->assertJson(['success' => true, 'area' => 'CEBU']);

        $this->actingAs($ltoAdmin)
            ->getJson(route('fees.lookup', ['region' => 'DAVAO', 'brand' => $davaoFee->brand, 'model' => $davaoFee->model]))
            ->assertForbidden();

        // Template export state scoped to ['NEGROS', 'CEBU']
        $exportState = app(FeeTemplateImportExportService::class)->buildSystemState(null, null, $ltoAdmin);
        $this->assertSame(['NEGROS', 'CEBU'], $exportState['areas']);
    }

    public function test_multi_area_central_admin_and_cnc_roles_see_all_accessible_areas_across_tabs(): void
    {
        $centralAdmin = User::factory()->create([
            'name' => 'Central Multi',
            'role' => User::ROLE_CENTRAL_ADMIN,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'status' => 'active',
        ]);
        $cnc = User::factory()->create([
            'name' => 'CNC Multi',
            'role' => User::ROLE_CNC,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'status' => 'active',
        ]);
        $cncStaff = User::factory()->create([
            'name' => 'CNC Staff Multi',
            'role' => User::ROLE_CNC_STAFF,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'status' => 'active',
        ]);
        $cebuLtoStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['CEBU'],
            'status' => 'active',
        ]);
        $davaoLtoStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['DAVAO'],
            'status' => 'active',
        ]);

        $negrosCash = $this->vehicle('NEGROS', 'CASH-NEG-001', ['transmittal_type' => 'CASH', 'outstanding_balance' => 0]);
        $cebuCash = $this->vehicle('CEBU', 'CASH-CEB-001', ['transmittal_type' => 'CASH', 'outstanding_balance' => 0]);
        $davaoCash = $this->vehicle('DAVAO', 'CASH-DVO-001', ['transmittal_type' => 'CASH', 'outstanding_balance' => 0]);
        $negrosDealerForm = $this->signedTransmittal($negrosCash, $cebuLtoStaff, CustomerTransmittal::TYPE_CASH);
        $cebuDealerForm = $this->signedTransmittal($cebuCash, $cebuLtoStaff, CustomerTransmittal::TYPE_CASH);
        $davaoDealerForm = $this->signedTransmittal($davaoCash, $davaoLtoStaff, CustomerTransmittal::TYPE_CASH);

        $negrosFin = $this->vehicle('NEGROS', 'FIN-NEG-001', [
            'financing_company' => 'BDO',
            'transmittal_type' => 'FINANCING',
            'outstanding_balance' => 50000,
            'has_original_cr' => true,
        ]);
        $cebuFin = $this->vehicle('CEBU', 'FIN-CEB-001', [
            'financing_company' => 'BPI',
            'transmittal_type' => 'FINANCING',
            'outstanding_balance' => 60000,
            'has_original_cr' => true,
        ]);
        $davaoFin = $this->vehicle('DAVAO', 'FIN-DVO-001', [
            'financing_company' => 'MBTC',
            'transmittal_type' => 'FINANCING',
            'outstanding_balance' => 70000,
            'has_original_cr' => true,
        ]);

        $negrosForm = $this->signedTransmittal($negrosFin, $cebuLtoStaff, CustomerTransmittal::TYPE_FINANCING);
        $cebuForm = $this->signedTransmittal($cebuFin, $cebuLtoStaff, CustomerTransmittal::TYPE_FINANCING);
        $davaoForm = $this->signedTransmittal($davaoFin, $davaoLtoStaff, CustomerTransmittal::TYPE_FINANCING);

        $cebuRfp = $this->rfp('CEBU', 'RFP-CEN-CEB-01', 'Hon CEB 10 031 26', $cebuLtoStaff, $cebuFin);
        $davaoRfp = $this->rfp('DAVAO', 'RFP-CEN-DVO-01', 'Hon DVO 10 032 26', $davaoLtoStaff, $davaoFin);

        // Central Admin: Dashboard, Vehicle Records, Dealer Transmittals, Timeline
        $this->actingAs($centralAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('totalUnits', 4)
            ->assertDontSee('FIN-DVO-001')
            ->assertDontSee('CASH-DVO-001');

        $this->actingAs($centralAdmin)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertSee('FIN-NEG-001')
            ->assertSee('FIN-CEB-001')
            ->assertSee('CASH-NEG-001')
            ->assertSee('CASH-CEB-001')
            ->assertDontSee('FIN-DVO-001')
            ->assertDontSee('CASH-DVO-001');

        $this->actingAs($centralAdmin)
            ->get(route('customer-transmittals.index', ['view' => 'forms']))
            ->assertOk()
            ->assertViewHas('areas', ['NEGROS', 'CEBU'])
            ->assertSee($negrosDealerForm->reference())
            ->assertSee($cebuDealerForm->reference())
            ->assertDontSee($davaoDealerForm->reference());

        $this->actingAs($centralAdmin)
            ->get(route('rfp.timeline'))
            ->assertOk()
            ->assertViewHas('timelineAreas', ['NEGROS', 'CEBU'])
            ->assertSee($cebuRfp->request_series_code)
            ->assertDontSee($davaoRfp->request_series_code);

        // CNC & CNC Staff: Dashboard, Vehicle Records, Transmittals, and bank transmittal confirmation
        foreach ([$cnc, $cncStaff] as $cncUser) {
            $this->actingAs($cncUser)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertViewHas('totalUnits', 2)
                ->assertDontSee('FIN-DVO-001');

            $this->actingAs($cncUser)
                ->get(route('lto.index'))
                ->assertOk()
                ->assertViewHas('regions', ['NEGROS', 'CEBU'])
                ->assertSee('FIN-NEG-001')
                ->assertSee('FIN-CEB-001')
                ->assertDontSee('FIN-DVO-001');

            $this->actingAs($cncUser)
                ->get(route('customer-transmittals.index', ['view' => 'forms']))
                ->assertOk()
                ->assertViewHas('areas', ['NEGROS', 'CEBU'])
                ->assertSee($negrosForm->reference())
                ->assertSee($cebuForm->reference())
                ->assertDontSee($davaoForm->reference());

            // Forbidden on DAVAO bank transmittal confirmation, allowed on CEBU
            $this->actingAs($cncUser)
                ->patchJson(route('lto.bank-transmittal.update', $davaoFin), ['completed' => true, 'confirmed' => true])
                ->assertNotFound();
        }

        $this->actingAs($cnc)
            ->patchJson(route('lto.bank-transmittal.update', $cebuFin), ['completed' => true, 'confirmed' => true])
            ->assertOk();
    }

    public function test_area_restricted_it_admin_is_scoped_across_operational_tabs(): void
    {
        $restrictedItAdmin = User::factory()->create([
            'name' => 'IT Admin Negros Cebu',
            'role' => User::ROLE_IT_ADMIN,
            'accessible_areas' => ['NEGROS', 'CEBU'],
            'branch' => 'Head Office',
            'status' => 'active',
        ]);
        $cebuStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['CEBU'],
            'status' => 'active',
        ]);
        $davaoStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['DAVAO'],
            'status' => 'active',
        ]);
        $ncrStaff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'accessible_areas' => ['NCR'],
            'status' => 'active',
        ]);

        $cebuVeh = $this->vehicle('CEBU', 'ITA-CEB-001', ['created_by' => $cebuStaff->id]);
        $negrosVeh = $this->vehicle('NEGROS', 'ITA-NEG-001', ['created_by' => $cebuStaff->id]);
        $davaoVeh = $this->vehicle('DAVAO', 'ITA-DVO-001', ['created_by' => $davaoStaff->id]);
        $cebuRfpVeh = $this->vehicle('CEBU', 'ITA-RFP-CEB-01', ['created_by' => $cebuStaff->id, 'status' => 'Under Registration']);
        $davaoRfpVeh = $this->vehicle('DAVAO', 'ITA-RFP-DVO-01', ['created_by' => $davaoStaff->id, 'status' => 'Under Registration']);
        $incomingCebuVeh = $this->vehicle('NCR', 'ITA-INC-CEB-001', [
            'created_by' => $ncrStaff->id,
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR',
            'transfer_to_area' => 'CEBU',
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $incomingCebuVeh->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $ncrStaff->id,
        ]);

        $cebuRfp = $this->rfp('CEBU', 'RFP-ITA-CEB-01', 'Hon CEB 10 041 26', $cebuStaff, $cebuRfpVeh);
        $davaoRfp = $this->rfp('DAVAO', 'RFP-ITA-DVO-01', 'Hon DVO 10 042 26', $davaoStaff, $davaoRfpVeh);

        Storage::disk('local')->put('reg/ita-davao-or.pdf', '%PDF-1.4 davao');
        $davaoItem = $davaoRfp->items()->sole();
        $davaoDoc = VehicleRegistrationDocument::create([
            'payment_request_item_id' => $davaoItem->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'original_name' => 'ita-davao-or.pdf',
            'disk' => 'local',
            'path' => 'reg/ita-davao-or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 14,
            'uploaded_by' => $davaoStaff->id,
        ]);

        $this->actingAs($restrictedItAdmin)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('regions', ['NEGROS', 'CEBU'])
            ->assertSee('ITA-CEB-001')
            ->assertSee('ITA-NEG-001')
            ->assertSee('ITA-INC-CEB-001')
            ->assertDontSee('ITA-DVO-001')
            ->assertViewHas('processors', function ($processors) use ($cebuStaff, $davaoStaff) {
                $ids = $processors->pluck('id')->all();

                return in_array($cebuStaff->id, $ids, true) && ! in_array($davaoStaff->id, $ids, true);
            });

        $this->actingAs($restrictedItAdmin)
            ->get(route('transfers.index', ['status' => 'available']))
            ->assertOk()
            ->assertSee('ITA-CEB-001')
            ->assertSee('ITA-NEG-001')
            ->assertDontSee('ITA-DVO-001');

        $this->actingAs($restrictedItAdmin)
            ->get(route('rfp.timeline'))
            ->assertOk()
            ->assertViewHas('timelineAreas', ['NEGROS', 'CEBU'])
            ->assertSee($cebuRfp->request_series_code)
            ->assertDontSee($davaoRfp->request_series_code);

        $this->actingAs($restrictedItAdmin)
            ->get(route('rfp.registration.download', [$davaoRfp, $davaoItem, $davaoDoc]))
            ->assertForbidden();
    }
}
