<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerTransmittalRowActionTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'customer_transmittal_row_action_'.Str::lower(Str::random(12));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    #[DataProvider('processingRoles')]
    public function test_pending_transit_row_has_no_prepare_action_or_inline_selection(string $role): void
    {
        $user = $this->processor($role);
        $record = $this->readyRecord($user);
        $page = $this->get(route('lto.index'))->assertOk();
        $xpath = $this->xpath($page);
        $row = '//*[@id="lto-vehicle-row-'.$record->id.'"]';
        $prepareUrl = route('customer-transmittals.create', ['record_ids' => [$record->id]]);

        $this->assertSame('Completed Registration', trim($xpath->evaluate('string('.$row.'//*[@data-vehicle-status-badge])')));
        $this->assertSame(0, $xpath->query($row.'//a[@href="'.$prepareUrl.'" or @data-prepare-transmittal]')->length);
        $this->assertSame(0, $xpath->query($row.'//input[@data-transmittal-select]')->length);
        $this->assertSame(0, $xpath->query($row.'//*[@data-view-transmittal]')->length);
        $this->assertSame(0, $xpath->query('//select[@data-transmittal-mode]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-transmittal-form]')->length);
        $this->assertDatabaseEmpty('customer_transmittals');
    }

    #[DataProvider('processingRoles')]
    public function test_reserved_pending_row_opens_its_existing_form_and_has_no_prepare_action(string $role): void
    {
        $user = $this->processor($role);
        $record = $this->readyRecord($user);
        $form = app(CustomerTransmittalWorkflow::class)->create($user, [$record->id]);
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $row = '//*[@id="lto-vehicle-row-'.$record->id.'"]';
        $existingAction = $row.'//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-request-chip ")]/a[@data-view-transmittal]';

        $this->assertSame('Pending Transmittal (LTO)', trim($xpath->evaluate('string('.$row.'//*[@data-vehicle-status-badge])')));
        $this->assertSame(0, $xpath->query($existingAction)->length);
        $this->assertSame(0, $xpath->query($row.'//*[@data-prepare-transmittal]')->length);

        $transmittalXpath = $this->xpath($this->get(route('customer-transmittals.index'))->assertOk());
        $transmittalRow = '//tr[@data-record-id="'.$record->id.'"]';
        $transmittalAction = $transmittalRow.'//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-requests-wrapper ")]//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-request-chip ")]/a[@data-view-transmittal]';
        $this->assertSame(1, $transmittalXpath->query($transmittalAction)->length);
        $this->assertSame(route('customer-transmittals.show', $form), $transmittalXpath->evaluate('string('.$transmittalAction.'/@href)'));
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertSee($form->reference());
        $this->assertDatabaseCount('customer_transmittals', 1);
    }

    public function test_transmitted_partially_registered_and_blocked_rows_have_no_prepare_action(): void
    {
        $user = $this->processor(User::ROLE_LTO_STAFF);
        $ongoing = $this->readyRecord($user, ['has_physical_plate' => false]);
        $shortPayment = $this->readyRecord($user, ['short_payment_amount' => 500, 'short_payment_status' => 'For Approval']);
        $transfer = $this->readyRecord($user, [
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU',
        ]);
        $transmitted = $this->readyRecord($user);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($user, [$transmitted->id]);
        $workflow->upload($form, $user, UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned transmittal"));
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk());

        foreach ([$ongoing, $shortPayment, $transfer, $transmitted] as $record) {
            $row = '//*[@id="lto-vehicle-row-'.$record->id.'"]';
            $this->assertSame(1, $xpath->query($row)->length);
            $this->assertSame(0, $xpath->query($row.'//*[@data-prepare-transmittal]')->length);
        }
        $this->assertSame('Pending Transmittal (Dealer)', trim($xpath->evaluate('string(//*[@id="lto-vehicle-row-'.$transmitted->id.'"]//*[@data-vehicle-status-badge])')));

        $transmitted->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $completedXpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $this->assertSame('Completed Transmittal', trim($completedXpath->evaluate('string(//*[@id="lto-vehicle-row-'.$transmitted->id.'"]//*[@data-vehicle-status-badge])')));
    }

    public function test_dealer_cannot_prepare_a_transmittal_from_a_pending_transit_row(): void
    {
        $staff = $this->processor(User::ROLE_LTO_STAFF);
        $record = $this->readyRecord($staff);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $xpath = $this->xpath($this->actingAs($dealer)->get(route('lto.index'))->assertOk());
        $row = '//*[@id="lto-vehicle-row-'.$record->id.'"]';

        $this->assertSame(1, $xpath->query($row)->length);
        $this->assertSame('Pending Transmittal (LTO)', trim($xpath->evaluate('string('.$row.'//*[@data-vehicle-status-badge])')));
        $this->assertSame(0, $xpath->query($row.'//*[@data-prepare-transmittal] | '.$row.'//input[@data-transmittal-select]')->length);
        $this->assertDatabaseEmpty('customer_transmittals');
    }

    #[DataProvider('processingRoles')]
    public function test_vehicle_and_registration_show_pages_keep_their_prepare_transmittal_links(string $role): void
    {
        $user = $this->processor($role);
        $record = $this->readyRecord($user, ['imported_closed_at' => null, 'imported_closed_by' => null]);
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-ROW-RFP-'.Str::uuid(), 'request_series_code' => 'CT-ROW-'.Str::random(10),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Registered', 'requested_by' => $user->id, 'requested_date' => now()->toDateString(),
        ]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'amount' => 0, 'has_physical_plate' => true]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create($this->document($record, $type));
        }
        $vehicleDestination = route('customer-transmittals.create', ['record_ids' => [$record->id]]);
        $xpath = $this->xpath($this->get(route('lto.show', $record))->assertOk());
        $this->assertSame(1, $xpath->query('//a[@href="'.$vehicleDestination.'" and normalize-space(.)="Prepare Dealer Transmittal"]')->length);

        $rfpDestination = route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal', 'search' => $request->request_series_code]);
        $xpath = $this->xpath($this->get(route('rfp.show', $request))->assertOk());
        $this->assertSame(1, $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," rfp-registration-message ")]//a[@href="'.$rfpDestination.'" and normalize-space(.)="Prepare Dealer Transmittal"]')->length);
    }

    public static function processingRoles(): array
    {
        return ['LTO Staff' => [User::ROLE_LTO_STAFF], 'LTO Supervisor' => [User::ROLE_LTO_SUPERVISOR]];
    }

    private function processor(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($user);

        return $user;
    }

    private function readyRecord(User $user, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY RS',
            'customer' => 'CUSTOMER TRANSMITTAL ROW ACTION', 'cs_no' => 'CT-ROW-'.Str::uuid(),
            'engine_no' => 'CT-ROW-ENGINE', 'chassis_no' => 'CT-ROW-CHASSIS',
            'status' => 'Registered', 'yana_status' => 'Registered', 'has_physical_plate' => true,
            'transmittal_type' => 'Cash', 'created_by' => $user->id,
            'imported_closed_at' => now(), 'imported_closed_by' => $user->id,
        ], $overrides));
        if ($record->imported_closed_at) {
            foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
                $record->importedRegistrationDocuments()->create($this->document($record, $type));
            }
        }

        return $record;
    }

    private function document(LtoRecord $record, string $type): array
    {
        $path = 'registration/'.$record->id.'/'.$type.'.pdf';
        Storage::disk($this->disk)->put($path, '%PDF-1.4 registration proof');

        return ['document_type' => $type, 'disk' => $this->disk, 'path' => $path,
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 27];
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
