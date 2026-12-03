<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActiveRfpUnitCountTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_cards_and_their_filters_exclude_a_finished_registration_with_a_paid_short_payment(): void
    {
        // Finishing a registration does not necessarily update these older vehicle fields.
        $finished = $this->record(['status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT]);
        $finishedRegistration = $this->request($finished, LtoRequestWorkflow::REGISTRATION, 'Finished');
        $this->request($finished, LtoRequestWorkflow::SHORT_PAYMENT, 'Paid', $finishedRegistration);

        $verification = $this->record(['status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT]);
        $verificationRegistration = $this->request($verification, LtoRequestWorkflow::REGISTRATION, 'To be verified');
        $this->request($verification, LtoRequestWorkflow::SHORT_PAYMENT, 'Paid', $verificationRegistration);

        $forApproval = $this->record(['status' => 'Funds Requested']);
        $this->request($forApproval, LtoRequestWorkflow::REGISTRATION, PaymentRequest::STATUS_FOR_APPROVAL);

        $outsideArea = $this->record(['region' => 'SOUTH LUZON', 'branch' => 'Gateway Alabang']);
        $this->request($outsideArea, LtoRequestWorkflow::REGISTRATION, 'Approved');

        $expectedIds = [$verification->id, $forApproval->id];
        foreach (['dashboard', 'lto.index', 'rfp.index'] as $routeName) {
            $countKey = $routeName === 'dashboard' ? 'activeRfpUnitCount' : 'fundsRequestedCount';
            $response = $this->followingRedirects()->get(route($routeName))->assertOk()->assertViewHas($countKey, 2);
            $filterUrl = route('lto.index', ['scope' => 'units', 'unit_status' => 'requested']);
            if ($routeName === 'dashboard') {
                $card = $this->blueCard($response);
                $this->assertSame('2', trim((new DOMXPath($card->ownerDocument))->evaluate(
                    'string(.//*[contains(concat(" ", normalize-space(@class), " "), " stat-value ")])',
                    $card,
                )), $routeName.' should show the two active vehicle units.');
                $filterUrl = $card->getAttribute('href');
            }

            $filtered = $this->get($filterUrl)->assertOk()
                ->assertViewHas('fundsRequestedCount', 2)
                ->assertViewHas('totalFilteredUnits', 2)
                ->assertViewHas('records', function ($records) use ($expectedIds) {
                    $this->assertEqualsCanonicalizing($expectedIds, $records->pluck('id')->all());

                    return $records->total() === 2;
                })
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 2
                    && $rows->getCollection()->every(fn ($row) => $row['kind'] === 'unit'));
            $filtered->assertDontSee($finished->cs_no)->assertDontSee($outsideArea->cs_no);
        }
    }

    #[DataProvider('requestStatuses')]
    public function test_active_unit_membership_depends_on_the_request_type_and_status(string $type, string $status, bool $active): void
    {
        $record = $this->record();
        $this->request($record, $type, $status);

        $query = $this->activeUnits();
        $this->assertSame($active ? 1 : 0, (clone $query)->count());
        $this->assertSame($active ? [$record->id] : [], $query->pluck('lto_records.id')->all());
    }

    public static function requestStatuses(): array
    {
        $cases = [];
        foreach (PaymentRequest::STATUSES as $status) {
            $cases['registration '.$status] = [
                LtoRequestWorkflow::REGISTRATION,
                $status,
                ! in_array($status, ['Closed', 'Finished', 'Cancelled', 'Rejected'], true),
            ];
            $cases['short payment '.$status] = [
                LtoRequestWorkflow::SHORT_PAYMENT,
                $status,
                in_array($status, [PaymentRequest::STATUS_FOR_APPROVAL, 'Approved'], true),
            ];
        }

        return $cases;
    }

    public function test_a_live_short_payment_counts_a_reopened_closed_registration_once_even_with_multiple_items(): void
    {
        $record = $this->record(['status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT]);
        $registration = $this->request($record, LtoRequestWorkflow::REGISTRATION, 'Closed');
        $shortPayment = $this->request($record, LtoRequestWorkflow::SHORT_PAYMENT, PaymentRequest::STATUS_FOR_APPROVAL, $registration);
        $shortPayment->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Additional plate ending fee',
            'amount' => 500,
        ]);

        $this->assertSame(1, $this->activeUnits()->count());
        $this->get(route('dashboard'))->assertOk()->assertViewHas('activeRfpUnitCount', 1);

        $shortPayment->update(['status' => 'Approved']);
        $this->assertSame(1, $this->activeUnits()->count());

        // A short payment completes at Paid, while the parent remains closed.
        $shortPayment->update(['status' => 'Paid']);
        $this->assertSame(0, $this->activeUnits()->count());
    }

    public function test_closed_operational_or_yana_status_excludes_otherwise_active_units(): void
    {
        foreach ([['status' => ' closed '], ['yana_status' => 'Closed']] as $overrides) {
            $registration = $this->record($overrides);
            $this->request($registration, LtoRequestWorkflow::REGISTRATION, 'Paid');
            $shortPayment = $this->record($overrides);
            $this->request($shortPayment, LtoRequestWorkflow::SHORT_PAYMENT, 'Approved');
        }

        $this->assertSame(0, $this->activeUnits()->count());
        $this->get(route('dashboard'))->assertOk()->assertViewHas('activeRfpUnitCount', 0);
    }

    private function activeUnits(): Builder
    {
        $workflow = app(LtoRequestWorkflow::class);

        return $workflow->activeRfpUnits($workflow->visibleRecords($this->staff));
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'Active RFP Customer '.Str::uuid(),
            'cs_no' => 'ACTIVE-'.Str::uuid(),
            'status' => 'Funds Requested',
            'yana_status' => 'For Request',
        ], $overrides));
    }

    private function request(LtoRecord $record, string $type, string $status, ?PaymentRequest $source = null): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => 'ACTIVE-RFP-'.Str::uuid(),
            'request_series_code' => 'ACTIVE-SERIES-'.Str::uuid(),
            'request_type' => $type,
            'brand' => $record->brand,
            'from_region' => $record->region,
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO',
            'total_amount' => 800,
            'status' => $status,
            'requested_by' => $this->staff->id,
            'requested_date' => now()->toDateString(),
            'source_rfp_id' => $source?->id,
        ]);
        $request->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => $type,
            'amount' => 800,
        ]);

        return $request;
    }

    private function blueCard(TestResponse $response): DOMElement
    {
        $cards = $this->xpath($response)->query('//a[contains(concat(" ", normalize-space(@class), " "), " tone-blue ")]');
        $this->assertSame(1, $cards->length);
        $card = $cards->item(0);
        $this->assertInstanceOf(DOMElement::class, $card);

        return $card;
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
