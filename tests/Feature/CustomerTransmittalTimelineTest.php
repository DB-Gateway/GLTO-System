<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerTransmittalTimelineTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_unprepared_group_has_a_current_step_and_preparation_action_on_every_timeline(): void
    {
        [$request, $records] = $this->registration();
        $step = $this->transmittalStep(app(RequestTimelineService::class)->getTimelineSteps($request->fresh(), $this->staff));
        $this->assertSame('current', $step['status']);
        $this->assertSame(2, $step['customer_transmittal']['awaiting_preparation']);
        $this->assertSame([], $step['customer_transmittal']['forms']);
        $this->assertSame(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal', 'search' => $request->request_series_code]), $step['customer_transmittal']['prepare_url']);

        foreach ([route('lto.show', $records->first()), route('rfp.show', $request), route('rfp.timeline')] as $url) {
            $xpath = $this->xpath($this->get($url)->assertOk()->assertSee('Dealer Transmittal'));
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline and @data-transmittal-stage="current"]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-prepare-link]')->length);
        }
    }

    public function test_prepared_group_links_one_form_print_and_upload_until_its_signed_scan_is_uploaded(): void
    {
        [$request, $records] = $this->registration();
        $form = $this->form($records);
        $step = $this->transmittalStep(app(RequestTimelineService::class)->getTimelineSteps($request->fresh(), $this->staff));
        $this->assertSame('current', $step['status']);
        $this->assertSame(2, $step['customer_transmittal']['awaiting_scan']);
        $this->assertNull($step['customer_transmittal']['prepare_url']);
        $this->assertCount(1, $step['customer_transmittal']['forms']);

        foreach ([route('lto.show', $records->first()), route('rfp.show', $request), route('rfp.timeline')] as $url) {
            $xpath = $this->xpath($this->get($url)->assertOk()->assertSee($form->reference()));
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//*[@data-timeline-transmittal-form]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-form-link and @href="'.route('customer-transmittals.show', $form).'"]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-print-link]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-upload-link]')->length);
            $this->assertSame(0, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-scan-link or @data-transmittal-prepare-link]')->length);
        }
    }

    public function test_dealer_waits_for_the_whole_request_handoff_then_receiving_becomes_the_current_stage(): void
    {
        [$request, $records] = $this->registration();
        $this->actingAs($this->dealer);
        $service = app(RequestTimelineService::class);
        $steps = $service->getTimelineSteps($request->fresh(), $this->dealer);
        $this->assertSame('current', $this->transmittalStep($steps)['status']);
        $this->assertSame('pending', collect($steps)->firstWhere('title', 'Dealer Receipt Confirmation')['status']);
        $this->assertNull($this->transmittalStep($steps)['customer_transmittal']['prepare_url']);

        $firstForm = $this->form(collect([$records->first()]), true);
        $steps = $service->getTimelineSteps($request->fresh(), $this->dealer);
        $this->assertSame('current', $this->transmittalStep($steps)['status']);
        $this->assertSame(1, $this->transmittalStep($steps)['customer_transmittal']['transmitted']);
        $this->assertSame('pending', collect($steps)->firstWhere('title', 'Dealer Receipt Confirmation')['status']);
        $this->form(collect([$records->last()]), true);
        $steps = $service->getTimelineSteps($request->fresh(), $this->dealer);
        $this->assertSame('completed', $this->transmittalStep($steps)['status']);
        $receiving = collect($steps)->firstWhere('title', 'Dealer Receipt Confirmation');
        $this->assertSame('current', $receiving['status']);
        $this->assertTrue(collect($receiving['dealer_receipts'])->every('can_confirm'));
        $this->assertCount(2, $this->transmittalStep($steps)['customer_transmittal']['forms']);
        $xpath = $this->xpath($this->get(route('rfp.show', $request))->assertOk());
        $this->assertSame(2, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-scan-link]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-print-link or @data-transmittal-upload-link or @data-transmittal-prepare-link]')->length);
        $this->assertSame(route('customer-transmittals.preview', $firstForm), $this->transmittalStep($steps)['customer_transmittal']['forms'][0]['scan_url']);
    }

    public function test_imported_registration_renders_the_same_prepared_form_actions_in_vehicle_and_shared_timeline(): void
    {
        $record = $this->record(['imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }
        $form = $this->form(collect([$record]));
        foreach ([route('lto.show', $record), route('rfp.timeline', ['selected_rfp' => -$record->id])] as $url) {
            $xpath = $this->xpath($this->get($url)->assertOk()->assertSee($form->reference()));
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline and @data-transmittal-stage="current"]//a[@data-transmittal-form-link]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-customer-transmittal-timeline]//a[@data-transmittal-upload-link]')->length);
        }
    }

    public function test_form_links_do_not_expose_a_group_with_other_dealers_vehicles(): void
    {
        [, $records] = $this->registration();
        $foreign = $this->record(['branch' => 'HONDA PASIG']);
        $form = $this->form(collect([$records->first(), $foreign]), true);
        $this->actingAs($this->dealer);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($records->first()->fresh(), $this->dealer);
        $this->assertSame('completed', $this->transmittalStep($steps)['status']);
        $this->assertSame([], $this->transmittalStep($steps)['customer_transmittal']['forms']);
        $this->get(route('lto.show', $records->first()))->assertOk()->assertDontSee($form->reference());
    }

    public function test_a_missing_request_vehicle_cannot_disappear_from_the_transmittal_completion_count(): void
    {
        [$request, $records] = $this->registration();
        $this->form(collect([$records->first()]), true);
        $request->items()->where('lto_record_id', $records->last()->id)->update(['lto_record_id' => null]);
        $step = $this->transmittalStep(app(RequestTimelineService::class)->getTimelineSteps($request->fresh(), $this->staff));
        $this->assertNotSame('completed', $step['status']);
        $this->assertSame(2, $step['customer_transmittal']['total']);
        $this->assertSame(1, $step['customer_transmittal']['transmitted']);
    }

    private function registration(): array
    {
        $records = collect([$this->record(), $this->record()]);
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-TIMELINE-'.Str::uuid(), 'request_series_code' => 'HON-NCR-CT-'.Str::random(6),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'status' => 'Registered', 'closed_at' => now(),
            'from_region' => 'NCR', 'brand' => 'HONDA', 'requested_by' => $this->staff->id, 'requested_date' => now(),
        ]);
        foreach ($records as $record) {
            $item = $request->items()->create(['lto_record_id' => $record->id, 'has_physical_plate' => true, 'amount' => 100]);
            foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
                $item->registrationDocuments()->create($this->document($type));
            }
        }

        return [$request, $records];
    }

    private function record(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'TRANSMITTAL TIMELINE CUSTOMER', 'cs_no' => 'CT-TIMELINE-'.Str::uuid(),
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'created_by' => $this->staff->id, 'transmittal_type' => 'Cash',
        ], $overrides));
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
    }

    private function form(Collection $records, bool $transmitted = false): CustomerTransmittal
    {
        $form = CustomerTransmittal::create([
            'type' => 'cash', 'status' => $transmitted ? 'Transmitted' : 'Pending', 'prepared_by' => $this->staff->id,
            'prepared_by_name' => $this->staff->name, 'records_count' => $records->count(),
            'vehicles' => $records->map(fn ($record) => ['id' => $record->id])->all(),
            'path' => $transmitted ? 'signed.pdf' : null, 'transmitted_at' => $transmitted ? now() : null,
        ]);
        $records->each(fn ($record) => $record->update(['customer_transmittal_id' => $form->id]));

        return $form;
    }

    private function transmittalStep(array $steps): array
    {
        return collect($steps)->first(fn (array $step) => in_array($step['title'], ['Customer Transmittal', 'Dealer Transmittal'], true));
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
