<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TwoStageDealerReceivingTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        Storage::disk('registration_documents')->put('proof.pdf', '%PDF-1.4 proof');
    }

    public function test_or_cr_receiving_unlocks_at_step_five_and_plate_receiving_completes_the_request(): void
    {
        [$record, $request] = $this->registration(false);
        $this->transmit($record);
        $this->actingAs($this->dealer);
        $page = $this->get(route('lto.show', $record))->assertOk()->assertSee('OR/CR Transmittal')->assertSee('With Physical Plate');
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'or_cr']))->assertOk()
            ->assertSee('<span class="status-badge">Transmitting OR/CR</span>', false)
            ->assertDontSee('Incomplete Transmittal');
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(0, $xpath->query('//*[@id="dealer-receipt-documents"]//div[@inert]')->length);
        $this->assertSame('true', $xpath->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-can-confirm)'));
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//fieldset[@disabled]')->length);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $this->dealer);
        $step = collect($steps)->firstWhere('title', 'Customer Transmittal');
        $this->assertSame(5, $step['step_number']);
        $this->assertSame('current', $step['status']);
        $this->assertSame('pending', collect($steps)->firstWhere('title', 'Dealer Receipt Confirmation')['status']);
        $this->assertTrue(collect($steps)->firstWhere('title', 'Dealer Receipt Confirmation')['dealer_receipts'][0]['can_confirm']);
        $this->patchJson(route('lto.receipt-confirmation.update', $record), ['received_or' => true, 'received_cr' => true, 'received_plate' => true])->assertUnprocessable();
        $this->assertNull($record->fresh()->dealer_received_plate_at);

        $record->dealerReceiptDocuments()->create(['document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'registration_documents', 'path' => 'proof.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 20]);
        $this->patch(route('lto.receipt-confirmation.update', $record), ['received_or' => true, 'received_cr' => true, 'received_plate' => false,
            'receipt_remarks' => 'Registration documents delivered'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($message) => str_contains($message, 'Pending Transmittal'));
        $this->assertTrue($record->fresh()->dealerReceiptPartiallyComplete());
        $this->assertFalse($record->fresh()->dealerReceiptComplete());
        $this->assertNull($record->fresh()->dealer_receipt_completed_at);
        $timestamps = $record->fresh()->only(['dealer_received_or_at', 'dealer_received_cr_at']);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Pending Transmittal', $workflow->vehicleDisplayStatus($record->fresh(), $this->dealer));
        $this->assertSame('Pending Transmittal', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
        $this->get(route('lto.show', $record))->assertOk()->assertSee('data-stage="or_cr"', false)->assertSee('Pending Transmittal');
        $this->get(route('rfp.show', $request))->assertOk()->assertSee('PENDING TRANSMITTAL');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 0)
            ->assertViewHas('ltoTransmittalPendingCount', 1)
            ->assertViewHas('transmittedCount', 0)->assertViewHas('completedVehicleCount', 0);
        $this->get(route('lto.index', ['transmittal_status' => 'pending_transit']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);

        $this->actingAs($this->staff)->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();
        $this->transmit($record->fresh());
        $this->actingAs($this->dealer);
        $platePage = $this->get(route('lto.show', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk();
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk()
            ->assertSee('<span class="status-badge">Transmitting Physical Plate</span>', false)
            ->assertSee('aria-label="Checked box for Vehicle Physical Plate"', false)
            ->assertDontSee('Registration documents delivered');
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'or_cr']))->assertOk()
            ->assertSee('<span class="status-badge">Transmitting OR/CR</span>', false)
            ->assertSee('Registration documents delivered');
        $plateXpath = $this->xpath($platePage->getContent());
        $this->assertSame('true', $plateXpath->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-plate-follow-up)'));
        $this->assertSame(0, $plateXpath->query('//*[@id="dealer-receipt-documents"]//div[@inert]')->length);
        $this->post(route('lto.receipt-documents.upload', $record), ['transmittal_stage' => 'plate', 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('plate-receipt.pdf', '%PDF-1.4 signed plate receipt')])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->patch(route('lto.receipt-confirmation.update', $record), ['received_or' => false, 'received_cr' => false, 'received_plate' => true,
            'receipt_remarks' => 'Plate delivered separately'])
            ->assertSessionHasNoErrors();
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk()
            ->assertSee('Plate delivered separately')->assertDontSee('Registration documents delivered');
        $this->assertEquals($timestamps, $record->fresh()->only(array_keys($timestamps)));
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertFalse($record->fresh()->dealerReceiptPartiallyComplete());
        $this->assertSame('COMPLETED', $workflow->requestDisplayStatus($request->fresh(), $this->dealer));
    }

    public function test_every_role_sees_one_transmittal_milestone_and_combined_records_keep_the_existing_flow(): void
    {
        [$partial, $request] = $this->registration(false);
        $this->transmit($partial);
        foreach ([$this->staff, $this->dealer,
            User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']),
            User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active'])] as $user) {
            $this->actingAs($user);
            $vehiclePage = $this->get(route('lto.show', $partial))->assertOk();
            if ($user->isDealers()) {
                $vehiclePage->assertSee('data-transmittal-stages', false)->assertSee('Two-step Transmittal');
            } else {
                $vehiclePage->assertDontSee('data-transmittal-stages', false)->assertDontSee('Two-step Transmittal');
            }
            $service = app(RequestTimelineService::class);
            foreach ([$service->getVehicleTimelineSteps($partial->fresh(), $user), $service->getTimelineSteps($request->fresh(), $user)] as $steps) {
                $transmittals = collect($steps)->filter(fn ($step) => isset($step['customer_transmittal']));
                $this->assertCount(1, $transmittals);
                $this->assertSame($user->isDealerPortalViewer() ? 'Customer Transmittal' : 'Dealer Transmittal', $transmittals->first()['title']);
                $this->assertNotContains('Physical Plate Transmittal', array_column($steps, 'title'));
                $this->assertSame(range(1, count($steps)), array_column($steps, 'step_number'));
            }
            foreach ([route('lto.show', $partial), route('rfp.show', $request), route('rfp.timeline'), route('customer-transmittals.show', $partial->fresh()->customerTransmittal)] as $url) {
                $page = $this->get($url)->assertOk();
                $this->assertSame(1, $this->xpath($page->getContent())->query('//*[@data-customer-transmittal-timeline]')->length, $user->role.' '.$url);
            }
        }

        [$combined] = $this->registration(true);
        $this->transmit($combined);
        $this->actingAs($this->dealer)->get(route('lto.show', $combined))->assertOk()
            ->assertSee('OR/CR Plate Transmittal')->assertDontSee('data-transmittal-stage-link', false);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($combined->fresh(), $this->dealer);
        $this->assertCount(6, $steps);
        $this->assertNotContains('Physical Plate Transmittal', array_column($steps, 'title'));
        $combined->update(['has_physical_plate' => false]);
        $page = $this->get(route('lto.show', $combined))->assertOk();
        $this->assertSame('true', $this->xpath($page->getContent())->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-step-1-locked)'));
    }

    public function test_an_unsigned_or_cr_form_keeps_receiving_locked(): void
    {
        [$record] = $this->registration(false);
        $this->actingAs($this->staff);
        app(CustomerTransmittalWorkflow::class)->create($this->staff, [$record->id]);
        $page = $this->actingAs($this->dealer)->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($page->getContent());
        $this->assertSame('true', $xpath->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-step-1-locked)'));
    }

    #[DataProvider('followUpDestinations')]
    public function test_plate_confirmation_releases_pending_transmittals_to_lto_with_the_original_destination(string $destination, string $label): void
    {
        [$record, $request] = $this->registration(false);
        [$waitingRecord] = $this->registration(false);
        $record->update(['outstanding_balance' => 12000, 'transmittal_type' => $destination === 'cash' ? 'Financing' : 'Cash']);
        $this->actingAs($this->staff);
        $transmittals = app(CustomerTransmittalWorkflow::class);
        $initial = $transmittals->create($this->staff, [$record->id], $destination);
        $transmittals->upload($initial, $this->staff, UploadedFile::fake()->createWithContent('or-cr.pdf', '%PDF-1.4 signed OR/CR'));
        $this->transmit($waitingRecord);

        foreach ([$record, $waitingRecord] as $vehicle) {
            $vehicle->dealerReceiptDocuments()->create(['document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
                'disk' => 'registration_documents', 'path' => 'proof.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 20]);
            $this->actingAs($this->dealer)->patch(route('lto.receipt-confirmation.update', $vehicle), [
                'received_or' => true, 'received_cr' => true, 'received_plate' => false,
            ])->assertSessionHasNoErrors();
        }
        $receipt = $record->fresh()->only(['dealer_received_or_at', 'dealer_received_cr_at', 'dealer_receipt_saved_at']);
        $requests = app(LtoRequestWorkflow::class);
        $this->assertSame('Pending Transmittal', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertFalse($transmittals->eligible($record->fresh(), $this->staff));
        $this->actingAs($this->staff)->get(route('customer-transmittals.show', $initial))->assertOk()
            ->assertSee('Awaiting Physical Plate Confirmation')->assertDontSee('data-prepare-plate-transmittal', false);
        $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true, 'physical_plate_confirmed' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('physical_plate_confirmed');
        $this->assertFalse($record->fresh()->has_physical_plate);

        $record->update(['outstanding_balance' => 0]);
        $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true, 'physical_plate_confirmed' => true])
            ->assertOk()->assertJsonPath('display_status', 'Pending Transmittal')->assertJsonPath('ready_for_plate_transmittal', true)
            ->assertJsonPath('request_statuses.'.$request->id, 'Pending Transmittal');
        $this->assertSame('Registered', $request->fresh()->status);
        $this->assertSame('REGISTERED', $request->fresh()->displayStatus());
        $this->assertFalse($record->fresh()->dealerReceiptPartiallyComplete());
        $this->assertEquals($receipt, $record->fresh()->only(array_keys($receipt)));
        $this->assertSame('Pending Transmittal', $requests->requestDisplayStatus($request->fresh(), $this->staff));
        $this->assertTrue($waitingRecord->fresh()->dealerReceiptPartiallyComplete());
        $this->assertFalse($transmittals->eligible($waitingRecord->fresh(), $this->staff));
        [$readyForFirstTransmittal] = $this->registration(true);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $pendingTable = route('lto.index', ['scope' => 'units', 'transmittal_status' => 'pending_transit']);
        $pendingIds = [$record->id, $waitingRecord->id, $readyForFirstTransmittal->id];
        foreach ([$this->staff, $this->dealer] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertViewHas('pendingTransitCount', 3)->assertViewHas('transmittedCount', 0)
                ->assertSee($pendingTable)->assertDontSee('Incomplete Transmittal')->assertDontSee('Partial Completed');
            $table = $this->get($pendingTable)->assertOk();
            $this->assertEqualsCanonicalizing($pendingIds, $table->viewData('rows')->getCollection()->pluck('record.id')->all());
        }
        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 0)
            ->assertDontSee('Physical Plate');
        $this->transmit($readyForFirstTransmittal);
        $pending = $this->get(route('customer-transmittals.index'))->assertOk()->assertSee('TRANSMITTAL OR/CR &amp; Plate - '.$label, false);
        $this->assertSame([$record->id], $pending->viewData('units')->getCollection()->where('transmittal_selectable', true)->values()->modelKeys());

        $header = 'TRANSMITTAL OR/CR & Plate - '.$label;
        $this->get(route('customer-transmittals.create', ['record_ids' => [$record->id]]))->assertOk()->assertSee($header)
            ->assertSee('OR Available')->assertSee('CR Original Copy')->assertSee('CR Photocopy')->assertSee('Physical Plate')
            ->assertDontSee('id="transmittalDestinationSelect"', false);
        $source = $this->get(route('customer-transmittals.show', $initial))->assertOk()->assertSee('data-prepare-plate-transmittal', false);
        $this->assertSame(1, $this->xpath($source->getContent())->query('//*[@data-transmittal-plate-step]//a[@data-prepare-plate-transmittal]')->length);
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id], 'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE])
            ->assertSessionHasNoErrors();
        $followUp = $record->fresh()->physicalPlateTransmittal;
        $this->assertSame($header, $followUp->header());
        $this->assertSame($initial->id, $record->fresh()->customer_transmittal_id);
        $source = $this->get(route('customer-transmittals.show', $initial))->assertOk()->assertSee($header)->assertSee('Pending Signed Scan');
        $this->assertSame(1, $this->xpath($source->getContent())->query('//*[@data-transmittal-plate-step]//form[@data-plate-transmittal-upload and @action="'.route('customer-transmittals.upload', $followUp).'"]')->length);
        $pending = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending']))->assertOk();
        $pending->assertSee(route('customer-transmittals.show', $followUp));
        $this->assertSame(1, $this->xpath($pending->getContent())->query('//tr[@data-record-id="'.$record->id.'"]')->length);
        $this->get(route('customer-transmittals.show', $followUp))->assertOk()->assertSee($header);
        $this->post(route('customer-transmittals.upload', $followUp), [
            'document' => UploadedFile::fake()->createWithContent('plate.pdf', '%PDF-1.4 signed plate'),
        ])->assertSessionHasNoErrors();
        $this->assertSame('Transmitted', $requests->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->assertEquals($receipt, $record->fresh()->only(array_keys($receipt)));
        $this->actingAs($this->dealer)->post(route('lto.receipt-documents.upload', $record), ['transmittal_stage' => 'plate', 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('plate-receipt.pdf', '%PDF-1.4 signed plate receipt')])->assertSessionHasNoErrors();
        $this->actingAs($this->dealer)->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => false, 'received_cr' => false, 'received_plate' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertSame('COMPLETED', $requests->requestDisplayStatus($request->fresh(), $this->dealer));
    }

    public static function followUpDestinations(): array
    {
        return [['cash', 'Dealer'], ['financing', 'CNC']];
    }

    public function test_each_receiving_stage_has_its_own_recipient_signed_receipt_and_confirmation(): void
    {
        [$record] = $this->registration(false);
        $this->transmit($record);
        $this->actingAs($this->dealer);
        $primaryPayload = ['transmittal_stage' => 'or_cr', 'received_or' => true, 'received_cr' => true,
            'received_cr_photocopy' => true, 'received_plate' => false, 'dealer_received_by' => 'customer'];
        $primaryPage = $this->get(route('lto.show', ['record' => $record, 'transmittal_stage' => 'or_cr']))->assertOk();
        foreach (['Official Receipt', 'CR Photocopy', 'CR Original Copy', 'Physical Plate'] as $label) $primaryPage->assertSee($label);
        $this->assertSame(4, $this->xpath($primaryPage->getContent())->query('//form[@data-dealer-receipt-form]//input[@type="checkbox"]')->length);
        $this->post(route('lto.receipt-documents.upload', $record), ['transmittal_stage' => 'or_cr', 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('or-cr-receipt.pdf', '%PDF-1.4 ORCR receipt')])->assertSessionHasNoErrors();
        $this->patch(route('lto.receipt-confirmation.update', $record), $primaryPayload)->assertSessionHasNoErrors();
        $primaryState = $record->fresh()->dealer_receiving_stages['or_cr'];
        $primaryTimestamps = $record->fresh()->only(['dealer_received_or_at', 'dealer_received_cr_at', 'dealer_receipt_saved_at']);
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'or_cr']))->assertOk()
            ->assertSee('OR/CR Transmittal')->assertSee($record->fresh()->customerTransmittal->reference());

        $this->actingAs($this->staff)->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true, 'physical_plate_confirmed' => true])->assertOk();
        $this->transmit($record->fresh());
        $this->actingAs($this->dealer);
        $platePage = $this->get(route('lto.show', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk();
        $xpath = $this->xpath($platePage->getContent());
        $this->assertSame('false', $xpath->evaluate('string(//*[@id="dealer-receipt-documents"]/@data-saved)'));
        $this->assertSame(3, $xpath->query('//*[@data-dealer-step]')->length);
        $this->assertSame(4, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox"]')->length);
        $this->assertSame(4, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="checkbox" and @checked]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-dealer-receipt-form]//label[@hidden]')->length);
        $platePage->assertDontSee('or-cr-receipt.pdf');
        $this->patch(route('lto.receipt-confirmation.update', $record), $primaryPayload)->assertConflict();
        $platePayload = [...$primaryPayload, 'transmittal_stage' => 'plate', 'received_plate' => true, 'dealer_received_by' => 'representative'];
        $this->patchJson(route('lto.receipt-confirmation.update', $record), $platePayload)->assertUnprocessable();
        $this->patchJson(route('lto.receipt-recipient.update', $record), ['transmittal_stage' => 'plate', 'dealer_received_by' => 'representative'])->assertOk();
        $this->assertSame('customer', $record->fresh()->dealerReceivedBy());
        foreach ([DealerReceiptDocument::SIGNED_RECEIPT, DealerReceiptDocument::AUTHORIZATION_LETTER] as $type) {
            $this->post(route('lto.receipt-documents.upload', $record), ['transmittal_stage' => 'plate', 'document_type' => $type,
                'document' => UploadedFile::fake()->createWithContent('plate-'.$type.'.pdf', '%PDF-1.4 plate receipt')])->assertSessionHasNoErrors();
        }
        $this->get(route('lto.receipt', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk()
            ->assertSee('With Physical Plate')->assertSee('Authorized Representative')->assertSee($record->fresh()->physicalPlateTransmittal->reference());
        $this->get(route('lto.receipt.pdf', ['record' => $record, 'transmittal_stage' => 'plate']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->patch(route('lto.receipt-confirmation.update', $record), $platePayload)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertSame($primaryState, $record->fresh()->dealer_receiving_stages['or_cr']);
        $this->assertEquals($primaryTimestamps, $record->fresh()->only(array_keys($primaryTimestamps)));
        $this->post(route('lto.receipt-confirmation.undo', $record), ['transmittal_stage' => 'plate', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertNull($record->fresh()->dealer_received_plate_at);
        $this->assertTrue($record->fresh()->dealerOrCrReceiptComplete());
        $this->assertSame($primaryState, $record->fresh()->dealer_receiving_stages['or_cr']);
    }

    public function test_step_two_requires_saved_first_receipts_for_every_selected_vehicle(): void
    {
        [$first, $request] = $this->registration(false);
        [$second] = $this->registration(false);
        $request->update(['request_series_code' => 'Hon NCR 11 013 26']);
        $this->transmit($first);
        $this->transmit($second);
        foreach ([$first, $second] as $record) {
            $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true, 'physical_plate_confirmed' => true])->assertOk();
        }
        $workflow = app(CustomerTransmittalWorkflow::class);
        $initial = $first->fresh()->customerTransmittal;
        $this->assertFalse($first->fresh()->isReadyForPhysicalPlateTransmittal());
        $this->assertFalse($workflow->eligible($first->fresh(), $this->staff));
        $this->get(route('customer-transmittals.create', ['record_ids' => [$first->id]]))
            ->assertRedirect()->assertSessionHas('error', fn ($error) => str_contains($error, 'Save Received Items'));
        $this->postJson(route('customer-transmittals.store'), ['record_ids' => [$first->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('record_ids');

        $page = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'forms']))->assertOk();
        $xpath = $this->xpath($page->getContent());
        $row = '//tr[@data-record-id="'.$first->id.'"]';
        $customer = $row.'//td[@data-vehicle-field="customer"]';
        $this->assertSame(1, $xpath->query($customer.'//a[@href="'.route('rfp.show', $request).'"]')->length);
        $this->assertSame(1, $xpath->query($customer.'//a[@href="'.route('customer-transmittals.show', $initial).'"]')->length);
        $this->assertSame(1, $xpath->query($row.'//button[@data-plate-transmittal-locked and @disabled]')->length);
        $this->get(route('customer-transmittals.show', $initial))->assertOk()
            ->assertDontSee('data-prepare-plate-transmittal', false);

        $this->saveFirstReceipt($first);
        $this->actingAs($this->staff);
        $this->assertTrue($first->fresh()->isReadyForPhysicalPlateTransmittal());
        $this->assertTrue($workflow->eligible($first->fresh(), $this->staff));
        $this->assertFalse($workflow->eligible($second->fresh(), $this->staff));
        $vehicleTable = $this->get(route('lto.index', ['scope' => 'units']))->assertOk();
        $vehicleTableXpath = $this->xpath($vehicleTable->getContent());
        $prepareUrl = route('customer-transmittals.create', ['record_ids' => [$first->id]]);
        $this->assertSame(1, $vehicleTableXpath->query($row)->length);
        $this->assertSame(0, $vehicleTableXpath->query($row.'//a[@href="'.$prepareUrl.'" or @data-prepare-transmittal]')->length);
        $this->postJson(route('customer-transmittals.store'), ['record_ids' => [$first->id, $second->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('record_ids');
        $this->assertDatabaseCount('customer_transmittals', 2);
        $page = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'forms']))->assertOk();
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(1, $xpath->query($row.'//a[@data-prepare-plate-transmittal]')->length);
        $this->get(route('customer-transmittals.show', $initial))->assertOk()
            ->assertSee('data-prepare-plate-transmittal', false);

        $this->saveFirstReceipt($second);
        $this->actingAs($this->staff);
        $followUp = $workflow->create($this->staff, [$first->id, $second->id]);
        $this->assertTrue($followUp->isPhysicalPlate());
        $this->post(route('customer-transmittals.upload', $followUp), [
            'document' => UploadedFile::fake()->createWithContent('plate.pdf', '%PDF-1.4 signed plate'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($followUp->fresh()->isTransmitted());
    }

    public function test_existing_step_two_form_cannot_transmit_if_any_first_receipt_is_unsaved(): void
    {
        [$first] = $this->registration(false);
        [$second] = $this->registration(false);
        foreach ([$first, $second] as $record) {
            $this->transmit($record);
            $this->patchJson(route('lto.physical-plate.update', $record), ['has_physical_plate' => true, 'physical_plate_confirmed' => true])->assertOk();
            $this->saveFirstReceipt($record);
        }
        $this->actingAs($this->staff);
        $followUp = app(CustomerTransmittalWorkflow::class)->create($this->staff, [$first->id, $second->id]);
        // Cover pending forms created before the dealer receipt prerequisite was enforced.
        $second->update(['dealer_receipt_saved_at' => null]);
        $this->postJson(route('customer-transmittals.upload', $followUp), [
            'document' => UploadedFile::fake()->createWithContent('plate.pdf', '%PDF-1.4 signed plate'),
        ])->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->assertFalse($followUp->fresh()->isTransmitted());
        $this->assertNull($followUp->fresh()->path);
        $page = $this->get(route('customer-transmittals.show', $followUp))->assertOk()->assertViewHas('canUpload', false);
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(0, $xpath->query('//form[@id="signedTransmittalForm"]')->length);
        $page = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending']))->assertOk();
        $xpath = $this->xpath($page->getContent());
        $this->assertSame(2, $xpath->query('//button[@data-plate-transmittal-locked and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//a[@href="'.route('customer-transmittals.show', $followUp).'#signedTransmittal"]')->length);
    }

    private function saveFirstReceipt(LtoRecord $record): void
    {
        $record->dealerReceiptDocuments()->create([
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT, 'disk' => 'registration_documents',
            'path' => 'proof.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
        ]);
        $this->actingAs($this->dealer)->patch(route('lto.receipt-confirmation.update', $record), [
            'transmittal_stage' => 'or_cr', 'received_or' => true, 'received_cr' => true, 'received_plate' => false,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue($record->fresh()->dealerReceiptSaved());
    }

    private function registration(bool $plate): array
    {
        $record = LtoRecord::create(['brand' => 'HONDA', 'model' => 'CITY', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'cs_no' => 'TWO-'.Str::uuid(), 'customer' => 'Two Stage Customer', 'status' => $plate ? 'Registered' : 'Processing',
            'yana_status' => 'Registered', 'has_physical_plate' => $plate, 'transmittal_type' => 'Cash', 'outstanding_balance' => 0, 'created_by' => $this->staff->id]);
        $request = PaymentRequest::create(['rfp_number' => 'TWO-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'status' => $plate ? 'Registered' : 'Processing', 'from_region' => 'NCR', 'brand' => 'HONDA', 'requested_by' => $this->staff->id, 'requested_date' => now()]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'amount' => 100]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create(['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20]);
        }

        return [$record, $request];
    }

    private function transmit(LtoRecord $record): void
    {
        $this->actingAs($this->staff);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($this->staff, [$record->id]);
        $workflow->upload($form, $this->staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
