<?php

namespace Tests\Feature;

use App\Http\Middleware\CompletedActionNavigation;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompletedActionNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 29, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs($this->user(User::ROLE_LTO_STAFF, 'NCR'));
    }

    public function test_registration_submission_keeps_its_details_redirect_and_marks_back_to_the_table(): void
    {
        $record = $this->record();

        $this->post(route('rfp.store'), $this->paymentPayload($record))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('rfp.show', PaymentRequest::sole()))
            ->assertHeader('X-GLS-Back-To-Table', route('lto.index'))
            ->assertSessionHas('back_navigation_table', route('lto.index'));

        $this->get(route('rfp.show', PaymentRequest::sole()))->assertOk()
            ->assertSee('data-completed-table="'.route('lto.index').'"', false)
            ->assertSee('data-table-url="'.route('lto.index').'"', false)
            ->assertSee('data-transfer-table-url="'.route('transfers.index').'"', false);
    }

    public function test_short_payment_submission_marks_back_to_the_table(): void
    {
        $record = $this->record([
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(),
            'imported_closed_by' => auth()->id(),
        ]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100,
                'uploaded_by' => auth()->id(),
            ]);
        }

        $this->post(route('rfp.store'), $this->paymentPayload($record, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'short_payments' => [[
                'lto_record_id' => $record->id, 'item_name' => 'Fees & Penalties',
                'item_description' => 'Additional registration fees', 'amount' => 500,
            ]],
        ]))->assertSessionHasNoErrors()
            ->assertRedirect(route('rfp.show', PaymentRequest::sole()))
            ->assertHeader('X-GLS-Back-To-Table', route('lto.index'))
            ->assertSessionHas('back_navigation_table', route('lto.index'));

        $this->assertSame(LtoRequestWorkflow::SHORT_PAYMENT, PaymentRequest::sole()->request_type);
    }

    #[DataProvider('transferDecisions')]
    public function test_transfer_submissions_and_confirmations_mark_back_to_the_transfer_table(string $decision, string $status): void
    {
        $source = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $destination = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $record = $this->record(['created_by' => $source->id]);

        $this->actingAs($source)->from(route('lto.show', $record))->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $record))
            ->assertHeader('X-GLS-Back-To-Table', route('transfers.index'))
            ->assertSessionHas('back_navigation_table', route('transfers.index'));

        $transfer = AreaTransferRequest::sole();
        $this->actingAs($destination)->get(route('transfers.index'))->assertOk();
        $this->from(route('transfers.index'))->post(route('transfers.'.$decision, $transfer), [
            'response_notes' => 'Documents reviewed.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('transfers.index'))
            ->assertHeader('X-GLS-Back-To-Table', route('transfers.index'))
            ->assertSessionHas('back_navigation_table', route('transfers.index'));

        $this->assertSame($status, $transfer->fresh()->status);
    }

    public static function transferDecisions(): array
    {
        return ['accept' => ['accept', AreaTransferRequest::STATUS_ACCEPTED], 'reject' => ['reject', AreaTransferRequest::STATUS_REJECTED]];
    }

    public function test_successful_ajax_confirmation_marks_the_response_without_leaving_a_flash_for_another_page(): void
    {
        $record = $this->record(['status' => 'Funds Requested']);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'BACK-AJAX', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Approved',
            'requested_by' => auth()->id(), 'total_amount' => 500,
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => 500]);

        $this->postJson(route('rfp.paid', $rfp))->assertOk()->assertJson(['success' => true])
            ->assertHeader('X-GLS-Back-To-Table', route('lto.index'))
            ->assertSessionMissing('back_navigation_table');

        $this->assertSame('Paid', $rfp->fresh()->status);
    }

    public function test_validation_and_business_errors_do_not_mark_the_action_complete(): void
    {
        $this->from(route('rfp.create'))->post(route('rfp.store'), [])
            ->assertSessionHasErrors('record_ids')->assertHeaderMissing('X-GLS-Back-To-Table')
            ->assertSessionMissing('back_navigation_table');

        $record = $this->record();
        $this->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'NCR',
        ])->assertSessionHas('error')->assertHeaderMissing('X-GLS-Back-To-Table')
            ->assertSessionMissing('back_navigation_table');
    }

    public function test_confirming_physical_plate_presence_or_absence_marks_back_to_the_table_without_changing_the_json(): void
    {
        $record = $this->record();

        foreach ([true, false] as $hasPlate) {
            $this->patchJson(route('lto.physical-plate.update', $record), [
                'has_physical_plate' => $hasPlate, 'physical_plate_confirmed' => true,
            ])->assertOk()->assertExactJson(['has_physical_plate' => $hasPlate])
                ->assertHeader('X-GLS-Back-To-Table', route('lto.index'))
                ->assertSessionMissing('back_navigation_table');

            $this->assertSame($hasPlate, $record->fresh()->has_physical_plate);
        }

        $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('physical_plate_confirmed')
            ->assertHeaderMissing('X-GLS-Back-To-Table');
    }

    public function test_physical_plate_completion_shape_is_only_recognized_for_that_action_and_a_boolean_answer(): void
    {
        foreach ([null, 1, 'false'] as $answer) {
            $request = $this->middlewareRequest('lto.physical-plate.update');
            $response = app(CompletedActionNavigation::class)->handle($request, fn () => response()->json(['has_physical_plate' => $answer]));
            $this->assertFalse($response->headers->has('X-GLS-Back-To-Table'));
        }

        $request = $this->middlewareRequest('rfp.paid');
        $response = app(CompletedActionNavigation::class)->handle($request, fn () => response()->json(['has_physical_plate' => true]));
        $this->assertFalse($response->headers->has('X-GLS-Back-To-Table'));
    }

    public function test_request_draft_preview_is_not_a_completed_submission(): void
    {
        $record = $this->record();

        $this->post(route('rfp.draft.preview'), $this->paymentPayload($record, [
            'requested_date' => '2026-10-29', 'request_series_code' => 'Hon NCR 10 099 26',
            'to_department' => 'Accounts Payable', 'from_department' => 'LTO NCR Department',
            'check_pay_to' => RfpRates::liaisonPayees()[0], 'convenience_fee' => 0,
        ]))->assertSessionHasNoErrors()->assertRedirect()
            ->assertHeaderMissing('X-GLS-Back-To-Table')->assertSessionMissing('back_navigation_table');

        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_ordinary_views_and_old_success_messages_do_not_mark_the_action_complete(): void
    {
        $record = $this->record();
        $this->withSession(['success' => 'An earlier action succeeded.'])->get(route('lto.show', $record))
            ->assertOk()->assertHeaderMissing('X-GLS-Back-To-Table')
            ->assertDontSee('data-completed-table=', false);

        $request = $this->middlewareRequest('rfp.approve');
        $request->session()->flush();
        $request->session()->flash('success', 'An earlier action succeeded.');
        $request->session()->ageFlashData();
        $response = app(CompletedActionNavigation::class)->handle($request, fn () => redirect(route('lto.index')));

        $this->assertFalse($response->headers->has('X-GLS-Back-To-Table'));
        $this->assertFalse($request->session()->has('back_navigation_table'));
    }

    #[DataProvider('nonCompletionJson')]
    public function test_only_strict_successful_json_mutations_are_marked(string $route, mixed $success, int $status): void
    {
        $request = $this->middlewareRequest($route);
        $response = app(CompletedActionNavigation::class)->handle($request, fn () => response()->json(['success' => $success], $status));

        $this->assertFalse($response->headers->has('X-GLS-Back-To-Table'));
    }

    public static function nonCompletionJson(): array
    {
        return [
            'validation failure' => ['rfp.paid', true, 422],
            'failed mutation' => ['rfp.paid', false, 200],
            'truthy string' => ['rfp.paid', 'true', 200],
            'truthy integer' => ['rfp.paid', 1, 200],
            'PDF preview' => ['rfp.import.preview', true, 200],
            'import draft document edit' => ['lto.import.documents', true, 200],
            'table export' => ['lto.export.table', true, 200],
            'series lookup' => ['transfers.check-series', true, 200],
            'profile preferences' => ['profile.lto-table-preferences.update', true, 200],
        ];
    }

    private function middlewareRequest(string $routeName): Request
    {
        $request = Request::create('/test-navigation', 'POST');
        $request->setRouteResolver(fn () => (new RoutingRoute('POST', '/test-navigation', fn () => null))->name($routeName));
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    private function user(string $role, string $region): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'branch' => 'HONDA MAKATI', 'status' => 'active']);
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY 1.5 RS CVT',
            'cs_no' => (string) Str::uuid(), 'customer' => 'Back Navigation Customer',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => auth()->id(),
        ], $overrides));
    }

    private function paymentPayload(LtoRecord $record, array $overrides = []): array
    {
        return array_replace([
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => $record->brand,
            'from_region' => $record->region, 'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea($record->region)['payee'], 'record_ids' => [$record->id],
        ], $overrides);
    }
}
