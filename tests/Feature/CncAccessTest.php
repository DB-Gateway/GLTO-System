<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CncAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cnc_has_only_viewing_permissions(): void
    {
        $cnc = $this->cnc(User::CNC_LUZON);

        $this->assertContains(User::ROLE_CNC, User::getRoles());
        $this->assertTrue($cnc->isCNC());
        $this->assertFalse($cnc->canProcessLTO());
        $this->assertFalse($cnc->canManageStaff());
        $this->assertFalse($cnc->canEditFees());
        $this->assertFalse(Gate::forUser($cnc)->allows('view-area-transfers'));
        $this->assertTrue(Gate::forUser($cnc)->allows('confirm-bank-transmittal'));
        foreach ([
            'administer-processing-records', 'create-payment-requests', 'manage-vehicle-records',
            'upload-registration-documents', 'upload-dealer-receipt-documents', 'delete-vehicle-records',
            'approve-payment-requests', 'mark-payment-requests-paid', 'finish-lto-requests',
            'transfer-area-requests', 'request-area-transfers', 'prepare-area-transfer-series',
            'cancel-area-transfers', 'review-registration-documents', 'manage-user-accounts',
            'view-fee-amounts', 'edit-fee-amounts', 'reset-lto-data',
        ] as $ability) {
            $this->assertFalse(Gate::forUser($cnc)->allows($ability), $ability);
        }
        $cnc->status = 'inactive';
        $this->assertFalse(Gate::forUser($cnc)->allows('confirm-bank-transmittal'));
    }

    public function test_each_cnc_account_reviews_only_its_areas_across_dashboard_tables_search_and_request_details(): void
    {
        $luzon = $this->cnc(User::CNC_LUZON);
        $vismin = $this->cnc(User::CNC_VISMIN);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'DAVAO']);
        $manila = $this->vehicle('NCR', 'CNC-MANILA');
        $davao = $this->vehicle('DAVAO', 'CNC-DAVAO');
        $manilaRequest = $this->rfp('NCR', 'RFP-CNC-MANILA', $staff, $manila);
        $davaoRequest = $this->rfp('DVO', 'RFP-CNC-DAVAO', $staff, $davao);
        $mixedRequest = $this->rfp('NCR', 'RFP-CNC-MIXED', $staff, $manila, $davao);
        $transfer = AreaTransferRequest::create([
            'target_type' => 'vehicle', 'lto_record_id' => $davao->id, 'vehicle_id' => $davao->id,
            'from_area' => 'DAVAO', 'to_area' => 'CEBU', 'requested_by' => $staff->id,
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);

        foreach ([
            [$luzon, $manila, $davao, $manilaRequest, $davaoRequest],
            [$vismin, $davao, $manila, $davaoRequest, $manilaRequest],
        ] as [$cnc, $local, $foreign, $localRequest, $foreignRequest]) {
            $this->actingAs($cnc)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 1)
                ->assertViewHas('incomingTransferCount', 0)
                ->assertSee($local->cs_no)
                ->assertDontSee($foreign->cs_no);
            $this->get(route('lto.index'))->assertOk()->assertViewHas('regions', $cnc->cncAreas())
                ->assertSee($local->cs_no)->assertDontSee($foreign->cs_no);
            $this->get(route('lto.index', ['area' => $foreign->region]))->assertOk()->assertDontSee($foreign->cs_no);
            $this->getJson(route('lto.search', ['search' => $local->cs_no]))->assertOk()->assertJsonCount(1, 'vehicles');
            $this->getJson(route('lto.search', ['search' => $foreign->cs_no]))->assertOk()
                ->assertExactJson(['vehicles' => [], 'requests' => [], 'files' => []]);
            $this->get(route('lto.show', $local))->assertOk()->assertSee($local->customer)
                ->assertDontSee($foreign->customer)->assertDontSee($mixedRequest->rfp_number);
            $this->get(route('lto.show', $foreign))->assertNotFound();
            $this->followingRedirects()->get(route('rfp.show', $localRequest))->assertOk()->assertSee($local->customer);
            $this->get(route('rfp.show', $foreignRequest))->assertForbidden();
            $this->get(route('rfp.show', $mixedRequest))->assertForbidden();
            $this->getJson(route('rfp.activity', $foreignRequest))->assertForbidden();
            $this->getJson(route('registration.cancelled-history.index'))->assertForbidden();
            $this->get(route('transfers.index'))->assertForbidden();
            $this->get(route('transfers.show', $transfer))->assertForbidden();
        }
    }

    public function test_cnc_area_groups_use_processing_areas_and_recognize_legacy_aliases(): void
    {
        $workflow = app(LtoRequestWorkflow::class);
        $luzon = $this->cnc(User::CNC_LUZON);
        $vismin = $this->cnc(User::CNC_VISMIN);
        $unassigned = $this->cnc(null);

        $luzonIds = collect(['NCR', 'SL', 'NL', 'PAL', 'sabela', ' CAM SUR '])
            ->map(fn (string $area, int $index) => $this->vehicle($area, 'CNC-LUZON-'.$index)->id)->all();
        $visminIds = collect(['NEG', 'CDO', 'DVO', 'CEB'])
            ->map(fn (string $area, int $index) => $this->vehicle($area, 'CNC-VISMIN-'.$index)->id)->all();
        $this->vehicle('UNRECOGNIZED', 'CNC-UNKNOWN');

        $this->assertEqualsCanonicalizing($luzonIds, $workflow->visibleRecords($luzon)->pluck('id')->all());
        $this->assertEqualsCanonicalizing($visminIds, $workflow->visibleRecords($vismin)->pluck('id')->all());
        $this->assertSame(0, $workflow->visibleRecords($unassigned)->count());
        $this->actingAs($unassigned)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 0);

        $transferred = LtoRecord::findOrFail($luzonIds[0]);
        $transferred->update(['region' => 'CEBU']);
        $this->assertFalse($workflow->visibleRecords($luzon)->whereKey($transferred->id)->exists());
        $this->assertTrue($workflow->visibleRecords($vismin)->whereKey($transferred->id)->exists());
    }

    public function test_cnc_can_view_and_confirm_only_bank_transmittals_for_its_processing_areas(): void
    {
        Storage::fake('registration_documents');
        $luzon = $this->cnc(User::CNC_LUZON);
        $vismin = $this->cnc(User::CNC_VISMIN);
        $manila = $this->vehicle('NCR', 'CNC-LUZON-BANK');
        $cebu = $this->vehicle('CEBU', 'CNC-VISMIN-BANK');
        $manilaForm = $this->signedTransmittal($manila);
        $cebuForm = $this->signedTransmittal($cebu);
        $bankConfirmation = ['completed' => true, 'confirmed' => true];

        foreach ([
            [$luzon, $manila, $cebu, $manilaForm, $cebuForm],
            [$vismin, $cebu, $manila, $cebuForm, $manilaForm],
        ] as [$cnc, $local, $foreign, $localForm, $foreignForm]) {
            $this->actingAs($cnc)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
                ->assertSee($localForm->reference())->assertDontSee($foreignForm->reference());
            $this->followingRedirects()->get(route('customer-transmittals.show', $localForm))->assertOk();
            $this->get(route('customer-transmittals.show', $foreignForm))->assertNotFound();
            $this->get(route('customer-transmittals.preview', $localForm))->assertOk();
            $this->get(route('customer-transmittals.preview', $foreignForm))->assertNotFound();
            $this->patchJson(route('lto.bank-transmittal.update', $foreign), $bankConfirmation)->assertNotFound();
            $this->patchJson(route('customer-transmittals.bank-transmittal.batch'), $bankConfirmation + [
                'record_ids' => [$local->id, $foreign->id],
            ])->assertNotFound();
            $this->assertNull($local->fresh()->bank_transmittal_completed_at);
            $this->patchJson(route('lto.bank-transmittal.update', $local), $bankConfirmation)->assertOk();
            $this->assertEquals($cnc->id, $local->fresh()->bank_transmittal_completed_by);
        }
    }

    public function test_cnc_cannot_open_a_signed_form_shared_by_vehicles_from_both_groups(): void
    {
        $manila = $this->vehicle('NCR', 'CNC-LUZON-SHARED');
        $cebu = $this->vehicle('CEBU', 'CNC-VISMIN-SHARED');
        $form = $this->signedTransmittal($manila);
        $form->update(['records_count' => 2, 'original_name' => 'shared-form.pdf']);
        $cebu->update([
            'customer_transmittal_id' => $form->id, 'status' => 'Registered',
            'outstanding_balance' => 10000, 'has_original_cr' => true,
        ]);

        foreach ([User::CNC_LUZON => $manila, User::CNC_VISMIN => $cebu] as $group => $record) {
            $this->actingAs($this->cnc($group))->get(route('lto.show', $record))->assertOk()
                ->assertSee($record->cs_no)->assertDontSee('shared-form.pdf');
            $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
                ->assertDontSee($form->reference());
            $this->get(route('customer-transmittals.preview', $form))->assertNotFound();
        }
    }

    public function test_cnc_cannot_submit_transfer_actions_or_spoof_an_operational_role(): void
    {
        $cnc = $this->cnc(User::CNC_VISMIN);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'DAVAO']);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'CNC CUSTOMER', 'cs_no' => 'CNC-LOCKED',
            'branch' => 'HONDA CARS DAVAO', 'region' => 'DAVAO', 'status' => 'For Request',
        ]);
        $transfer = AreaTransferRequest::create([
            'target_type' => 'vehicle', 'lto_record_id' => $record->id, 'vehicle_id' => $record->id,
            'from_area' => 'DAVAO', 'to_area' => 'CEBU', 'requested_by' => $staff->id,
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
        ]);
        $before = $transfer->fresh()->getRawOriginal();
        $recordBefore = $record->fresh()->getRawOriginal();
        $this->actingAs($cnc);
        foreach ([
            ['POST', 'transfers.store', []],
            ['POST', 'transfers.accept', $transfer], ['POST', 'transfers.reject', $transfer],
            ['POST', 'transfers.cancel', $transfer], ['POST', 'transfers.assign', $transfer],
            ['POST', 'transfers.assignment.undo', $transfer], ['POST', 'transfers.admin.undo', $transfer],
            ['POST', 'lto.receipt-documents.upload', $record],
            ['POST', 'lto.imported-registration.upload', $record],
            ['POST', 'lto.imported-timeline.undo', $record],
        ] as [$method, $name, $parameters]) {
            $this->call($method, route($name, $parameters), [
                'role' => User::ROLE_IT_ADMIN, 'status' => 'Accepted', 'assigned_to' => $cnc->id,
            ])->assertForbidden();
        }
        $this->get(route('transfers.suggest-series'))->assertForbidden();
        $this->post(route('transfers.check-series'))->assertForbidden();
        $this->assertSame($before, $transfer->fresh()->getRawOriginal());
        $this->assertSame($recordBefore, $record->fresh()->getRawOriginal());
        $this->assertDatabaseEmpty('dealer_receipt_documents');
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame(User::ROLE_CNC, $cnc->fresh()->role);
    }

    public function test_cnc_can_sign_in_and_change_its_required_temporary_password(): void
    {
        $cnc = User::factory()->create([
            'username' => 'cnc', 'role' => User::ROLE_CNC, 'region' => User::CNC_LUZON, 'must_change_password' => true,
        ]);
        $this->post('/login', ['login' => 'cnc', 'password' => 'password'])
            ->assertRedirect(route('password.change'));
        $this->get(route('dashboard'))->assertRedirect(route('password.change'));
        $this->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'updated-cnc-password',
            'password_confirmation' => 'updated-cnc-password', 'role' => User::ROLE_IT_ADMIN,
        ])->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertFalse($cnc->fresh()->must_change_password);
        $this->assertTrue(Hash::check('updated-cnc-password', $cnc->fresh()->password));
        $this->assertSame(User::ROLE_CNC, $cnc->fresh()->role);
        $this->get(route('dashboard'))->assertOk();
    }

    private function cnc(?string $region): User
    {
        return User::factory()->create(['role' => User::ROLE_CNC, 'region' => $region]);
    }

    private function vehicle(string $region, string $csNo): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => $csNo.' CUSTOMER', 'cs_no' => $csNo,
            'branch' => 'HONDA CARS '.$region, 'region' => $region,
            'status' => 'For Request', 'yana_status' => 'For Request', 'outstanding_balance' => 10000,
        ]);
    }

    private function rfp(string $region, string $number, User $staff, LtoRecord ...$records): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => $number, 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => $region, 'payment_mode' => 'Check',
            'requested_date' => '2026-11-04', 'total_amount' => 800,
            'amount_in_words' => 'EIGHT HUNDRED PESOS ONLY', 'status' => 'Approved', 'requested_by' => $staff->id,
        ]);
        foreach ($records as $record) {
            $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => 800]);
        }

        return $rfp;
    }

    private function signedTransmittal(LtoRecord $record): CustomerTransmittal
    {
        $path = 'signed-'.$record->id.'.pdf';
        Storage::disk('registration_documents')->put($path, '%PDF-1.4 signed');
        $form = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_FINANCING, 'status' => 'Transmitted', 'records_count' => 1,
            'vehicles' => [], 'transmitted_at' => now(), 'disk' => 'registration_documents', 'path' => $path,
            'original_name' => $path, 'mime_type' => 'application/pdf', 'prepared_by_name' => 'LTO Staff',
        ]);
        $record->update([
            'status' => 'Registered', 'outstanding_balance' => 10000, 'has_original_cr' => true,
            'customer_transmittal_id' => $form->id,
        ]);

        return $form;
    }
}
