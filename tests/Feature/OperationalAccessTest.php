<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationalAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
    }

    #[DataProvider('sharedViewers')]
    public function test_every_signed_in_role_can_view_shared_tabs_and_export_the_visible_vehicle_list(
        string $role,
        string $status,
    ): void {
        $user = $this->user($role, $status);
        $record = $this->record();
        $rfp = $this->paymentRequest($record);
        $this->actingAs($user);

        foreach (['dashboard', 'lto.index', 'rfp.index', 'profile.edit'] as $routeName) {
            $this->followingRedirects()->get(route($routeName))->assertOk();
        }
        $this->get(route('lto.show', $record))->assertOk();
        $this->get(route('rfp.show', $rfp))->assertOk();
        $this->get(route('rfp.print', $rfp))->assertOk();
        $this->get(route('rfp.export', $rfp))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertExcelContains($record);
    }

    public static function sharedViewers(): array
    {
        return [
            'IT administrator' => [User::ROLE_IT_ADMIN, 'active'],
            'LTO admin' => [User::ROLE_LTO_ADMIN, 'active'],
            'LTO supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active'],
            'LTO staff' => [User::ROLE_LTO_STAFF, 'active'],
            'dealer' => [User::ROLE_DEALERS, 'active'],
            'GM' => [User::ROLE_GM, 'active'],
            'CNC' => [User::ROLE_CNC, 'active'],
            'unassigned role' => ['Viewer', 'active'],
            'inactive staff' => [User::ROLE_LTO_STAFF, 'inactive'],
        ];
    }

    #[DataProvider('readOnlyActors')]
    public function test_view_only_and_inactive_accounts_cannot_reach_any_mutation(
        string $role,
        string $status,
    ): void {
        $actor = $this->user($role, $status);
        $target = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record();
        $before = $record->fresh()->getRawOriginal();
        $rfp = $this->paymentRequest($record);
        $item = $rfp->items()->sole();
        $fee = $this->fee();
        $this->actingAs($actor);

        foreach ([
            route('lto.create'), route('lto.edit', $record), route('lto.template'), route('lto.import.review'),
            route('rfp.create', ['record_ids' => [$record->id]]), route('rfp.import'),
            route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR']),
            route('users.index'), route('admin.lto-data-reset.index'),
        ] as $url) {
            $this->get($url)->assertForbidden();
        }

        foreach ([
            ['POST', route('lto.store')],
            ['PUT', route('lto.update', $record)],
            ['POST', route('lto.import')],
            ['POST', route('lto.import.confirm')],
            ['POST', route('lto.import.cancel')],
            ['DELETE', route('lto.destroy', $record)],
            ['POST', route('lto.assign')],
            ['PATCH', route('lto.status', $record)],
            ['POST', route('rfp.store')],
            ['POST', route('rfp.draft.preview')],
            ['POST', route('rfp.import.preview')],
            ['POST', route('rfp.import.store')],
            ['POST', route('rfp.approve', $rfp)],
            ['POST', route('rfp.reject', $rfp)],
            ['POST', route('rfp.batch.approve')],
            ['POST', route('rfp.batch.reject')],
            ['POST', route('rfp.paid', $rfp)],
            ['POST', route('rfp.short-payment-decision', $rfp)],
            ['POST', route('rfp.finish', $rfp)],
            ['POST', route('rfp.registration.upload', [$rfp, $item])],
            ['POST', route('rfp.registration.verify', [$rfp, $item])],
            ['POST', route('rfp.registration.close', $rfp)],
            ['POST', route('fees.store')],
            ['PATCH', route('fees.area.update', 'NCR')],
            ['PUT', route('fees.update', $fee)],
            ['DELETE', route('fees.destroy', $fee)],
            ['POST', route('users.store')],
            ['PUT', route('users.update', $target)],
            ['DELETE', route('users.destroy', $target)],
            ['PUT', route('users.password.reset', $target)],
            ['DELETE', route('admin.lto-data-reset.destroy')],
        ] as [$method, $url]) {
            $this->call($method, $url, $this->forgedPayload($record))->assertForbidden();
        }

        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->fresh()->status);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame('7870.00', $fee->fresh()->total_fee);
        $this->assertSame(User::ROLE_LTO_STAFF, $target->fresh()->role);
    }

    public static function readOnlyActors(): array
    {
        return [
            'CNC' => [User::ROLE_CNC, 'active'],
            'unassigned role' => ['Viewer', 'active'],
            'inactive IT administrator' => [User::ROLE_IT_ADMIN, 'inactive'],
            'inactive LTO admin' => [User::ROLE_LTO_ADMIN, 'inactive'],
            'inactive LTO supervisor' => [User::ROLE_LTO_SUPERVISOR, 'inactive'],
            'inactive LTO staff' => [User::ROLE_LTO_STAFF, 'inactive'],
            'inactive dealer' => [User::ROLE_DEALERS, 'inactive'],
            'staff without a status' => [User::ROLE_LTO_STAFF, ''],
            'inactive GM' => [User::ROLE_GM, 'inactive'],
        ];
    }

    #[DataProvider('nonStaffOperationalActors')]
    public function test_active_non_staff_roles_cannot_encode_import_request_or_upload(string $role): void
    {
        $actor = $this->user($role);
        $record = $this->record();
        $before = $record->fresh()->getRawOriginal();
        $rfp = $this->paymentRequest($record, ['status' => 'Approved']);
        $item = $rfp->items()->sole();
        $this->actingAs($actor);

        foreach ([
            route('lto.create'), route('lto.edit', $record), route('lto.template'), route('lto.import.review'),
            route('rfp.create', ['record_ids' => [$record->id]]), route('rfp.import'),
            route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR']),
        ] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach ([
            ['POST', route('lto.store')], ['PUT', route('lto.update', $record)],
            ['POST', route('lto.import')], ['POST', route('lto.import.confirm')], ['POST', route('lto.import.cancel')],
            ['POST', route('lto.assign')], ['PATCH', route('lto.status', $record)],
            ['POST', route('rfp.store')], ['POST', route('rfp.import.preview')], ['POST', route('rfp.import.store')],
            ['POST', route('rfp.registration.upload', [$rfp, $item])],
        ] as [$method, $url]) {
            $this->call($method, $url, $this->forgedPayload($record))->assertForbidden();
        }

        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public static function nonStaffOperationalActors(): array
    {
        return [
            'IT administrator' => [User::ROLE_IT_ADMIN],
            'LTO admin' => [User::ROLE_LTO_ADMIN],
            'dealer' => [User::ROLE_DEALERS],
            'GM' => [User::ROLE_GM],
        ];
    }

    public function test_active_lto_staff_can_encode_import_request_and_upload_attachments(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record();
        $approved = $this->paymentRequest($record, ['status' => 'Approved']);
        $approvedItem = $approved->items()->sole();
        $this->actingAs($staff);

        $this->get(route('dashboard'))->assertOk()->assertSee('Add Vehicle(s)');
        $ltoIndex = $this->get(route('lto.index'))->assertOk()
            ->assertSee('Import Excel (.xlsx)')->assertSee('New Entry')->assertSee('data-vehicle-rfp-proceed', false)->assertDontSee('unified-row-dropdown', false)
            ->assertDontSee('+ New RFP')->assertDontSee('+ Short payment RFP');
        $this->assertSame(1, $this->document($ltoIndex->getContent())
            ->query('//input[@name="record_ids[]" and @value="'.$record->id.'" and @disabled]')->length);
        $this->get(route('lto.create'))->assertOk();
        $this->get(route('lto.edit', $record))->assertOk();
        $this->get(route('lto.template'))->assertOk()->assertDownload('GLS_Proposed_Template.xlsx');
        $this->get(route('lto.import.review'))->assertRedirect(route('lto.index'));

        $this->post(route('lto.store'), [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY S', 'customer' => 'New Vehicle Customer',
            'cs_no' => 'STAFF-ENCODE-001', 'yana_status' => 'For Request',
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->put(route('lto.update', $record), [
            'brand' => $record->brand, 'branch' => $record->branch, 'region' => $record->region, 'model' => 'CITY RS', 'customer' => $record->customer,
            'cs_no' => $record->cs_no, 'yana_status' => 'For Request',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('lto.import'))->assertSessionHas('vehicle_import_errors');
        $this->post(route('lto.import.confirm'))->assertSessionHas('vehicle_import_errors');
        $this->post(route('lto.import.cancel'))->assertSessionHasErrors('token');

        $rfpIndex = $this->followingRedirects()->get(route('rfp.index'))->assertOk()
            ->assertSee('Import Excel (.xlsx)')->assertSee('data-vehicle-rfp-proceed', false)->assertDontSee('data-compose-request', false);
        $this->get(route('lto.index', ['scope' => 'requests']))->assertOk()->assertSee('New Entry')->assertDontSee('+ New RFP');
        $encodedRecord = LtoRecord::where('cs_no', 'STAFF-ENCODE-001')->sole();
        $this->assertSame(1, $this->document($rfpIndex->getContent())
            ->query('//input[@name="record_ids[]" and @value="'.$encodedRecord->id.'"]')->length);
        $this->assertSame(1, $this->document($rfpIndex->getContent())
            ->query('//input[@name="record_ids[]" and @value="'.$record->id.'"]')->length);
        $this->get(route('rfp.create', ['record_ids' => [$record->id]]))->assertOk();
        $this->get(route('rfp.import'))->assertOk();
        $this->get(route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR']))
            ->assertOk()->assertJsonStructure(['request_series_code']);
        $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('invalid.pdf', 'invalid'),
        ])->assertSessionHasErrors('pdf_file');

        $this->get(route('rfp.show', $approved))->assertOk()->assertSee('Upload documents for vehicle 1');
        $this->post(route('rfp.registration.upload', [$approved, $approvedItem]), [
            'official_receipt' => $this->pdf('staff-receipt.pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('vehicle_registration_documents', [
            'payment_request_item_id' => $approvedItem->id,
            'document_type' => 'official_receipt',
            'uploaded_by' => $staff->id,
        ]);

        $requestRecord = $this->record(['cs_no' => 'STAFF-RFP-001']);
        $this->post(route('rfp.store'), $this->requestPayload($requestRecord))
            ->assertRedirect()->assertSessionHasNoErrors();
        $created = PaymentRequest::latest('id')->firstOrFail();
        $this->assertSame($staff->id, $created->requested_by);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $created->status);

        $this->post(route('rfp.import.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'items' => [['item_description' => 'Imported registration fees', 'amount' => '800.00']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_requests', 3);
    }

    public function test_lto_staff_cannot_approve_delete_administer_review_or_use_legacy_processing_writes(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $target = $this->user(User::ROLE_DEALERS);
        $record = $this->record();
        $rfp = $this->paymentRequest($record);
        $item = $rfp->items()->sole();
        $fee = $this->fee();
        $this->actingAs($staff);

        foreach ([route('users.index'), route('admin.lto-data-reset.index')] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach ([
            ['DELETE', route('lto.destroy', $record)],
            ['POST', route('lto.assign')], ['PATCH', route('lto.status', $record)],
            ['POST', route('rfp.approve', $rfp)],
            ['POST', route('fees.store')], ['PATCH', route('fees.area.update', 'NCR')],
            ['PUT', route('fees.update', $fee)], ['DELETE', route('fees.destroy', $fee)],
            ['POST', route('users.store')], ['PUT', route('users.update', $target)],
            ['DELETE', route('users.destroy', $target)], ['DELETE', route('admin.lto-data-reset.destroy')],
        ] as [$method, $url]) {
            $this->call($method, $url, $this->forgedPayload($record))->assertForbidden();
        }

        $this->assertDatabaseHas('lto_records', ['id' => $record->id]);
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $rfp->fresh()->status);
        $this->assertSame('7870.00', $fee->fresh()->total_fee);
        $this->assertSame(User::ROLE_DEALERS, $target->fresh()->role);
    }

    public function test_supervisor_can_review_close_upload_and_process_vehicles(): void
    {
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);
        $record = $this->record();
        $rfp = $this->paymentRequest($record, ['status' => 'Approved']);
        $item = $rfp->items()->sole();
        $this->actingAs($supervisor);

        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('supervisor.pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('vehicle_registration_documents', [
            'payment_request_item_id' => $item->id,
            'document_type' => 'official_receipt',
            'uploaded_by' => $supervisor->id,
        ]);

        $this->patch(route('lto.status', $record), ['status' => 'Encoded'])->assertForbidden();
        $this->post(route('lto.assign'), [
            'record_ids' => [$record->id], 'processor_name' => 'Forged', 'processor_type' => 'in_house',
        ])->assertForbidden();
    }

    public function test_lto_staff_can_request_area_transfers_for_their_own_vehicles(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record(['created_by' => $staff->id]);
        $this->actingAs($staff);

        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle',
            'target_id' => $record->id,
            'to_area' => 'CEBU',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('area_transfer_requests', [
            'lto_record_id' => $record->id, 'requested_by' => $staff->id, 'to_area' => 'CEBU',
        ]);
    }

    #[DataProvider('administrativeOperators')]
    public function test_active_administrators_and_supervisors_keep_approval_and_deletion_with_admin_only_user_management(string $role): void
    {
        $operator = $this->user($role);
        $record = $this->record();
        $rfp = $this->paymentRequest($record, ['status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $this->actingAs($operator);

        $this->get(route('users.index'))->assertStatus($operator->isITAdmin() ? 200 : 403);
        $this->get(route('rfp.show', $rfp))->assertOk();
        $this->post(route('rfp.approve', $rfp))->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertSame($operator->id, $rfp->fresh()->approved_by);
        $this->delete(route('lto.destroy', $record))->assertRedirect(route('lto.index'));
        $this->assertDatabaseMissing('lto_records', ['id' => $record->id]);
        $this->assertDatabaseHas('payment_requests', ['id' => $rfp->id, 'status' => 'Approved']);
    }

    public static function administrativeOperators(): array
    {
        return [
            'IT administrator' => [User::ROLE_IT_ADMIN],
            'LTO supervisor' => [User::ROLE_LTO_SUPERVISOR],
        ];
    }

    #[DataProvider('dealerRoles')]
    public function test_dealers_have_view_and_export_access_without_operational_controls(string $role): void
    {
        $user = $this->user($role);
        $record = $this->record();
        $rfp = $this->paymentRequest($record, ['status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $this->actingAs($user);

        $this->get(route('dashboard'))->assertOk()->assertDontSee('Add Vehicle(s)');
        $this->get(route('lto.index'))->assertOk()
            ->assertSee('Export')->assertDontSee('Download the Proposed template')
            ->assertDontSee('Import Excel (.xlsx)')->assertDontSee('Add Vehicle')->assertDontSee('Proceed to RFP');
        $this->followingRedirects()->get(route('rfp.index'))->assertOk()
            ->assertDontSee('Import PDF')->assertDontSee('+ New RFP')->assertDontSee('Proceed to RFP');
        $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertDontSee('Upload documents for vehicle')->assertDontSee('Approve payment')
            ->assertDontSee('Verify OR and CR')->assertDontSee('Confirm and close request');
        $this->assertFalse($user->canProcessLTO());
        $this->assertFalse($rfp->canBeMarkedPaidBy($user));
        $this->get(route('fees.index'))->assertStatus($role === User::ROLE_LTO_ADMIN ? 200 : 403);
        foreach (['transfers.index', 'transfers.suggest-series'] as $route) {
            $this->get(route($route))->assertForbidden();
        }

        foreach (['Approved', 'Processing', 'To be verified', 'Closed', 'Finished'] as $status) {
            $rfp->update(['status' => $status]);
            $this->assertFalse($rfp->canBeMarkedPaidBy($user));
            foreach (['lto.index', 'rfp.index', 'rfp.timeline', 'rfp.show'] as $route) {
                $response = $this->followingRedirects()->get(route($route, $route === 'rfp.show' ? $rfp : []))->assertOk();
                $document = $this->document($response->getContent());
                // Only account logout and read-only table export may submit POST forms.
                $this->assertSame(0, $document->query(
                    '//form[translate(@method, "POST", "post")="post" and @action!="'.route('logout').'" and @action!="'.route('lto.export.table').'"]'
                )->length, $route.' / '.$status);
                if ($role === User::ROLE_LTO_ADMIN) {
                    $response->assertSee('ADMINISTRATION')->assertSee('LTO / PNP / MISC Rates');
                } else {
                    $response->assertDontSee('ADMINISTRATION')->assertDontSee('LTO / PNP / MISC Rates')
                        ->assertDontSee('Area Transfers');
                }
            }
        }
    }

    public static function dealerRoles(): array
    {
        return [
            'dealer' => [User::ROLE_DEALERS],
            'LTO admin' => [User::ROLE_LTO_ADMIN],
        ];
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => $status, 'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'Permissions Customer', 'cs_no' => (string) Str::uuid(),
            'status' => 'Encoded', 'yana_status' => 'For Request',
        ], $overrides));
    }

    private function paymentRequest(LtoRecord $record, array $overrides = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'RFP-'.Str::upper(Str::random(10)),
            'request_series_code' => 'Hon NCR 10 '.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT).' 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_date' => '2026-10-16', 'total_amount' => '800.00', 'status' => PaymentRequest::STATUS_FOR_APPROVAL,
        ], $overrides));
        $rfp->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => '800.00',
        ]);

        return $rfp;
    }

    private function fee(): ModelFeeReference
    {
        return ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR',
            'lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 670,
        ]);
    }

    private function requestPayload(LtoRecord $record): array
    {
        return [
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id],
        ];
    }

    private function forgedPayload(LtoRecord $record): array
    {
        return $this->requestPayload($record) + [
            'role' => User::ROLE_IT_ADMIN, 'status' => 'Closed', 'branch' => 'Gateway NCR',
            'model' => 'Forged model', 'customer' => 'Forged customer', 'cs_no' => 'FORGED',
            'processor_name' => 'Forged processor', 'processor_type' => 'in_house',
            'review_notes' => 'Forged review', 'lto_fee' => 1, 'pnp_fee' => 1, 'misc_fee' => 1,
        ];
    }

    private function pdf(string $name = 'receipt.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    private function assertExcelContains(LtoRecord $record): void
    {
        $response = $this->get(route('lto.export'))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'permissions-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            try {
                $this->assertSame($record->cs_no, $book->getActiveSheet()->getCell('F2')->getValue());
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }
}
