<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Models\VehicleImportDraft;
use App\Models\VehicleRegistrationDocument;
use App\Models\WebPushSubscription;
use App\Services\ResetLtoData;
use App\Services\RfpRates;
use App\Services\RfpSeries;
use App\Services\RegistrationDocumentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoDataResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('registration_documents');
    }

    public function test_guests_cannot_view_or_execute_the_reset(): void
    {
        $this->createLtoData();

        $this->get(route('admin.lto-data-reset.index'))->assertRedirect(route('login'));
        $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
    }

    #[DataProvider('unauthorizedUsers')]
    public function test_other_roles_and_inactive_administrators_cannot_reset_data(string $role, string $status): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => $status]);
        $this->createLtoData($user);

        $this->actingAs($user);
        if ($status === 'inactive') {
            $this->get(route('admin.lto-data-reset.index'))->assertRedirect(route('login'));
            $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())->assertRedirect(route('login'));
            $this->get(route('dashboard'))->assertRedirect(route('login'));
        } else {
            $this->get(route('admin.lto-data-reset.index'))->assertForbidden();
            $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())->assertForbidden();
            $this->get(route('dashboard'))->assertOk()->assertDontSee(route('admin.lto-data-reset.index'));
        }

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseEmpty('lto_reference_options');
    }

    public static function unauthorizedUsers(): array
    {
        return [
            'supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active'],
            'staff' => [User::ROLE_LTO_STAFF, 'active'],
            'dealer' => [User::ROLE_DEALERS, 'active'],
            'inactive administrator' => [User::ROLE_IT_ADMIN, 'inactive'],
        ];
    }

    public function test_administrator_can_review_the_scope_without_deleting_anything(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);

        $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))
            ->assertOk()->assertSee('Information kept')
            ->assertSee('All user accounts')->assertSee('RESET LTO DATA')
            ->assertViewHas('counts', [
                'LTO processing records' => 2,
                'Saved import drafts' => 0,
                'Payment requests (RFP)' => 2,
                'Payment request items' => 1,
                'Registration documents' => 0,
                'Timeline transfer history' => 0,
                'LTO notifications' => 0,
                'RFP number sequences' => 0,
                'Activity logs' => 0,
            ]);

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
    }

    #[DataProvider('invalidConfirmations')]
    public function test_reset_requires_the_current_password_and_exact_confirmation(array $payload, array $errors): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);

        $this->actingAs($admin)->from(route('admin.lto-data-reset.index'))
            ->delete(route('admin.lto-data-reset.destroy'), $payload)
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHasErrors($errors)->assertSessionMissing('_old_input.password');

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseEmpty('lto_reference_options');
    }

    public static function invalidConfirmations(): array
    {
        return [
            'missing both' => [[], ['password', 'confirmation']],
            'wrong password' => [['password' => 'incorrect', 'confirmation' => 'RESET LTO DATA'], ['password']],
            'missing password' => [['confirmation' => 'RESET LTO DATA'], ['password']],
            'wrong phrase' => [['password' => 'password', 'confirmation' => 'RESET DATABASE'], ['confirmation']],
            'wrong case' => [['password' => 'password', 'confirmation' => 'reset lto data'], ['confirmation']],
            'missing phrase' => [['password' => 'password'], ['confirmation']],
        ];
    }

    public function test_administrator_can_choose_specific_reset_targets(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))
            ->assertOk()
            ->assertSee('All operational LTO data')
            ->assertSee('Vehicle and customer processing records')
            ->assertSee('Saved import drafts')
            ->assertSee('RFP number sequences')
            ->assertSee('name="reset_targets[]"', false)
            ->assertSee('value="all"', false)
            ->assertSee('LTO notifications')
            ->assertSee('Activity logs')
            ->assertSee('Request numbering and database IDs');
    }

    public function test_activity_log_target_clears_logs_without_clearing_operational_records(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        UserActivityLog::create([
            'user_id' => $admin->id,
            'user_name' => $admin->name,
            'user_role' => $admin->role,
            'module' => 'RFP',
            'action' => 'rfp.created',
            'description' => 'Created test request.',
            'is_undoable' => false,
        ]);

        $this->assertDatabaseCount('user_activity_logs', 1);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), [
            ...$this->confirmation(),
            'reset_targets' => [ResetLtoData::TARGET_ACTIVITY_LOGS],
        ])->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Activity logs'));

        $this->assertDatabaseEmpty('user_activity_logs');
        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
    }

    #[DataProvider('notificationTargets')]
    public function test_reset_clears_read_and_unread_notifications_for_all_users(string $target): void
    {
        $admin = $this->administrator();
        $staff = User::factory()->create();
        $this->createLtoData($admin);
        $rfp = PaymentRequest::firstOrFail();
        UserActivityLog::create([
            'user_id' => $admin->id,
            'user_name' => $admin->name,
            'user_role' => $admin->role,
            'module' => 'RFP',
            'action' => 'rfp.created',
            'description' => 'Created test request.',
            'is_undoable' => false,
        ]);
        foreach ([$admin, $staff] as $recipient) {
            DB::table('lto_notifications')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $recipient->id, 'payment_request_id' => $rfp->id,
                'account_scope' => 'test', 'region' => 'NCR', 'kind' => 'new_request',
                'title' => 'Payment request', 'message' => 'Ready for approval',
                'read_at' => $recipient->is($admin) ? now() : null,
            ]);
        }
        $device = WebPushSubscription::create([
            'user_id' => $staff->id, 'endpoint_hash' => hash('sha256', 'endpoint'),
            'endpoint' => 'https://example.test/device', 'public_key' => 'test', 'auth_token' => 'test',
            'device_token_hash' => hash('sha256', 'device'),
        ]);
        $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))
            ->assertViewHas('counts', fn ($counts) => $counts['LTO notifications'] === 2);

        $this->delete(route('admin.lto-data-reset.destroy'), [...$this->confirmation(), 'reset_targets' => [$target]])
            ->assertSessionHas('success', fn ($message) => str_contains($message, $target === ResetLtoData::TARGET_ALL ? '2 notifications' : 'LTO notifications'));

        $this->assertDatabaseEmpty('lto_notifications');
        $this->assertDatabaseCount('user_activity_logs', $target === ResetLtoData::TARGET_ALL ? 0 : 1);
        $this->assertModelExists($device);
        $this->assertDatabaseCount('payment_requests', $target === ResetLtoData::TARGET_ALL ? 0 : 2);
    }

    public static function notificationTargets(): array
    {
        return ['full reset' => [ResetLtoData::TARGET_ALL], 'notifications only' => [ResetLtoData::TARGET_NOTIFICATIONS]];
    }

    public function test_numbering_reset_restarts_empty_tables_and_respects_retained_records(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $rfp = PaymentRequest::firstOrFail();
        $rfp->update(['rfp_number' => 'RFP-2026-10-0007', 'request_series_code' => 'Mit NCR 10 003 26']);
        DB::table('payment_request_sequences')->insert([
            ['scope' => 'number:2026-10', 'value' => 18], ['scope' => 'series:MIT:NCR:2026-10', 'value' => 12],
        ]);
        $form = ['type' => 'cash', 'prepared_by_name' => 'Staff', 'records_count' => 0, 'vehicles' => []];
        CustomerTransmittal::create($form)->delete();
        $lastRequest = PaymentRequest::create(['rfp_number' => 'ARCHIVED']);
        $lastRequest->delete();

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), [
            ...$this->confirmation(), 'reset_targets' => [ResetLtoData::TARGET_RFP_SEQUENCES],
        ])->assertSessionHas('success');

        $this->assertModelExists($rfp);
        $this->assertSame('DLT-000001', CustomerTransmittal::create($form)->reference());
        $next = PaymentRequest::create([
            'rfp_number' => RfpSeries::number('2026-10-17'),
            'request_series_code' => RfpSeries::reserveCode(null, 'MITSUBISHI', 'NCR', '2026-10-17'),
        ]);
        $this->assertSame($lastRequest->id + 1, $next->id);
        $this->assertSame('RFP-2026-10-0008', $next->rfp_number);
        $this->assertSame('Mit NCR 10 004 26', $next->request_series_code);
    }

    public function test_reused_ids_cannot_inherit_cancelled_upload_history(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $item = PaymentRequestItem::sole();
        DB::table('cancelled_registration_upload_records')->insert([
            'item_id' => (string) $item->id, 'doc_type' => 'official_receipt',
        ]);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), [
            ...$this->confirmation(),
            'reset_targets' => [ResetLtoData::TARGET_PAYMENT_REQUESTS, ResetLtoData::TARGET_RECORDS, ResetLtoData::TARGET_RFP_SEQUENCES],
        ])->assertSessionHas('success');

        $this->createLtoData($admin);
        $this->assertDatabaseCount('cancelled_registration_upload_records', 1);
        $this->assertGreaterThan($item->id, PaymentRequestItem::sole()->id);
        $this->assertGreaterThan($item->lto_record_id, LtoRecord::min('id'));

        $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())->assertSessionHas('success');
        $this->assertDatabaseEmpty('cancelled_registration_upload_records');
        $this->createLtoData($admin);
        $this->assertSame(1, PaymentRequestItem::sole()->id);
        $this->assertSame(1, LtoRecord::min('id'));
    }

    public function test_a_specific_import_draft_reset_keeps_records_requests_and_accounts(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $draft = VehicleImportDraft::create([
            'user_id' => $admin->id,
            'token' => (string) Str::uuid(),
            'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put("vehicle-imports/{$draft->token}.json", '{}');
        Storage::disk('local')->put("vehicle-imports/{$draft->token}/1/or.pdf", 'document');

        $payload = $this->confirmation();
        $payload['reset_targets'] = [\App\Services\ResetLtoData::TARGET_IMPORT_DRAFTS];
        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $payload)
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Saved import drafts'));

        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        Storage::disk('local')->assertMissing("vehicle-imports/{$draft->token}.json");
        Storage::disk('local')->assertMissing("vehicle-imports/{$draft->token}/1/or.pdf");
    }

    public function test_a_payment_request_reset_keeps_vehicle_records_and_their_imported_documents(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $this->createUploadedDocuments($admin);
        $files = Storage::disk('registration_documents')->allFiles();
        $importedPath = ImportedRegistrationDocument::query()->sole()->path;

        $payload = $this->confirmation();
        $payload['reset_targets'] = [\App\Services\ResetLtoData::TARGET_PAYMENT_REQUESTS];
        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $payload)
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Payment requests (RFPs)'));

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertDatabaseCount('imported_registration_documents', 1);
        Storage::disk('registration_documents')->assertMissing(array_filter($files, fn (string $path): bool => str_starts_with($path, 'requests/')));
        Storage::disk('registration_documents')->assertExists($importedPath);
    }

    public function test_payment_request_reset_also_resets_series_sequences_and_clears_orphaned_vehicle_series_codes(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $record = LtoRecord::query()->firstOrFail();
        $rfp = PaymentRequest::query()->firstOrFail();
        $rfp->update([
            'rfp_number' => 'RFP-2026-12-0004',
            'request_series_code' => 'HON NCR 12 004 26',
        ]);
        $record->update(['request_series_code' => 'HON NCR 12 004 26']);
        DB::table('payment_request_sequences')->insert([
            ['scope' => 'number:2026-12', 'value' => 4],
            ['scope' => 'series:HON:NCR:2026-12', 'value' => 4],
        ]);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), [
            ...$this->confirmation(),
            'reset_targets' => [ResetLtoData::TARGET_PAYMENT_REQUESTS],
        ])->assertRedirect(route('admin.lto-data-reset.index'))->assertSessionHas('success');

        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertNull($record->fresh()->request_series_code);
        $this->assertSame('RFP-2026-12-0001', RfpSeries::number('2026-12-10', reserve: false));
        $this->assertSame('Hon NCR 12 001 26', RfpSeries::code('HONDA', 'NCR', '2026-12-10', reserve: false));
        $newRfp = PaymentRequest::create([
            'rfp_number' => RfpSeries::number('2026-12-10'),
            'request_series_code' => RfpSeries::reserveCode(null, 'HONDA', 'NCR', '2026-12-10'),
        ]);
        $this->assertSame(1, $newRfp->id);
        $this->assertSame('RFP-2026-12-0001', $newRfp->rfp_number);
        $this->assertSame('Hon NCR 12 001 26', $newRfp->request_series_code);
    }

    public function test_records_and_transfer_resets_also_reset_unused_series_sequences(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $record = LtoRecord::query()->firstOrFail();
        $rfp = PaymentRequest::query()->firstOrFail();
        $rfp->update([
            'rfp_number' => 'RFP-2026-12-0002',
            'request_series_code' => 'Mit NCR 12 002 26',
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'payment_request_id' => $rfp->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'request_series_code' => 'Hon CEB 12 003 26',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $admin->id,
        ]);
        DB::table('payment_request_sequences')->insert([
            ['scope' => 'number:2026-12', 'value' => 9],
            ['scope' => 'series:MIT:NCR:2026-12', 'value' => 9],
            ['scope' => 'series:HON:CEB:2026-12', 'value' => 3],
        ]);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), [
            ...$this->confirmation(),
            'reset_targets' => [ResetLtoData::TARGET_TRANSFER_HISTORY],
        ])->assertRedirect(route('admin.lto-data-reset.index'))->assertSessionHas('success');

        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
        // Unused CEBU series restarts at 001, while retained MIT NCR RFP still protects 002 -> next 003.
        $this->assertSame('Hon CEB 12 001 26', RfpSeries::code('HONDA', 'CEBU', '2026-12-10', reserve: false));
        $this->assertSame('Mit NCR 12 003 26', RfpSeries::code('MITSUBISHI', 'NCR', '2026-12-10', reserve: false));
        $this->assertSame('RFP-2026-12-0003', RfpSeries::number('2026-12-10', reserve: false));
    }

    public function test_all_data_cannot_be_combined_with_a_specific_reset_target(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $payload = $this->confirmation();
        $payload['reset_targets'][] = \App\Services\ResetLtoData::TARGET_IMPORT_DRAFTS;

        $this->actingAs($admin)->from(route('admin.lto-data-reset.index'))
            ->delete(route('admin.lto-data-reset.destroy'), $payload)
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHasErrors('reset_targets');

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
    }

    public function test_reset_preserves_accounts_credentials_master_data_and_system_tables(): void
    {
        $admin = $this->administrator();
        $dealer = User::factory()->create([
            'username' => 'dealer-admin.kept', 'role' => User::ROLE_DEALERS,
            'brand' => 'MITSUBISHI', 'branch' => 'Existing Dealership', 'region' => 'NCR',
        ]);
        $this->createLtoData($dealer);
        $this->createFee();
        DB::table('password_reset_tokens')->insert([
            'email' => $dealer->email, 'token' => 'existing-token', 'created_at' => now(),
        ]);
        DB::table('sessions')->insert([
            'id' => 'existing-session', 'user_id' => $dealer->id,
            'payload' => 'existing-payload', 'last_activity' => time(),
        ]);
        DB::table('cache')->insert(['key' => 'existing-key', 'value' => 'existing-value', 'expiration' => time() + 3600]);
        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'available_at' => time(), 'created_at' => time(),
        ]);

        $kept = [];
        foreach (['users', 'model_fee_references', 'password_reset_tokens', 'sessions', 'cache', 'jobs', 'migrations'] as $table) {
            $kept[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertRedirect(route('admin.lto-data-reset.index'))->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        foreach ($kept as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), $table.' changed during the reset.');
        }
        $this->assertAuthenticatedAs($admin);
        $this->assertTrue(Auth::validate(['username' => $dealer->username, 'password' => 'password']));
    }

    public function test_shared_dropdowns_fees_and_new_record_workflows_work_after_reset(): void
    {
        $admin = $this->administrator();
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->createLtoData($admin);
        $fee = $this->createFee();

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertSessionHas('success');

        $this->assertContains('ARCHIVED BRAND', LtoReferenceOption::optionsFor('brand')->all());
        $this->assertContains('Records Only Branch', LtoReferenceOption::optionsFor('branch')->all());
        $this->assertContains($fee->brand, LtoReferenceOption::optionsFor('brand')->all());
        foreach (['dashboard', 'lto.index', 'rfp.index', 'users.index'] as $route) {
            $this->followingRedirects()->get(route($route))->assertOk();
        }
        $this->get(route('fees.index'))->assertForbidden();
        $this->get(route('lto.create'))->assertForbidden();
        $this->get(route('users.index'))->assertViewHas('brands', fn ($brands) => collect($brands)->contains('ARCHIVED BRAND'));
        $this->get(route('rfp.create'))->assertForbidden();
        $this->getJson(route('fees.lookup', ['brand' => $fee->brand, 'model' => $fee->model, 'region' => $fee->region]))
            ->assertOk()->assertJson(['success' => true, 'lto_fee' => (int) $fee->lto_fee, 'pnp_fee' => 200, 'misc_fee' => 150]);
        $this->post(route('lto.store'), [])->assertForbidden();
        $this->post(route('rfp.store'), [])->assertForbidden();

        $this->actingAs($staff);
        $this->get(route('lto.create'))->assertOk();
        $expectedFees = RfpRates::feesForVehicle($fee->brand, $fee->model, 'NCR', null, 'MITSUBISHI PASIG');
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->twice()
            ->andReturn("OFFICIAL RECEIPT\nRECEIVED FROM: NEW CUSTOMER\nENGINE NO.: ENGNEW001\n",
                "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: NEW CUSTOMER\nENGINE NO.: ENGNEW001\nCHASSIS NO.: CHASNEW001\n");
        $token = $this->postJson(route('lto.manual-document.extract'), [
            'official_receipt' => UploadedFile::fake()->createWithContent('OR.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
            'certificate_of_registration' => UploadedFile::fake()->createWithContent('CR.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
        ])->assertOk()->json('token');

        $this->post(route('lto.store'), [
            'brand' => $fee->brand, 'branch' => $fee->brand === 'HONDA' ? 'HONDA MAKATI' : 'MITSUBISHI PASIG', 'region' => 'NCR',
            'model' => $fee->model, 'customer' => 'New Customer', 'cs_no' => 'NEW001',
            'bu' => 'NEW', 'site' => 'NEW-Vehicle', 'release_date' => '2026-11-13', 'color' => 'WHITE',
            'engine_no' => 'ENGNEW001', 'chassis_no' => 'CHASNEW001', 'financing_company' => 'N/A',
            'business_unit' => $fee->brand === 'HONDA' ? 'HONDA MAKATI' : 'MITSUBISHI PASIG',
            'outstanding_balance' => '0.00', 'transmittal_type' => 'Cash', 'entry_reviewed' => '1',
            'document_token' => $token,
            'lto_fee' => $fee->lto_fee, 'pnp_fee' => $fee->pnp_fee, 'misc_fee' => $fee->misc_fee,
            'processor_type' => 'in_house', 'processor_name' => 'Augusto Ceasar Cruz', 'payment_method' => 'Check',
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $record = LtoRecord::sole();
        $this->assertSame(number_format($expectedFees['total'], 2, '.', ''), (string) $record->total_fee);
        $this->assertSame($staff->id, $record->created_by);
        $this->assertSame(1, $record->id);

        $this->get(route('rfp.create'))->assertOk()
            ->assertViewHas('brands', fn ($brands) => $brands->contains('ARCHIVED BRAND'));

        $rfp = PaymentRequest::create([
            'rfp_number' => PaymentRequest::generateRfpNumber(), 'requested_by' => $admin->id,
        ]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'amount' => $record->total_fee]);
        $this->assertSame(1, $rfp->id);
        $this->assertSame(1, $item->id);
        $this->assertSame($record->id, $rfp->items()->sole()->record->id);
        $this->assertSame($rfp->id, $record->paymentRequests()->sole()->id);
        $this->actingAs($admin)->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
    }

    public function test_failed_reset_rolls_back_deletions_and_preserved_options(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $this->createUploadedDocuments($admin);
        Storage::disk('registration_documents')->put('requests/old/orphan.pdf', 'leftover upload');
        Storage::disk('local')->put('vehicle-imports/draft/2/or.pdf', 'staged upload');
        $files = Storage::disk('registration_documents')->allFiles();
        DB::unprepared("CREATE TRIGGER prevent_lto_reset BEFORE DELETE ON lto_records BEGIN SELECT RAISE(ABORT, 'Simulated reset failure'); END");

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertRedirect(route('admin.lto-data-reset.index'))->assertSessionHas('error')
            ->assertSessionMissing('success');

        $this->assertDatabaseCount('lto_records', 2);
        $this->assertDatabaseCount('payment_requests', 2);
        $this->assertDatabaseCount('payment_request_items', 1);
        $this->assertDatabaseEmpty('lto_reference_options');
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        $this->assertDatabaseCount('imported_registration_documents', 1);
        DB::transaction(fn () => User::factory()->create());
        Storage::disk('registration_documents')->assertExists($files);
        Storage::disk('local')->assertExists('vehicle-imports/draft/2/or.pdf');
    }

    public function test_repeating_an_empty_reset_keeps_dropdown_options_without_duplicates(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $this->actingAs($admin);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
                ->assertSessionHas('success')->assertSessionHasNoErrors();
            $this->assertDatabaseCount('lto_reference_options', 4);
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
    }

    public function test_reset_clears_every_dataset_that_feeds_the_processing_timeline(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $record = LtoRecord::query()->firstOrFail();
        $item = PaymentRequestItem::query()->sole();
        $request = PaymentRequest::query()->firstOrFail();

        VehicleRegistrationDocument::create([
            'payment_request_item_id' => $item->id,
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'local',
            'path' => 'registration-documents/reset-test.pdf',
            'original_name' => 'reset-test.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1,
            'uploaded_by' => $admin->id,
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $record->id,
            'payment_request_id' => $request->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'requested_by' => $admin->id,
        ]);
        DB::table('payment_request_sequences')->insert([
            ['scope' => 'number:2026-10', 'value' => 9],
            ['scope' => 'series:MIT:NCR:2026-10', 'value' => 5],
        ]);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertDatabaseEmpty('payment_request_items');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertDatabaseEmpty('area_transfer_requests');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame('RFP-2026-10-0001', RfpSeries::number('2026-10-17', reserve: false));
        $this->assertSame('Mit NCR 10 001 26', RfpSeries::reserveCode(null, 'MITSUBISHI', 'NCR', '2026-10-17'));
        $this->get(route('rfp.timeline'))->assertOk()
            ->assertViewHas('timelineRequests', fn ($requests) => $requests->isEmpty());
    }

    public function test_reset_removes_all_users_import_drafts_and_staged_files(): void
    {
        Storage::fake('local');
        $admin = $this->administrator();
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF]);
        foreach ([$admin, $staff] as $user) {
            $token = (string) Str::uuid();
            VehicleImportDraft::create([
                'user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay(),
            ]);
            Storage::disk('local')->put("vehicle-imports/{$token}.json", '{}');
            Storage::disk('local')->put("vehicle-imports/{$token}/2/or.pdf", 'document');
        }
        Storage::disk('local')->put('vehicle-imports/legacy.json', '{}');
        Storage::disk('local')->put('unrelated/keep.txt', 'keep');

        $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))
            ->assertViewHas('counts', fn ($counts) => $counts['Saved import drafts'] === 2);
        $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertSessionHas('success', fn ($message) => str_contains($message, '2 saved import drafts'));

        $this->assertDatabaseEmpty('vehicle_import_drafts');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        Storage::disk('local')->assertExists('unrelated/keep.txt');
    }

    public function test_reset_deletes_uploaded_or_and_cr_files_from_their_saved_disks(): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $this->createUploadedDocuments($admin);
        Storage::fake('previous_documents');
        $document = VehicleRegistrationDocument::query()->firstOrFail();
        Storage::disk('previous_documents')->put($document->path, 'previous upload');
        $document->update(['disk' => 'previous_documents']);
        $paths = Storage::disk('registration_documents')->allFiles();
        Storage::disk('public')->put('profile-photos/admin.jpg', 'profile photo');
        $admin->profile_photo_path = 'profile-photos/admin.jpg';
        $admin->save();

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Uploaded OR/CR files'));

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertDatabaseEmpty('imported_registration_documents');
        Storage::disk('registration_documents')->assertMissing($paths);
        Storage::disk('previous_documents')->assertMissing($document->path);
        Storage::disk('public')->assertExists('profile-photos/admin.jpg');
        $this->assertSame('profile-photos/admin.jpg', $admin->fresh()->profile_photo_path);
    }

    public function test_empty_reset_also_cleans_leftover_uploads_on_default_configured_and_legacy_storage(): void
    {
        Storage::fake('mounted_documents');
        config(['registration-documents.disk' => 'mounted_documents']);
        $admin = $this->administrator();
        $uploads = [
            'registration_documents' => ['requests/old/vehicles/1/or.pdf', 'imported-registrations/old/cr.png'],
            'mounted_documents' => ['requests/old/vehicles/2/cr.jpg', 'imported-registrations/old/or.pdf'],
            'local' => ['registration-documents/legacy.pdf', 'vehicle-imports/legacy/2/or.pdf', 'vehicle-imports/legacy.json'],
        ];
        foreach ($uploads as $disk => $paths) {
            foreach ($paths as $path) {
                Storage::disk($disk)->put($path, 'leftover upload');
            }
            Storage::disk($disk)->put('unrelated/keep.txt', 'keep');
        }

        $this->actingAs($admin);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
                ->assertSessionHas('success')->assertSessionMissing('error');
        }

        foreach ($uploads as $disk => $paths) {
            Storage::disk($disk)->assertMissing($paths);
            Storage::disk($disk)->assertExists('unrelated/keep.txt');
        }
    }

    #[DataProvider('fileDeletionFailures')]
    public function test_reset_reports_incomplete_file_cleanup_and_can_retry_leftover_uploads(bool $throws): void
    {
        $admin = $this->administrator();
        $this->createLtoData($admin);
        $path = 'requests/old/vehicles/1/or.pdf';
        $disk = Storage::disk('registration_documents');
        $disk->put($path, 'uploaded document');
        $disk->put('requests/old/vehicles/1/cr.pdf', 'another document');
        $failingDisk = \Mockery::mock($disk);
        $failingDisk->shouldReceive('delete')->andReturnUsing(fn ($file) => $disk->delete($file))->byDefault();
        $deletion = $failingDisk->shouldReceive('delete')->with($path)->once();
        if ($throws) {
            $deletion->andThrow(new \RuntimeException('Document storage is unavailable.'));
        } else {
            $deletion->andReturn(false);
        }
        Storage::set('registration_documents', $failingDisk);

        $this->actingAs($admin)->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertRedirect(route('admin.lto-data-reset.index'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'uploaded document files could not be removed'))
            ->assertSessionMissing('success');

        $this->assertDatabaseEmpty('lto_records');
        $disk->assertExists($path);
        $disk->assertMissing('requests/old/vehicles/1/cr.pdf');

        Storage::set('registration_documents', $disk);
        $this->delete(route('admin.lto-data-reset.destroy'), $this->confirmation())
            ->assertSessionHas('success')->assertSessionMissing('error');
        $disk->assertMissing($path);
    }

    public static function fileDeletionFailures(): array
    {
        return ['returns false' => [false], 'throws' => [true]];
    }

    private function createUploadedDocuments(User $uploader): void
    {
        $item = PaymentRequestItem::query()->sole();
        foreach (VehicleRegistrationDocument::TYPES as $type => $label) {
            $path = "requests/{$item->payment_request_id}/vehicles/{$item->id}/{$type}.pdf";
            Storage::disk('registration_documents')->put($path, $label);
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $path,
                'original_name' => "{$type}.pdf", 'mime_type' => 'application/pdf', 'size' => strlen($label),
                'uploaded_by' => $uploader->id,
            ]);
        }
        $path = "imported-registrations/{$item->lto_record_id}/or.pdf";
        Storage::disk('registration_documents')->put($path, 'imported document');
        ImportedRegistrationDocument::create([
            'lto_record_id' => $item->lto_record_id,
            'document_type' => ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'registration_documents', 'path' => $path, 'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf', 'size' => 17, 'uploaded_by' => $uploader->id,
        ]);
    }

    private function administrator(): User
    {
        return User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
    }

    private function confirmation(): array
    {
        return [
            'password' => 'password',
            'confirmation' => 'RESET LTO DATA',
            'reset_targets' => [\App\Services\ResetLtoData::TARGET_ALL],
        ];
    }

    private function createLtoData(?User $creator = null): void
    {
        $first = LtoRecord::create([
            'brand' => 'ARCHIVED BRAND', 'branch' => 'Records Only Branch', 'region' => 'NCR',
            'model' => 'Existing Model', 'customer' => 'Existing Customer', 'cs_no' => 'OLD-001',
            'created_by' => $creator?->id, 'updated_by' => $creator?->id, 'lto_fee' => 7000,
        ]);
        LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'Another Branch', 'region' => 'South Luzon',
            'model' => 'Another Model', 'customer' => 'Another Customer', 'cs_no' => 'OLD-002',
        ]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-OLD-0001', 'requested_by' => $creator?->id]);
        PaymentRequestItem::create(['payment_request_id' => $rfp->id, 'lto_record_id' => $first->id, 'amount' => 7000]);
        // Standalone requests must also be cleared, so no empty RFPs remain.
        PaymentRequest::create(['rfp_number' => 'RFP-OLD-0002']);
    }

    private function createFee(): ModelFeeReference
    {
        return ModelFeeReference::create([
            'brand' => 'MITSUBISHI', 'model' => 'Reference Model', 'region' => 'NCR',
            'lto_fee' => 7000, 'pnp_fee' => 200, 'misc_fee' => 670,
        ]);
    }
}
