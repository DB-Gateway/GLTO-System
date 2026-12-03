<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DashboardPaymentRequestCountTest extends TestCase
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

    public function test_payment_request_and_closed_cards_count_and_open_their_registration_requests_only(): void
    {
        $ongoingStatuses = ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified'];
        $ongoingRequestIds = [];
        $ongoingRecordIds = [];
        $closedRequestIds = [];
        $closedRecordIds = [];
        $finishedRequestIds = [];
        $finishedRecordIds = [];

        foreach (PaymentRequest::STATUSES as $status) {
            $record = $this->record();
            $registration = $this->paymentRequest($record, LtoRequestWorkflow::REGISTRATION, $status);

            if (in_array($status, $ongoingStatuses, true)) {
                $ongoingRequestIds[] = $registration->id;
                $ongoingRecordIds[] = $record->id;
            } elseif (in_array($status, ['Closed', 'Finished'], true)) {
                $closedRequestIds[] = $registration->id;
                $closedRecordIds[] = $record->id;
                if ($status === 'Finished') {
                    $finishedRequestIds[] = $registration->id;
                    $finishedRecordIds[] = $record->id;
                }
            }

            // Extra items affect the vehicle count, but one RFP still counts as one request.
            if ($status === 'Approved') {
                $extraRecord = $this->record();
                $this->addItem($registration, $extraRecord);
                $ongoingRecordIds[] = $extraRecord->id;
            }

            // Even active or closed short payments belong outside these registration cards.
            $this->paymentRequest($this->record(), LtoRequestWorkflow::SHORT_PAYMENT, $status);
        }

        // Region visibility applies to ongoing and completed registrations alike.
        foreach (['For Approval', 'Closed', 'Finished'] as $status) {
            $this->paymentRequest(
                $this->record(['region' => 'SOUTH LUZON', 'branch' => 'Gateway Alabang']),
                LtoRequestWorkflow::REGISTRATION,
                $status,
            );
        }

        $dashboard = $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalRfpCount', 6)
            ->assertViewHas('closedRfpCount', 2);

        $ongoingCard = $this->card($dashboard, 'Payment Requests');
        $this->assertCard($ongoingCard, '6', 'ongoing');
        $ongoing = $this->get($ongoingCard->getAttribute('href'))->assertOk();
        $this->assertFilteredMembership($ongoing, $ongoingRequestIds, $ongoingRecordIds);
        $this->assertSame(1, $this->xpath($ongoing)->query(
            '//select[@name="rfp_status"]/option[@value="ongoing" and @selected]',
        )->length);

        $closedCard = $this->card($dashboard, 'Closed');
        $this->assertCard($closedCard, '2', 'Closed');
        $closed = $this->get($closedCard->getAttribute('href'))->assertOk();
        $this->assertFilteredMembership($closed, $closedRequestIds, $closedRecordIds);

        // Existing Finished links retain their exact status rather than expanding to Closed.
        $legacyFinished = $this->get(route('lto.index', [
            'scope' => 'requests',
            'rfp_status' => 'Finished',
        ]))->assertOk();
        $this->assertFilteredMembership($legacyFinished, $finishedRequestIds, $finishedRecordIds);
    }

    public function test_ongoing_registration_card_counts_incomplete_imported_registrations_only(): void
    {
        $this->importedRegistration(false, [
            ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
        ]);
        $this->importedRegistration(true, [ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION]);
        $this->importedRegistration(true, [ImportedRegistrationDocument::OFFICIAL_RECEIPT]);
        $this->importedRegistration(true, [
            ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
        ]);

        $dashboard = $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalRfpCount', 3);

        $this->assertCard($this->card($dashboard, 'On going Registration'), '3', 'ongoing');
    }

    private function assertCard(DOMElement $card, string $count, string $status): void
    {
        $xpath = new DOMXPath($card->ownerDocument);
        $this->assertSame($count, trim($xpath->evaluate(
            'string(.//*[contains(concat(" ", normalize-space(@class), " "), " stat-value ")])',
            $card,
        )));

        parse_str(parse_url($card->getAttribute('href'), PHP_URL_QUERY), $query);
        $this->assertSame('requests', $query['scope'] ?? null);
        $this->assertSame($status, $query['rfp_status'] ?? null);
        $this->assertSame(LtoRequestWorkflow::REGISTRATION, $query['request_type'] ?? null);
    }

    private function assertFilteredMembership(TestResponse $response, array $requestIds, array $recordIds): void
    {
        rsort($requestIds);
        rsort($recordIds);

        $response->assertViewHas('totalFilteredUnits', count($recordIds))
            ->assertViewHas('rfps', function ($rfps) use ($requestIds) {
                $this->assertSame(count($requestIds), $rfps->total());
                $this->assertSame(array_slice($requestIds, 0, $rfps->perPage()), $rfps->pluck('id')->all());

                return true;
            })
            ->assertViewHas('records', function ($records) use ($recordIds) {
                $this->assertSame(count($recordIds), $records->total());
                $this->assertSame(array_slice($recordIds, 0, $records->perPage()), $records->pluck('id')->all());

                return true;
            })
            ->assertViewHas('rows', function ($rows) use ($recordIds) {
                $this->assertSame(count($recordIds), $rows->total());
                $this->assertTrue($rows->getCollection()->every(fn ($row) => $row['kind'] === 'unit'));
                $this->assertSame($recordIds, $rows->getCollection()->map(fn ($row) => $row['record']->id)->all());

                return true;
            });
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'model' => 'CITY 1.5 RS CVT',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'customer' => 'Dashboard Customer '.Str::uuid(),
            'cs_no' => 'DASHBOARD-'.Str::uuid(),
            'status' => 'Funds Requested',
            'yana_status' => 'For Request',
        ], $overrides));
    }

    private function paymentRequest(LtoRecord $record, string $type, string $status): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => 'DASHBOARD-RFP-'.Str::uuid(),
            'request_series_code' => 'DASHBOARD-SERIES-'.Str::uuid(),
            'request_type' => $type,
            'brand' => $record->brand,
            'from_region' => $record->region,
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO',
            'total_amount' => 800,
            'status' => $status,
            'requested_by' => $this->staff->id,
            'requested_date' => now()->toDateString(),
        ]);
        $this->addItem($request, $record);

        return $request;
    }

    private function addItem(PaymentRequest $request, LtoRecord $record): void
    {
        $request->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => $request->request_type,
            'amount' => 800,
        ]);
    }

    private function card(TestResponse $response, string $label): DOMElement
    {
        $cards = $this->xpath($response)->query(
            '//a[contains(concat(" ", normalize-space(@class), " "), " stat-card ")]'
            .'[.//*[contains(concat(" ", normalize-space(@class), " "), " stat-label ") and normalize-space(.)="'.$label.'"]]',
        );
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

    private function importedRegistration(bool $hasPhysicalPlate, array $documents): LtoRecord
    {
        $record = $this->record([
            'status' => 'Closed',
            'yana_status' => 'Closed',
            'imported_closed_at' => now(),
            'imported_closed_by' => $this->staff->id,
            'has_physical_plate' => $hasPhysicalPlate,
        ]);

        foreach ($documents as $type) {
            ImportedRegistrationDocument::create([
                'lto_record_id' => $record->id,
                'document_type' => $type,
                'disk' => 'registration_documents',
                'path' => "imported-registrations/{$record->id}/{$type}.pdf",
                'original_name' => "{$type}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 1,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        return $record;
    }
}
