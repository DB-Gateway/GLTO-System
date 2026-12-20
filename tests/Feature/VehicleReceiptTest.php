<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class VehicleReceiptTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('proof.pdf', '%PDF-1.4 registration proof');
        $this->dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'brand' => null,
            'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($this->dealer);
    }

    #[DataProvider('closedStatuses')]
    public function test_closed_registration_with_its_own_or_and_cr_has_receipt_actions_and_preview(string $status): void
    {
        $record = $this->record();
        $request = $this->registration($record, ['status' => $status]);
        $this->documents($request->items()->sole());

        $response = $this->get(route('lto.receipt', $record))->assertOk();
        $response->assertSee($record->customer)
            ->assertSee($record->cs_no)
            ->assertSee($record->engine_no)
            ->assertSee($request->request_series_code)
            ->assertSee('Transmitting OR/CR & Plate')
            ->assertSee('LTO Official Receipt')
            ->assertSee('LTO Certificate of Registration')
            ->assertSee('Vehicle registration details')
            ->assertSee('Vehicle Physical Plate')
            ->assertSee('Received the following:')
            ->assertSee('Received by:')
            ->assertDontSee('Description')
            ->assertDontSee('Processing fees')
            ->assertDontSee('>Branch<', false)
            ->assertDontSee('>Area<', false)
            ->assertSee('class="rfp-security-watermark"', false)
            ->assertViewHas('watermark', asset(config('registration-documents.watermark')))
            ->assertDontSee('Processing Lifecycle')
            ->assertDontSee('timeline-table')
            ->assertDontSee('Step 1:')
            ->assertDontSee('Payment mode');

        $index = $this->get(route('lto.index'))->assertOk();
        $this->assertReceiptAction($index, $record, true);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, true);
    }

    public static function closedStatuses(): array
    {
        return ['registered' => ['Registered'], 'closed' => ['Closed'], 'legacy completed' => ['Completed'], 'finished registration with transmitted customer documents' => ['Finished']];
    }

    public function test_receipt_pdf_is_a_real_document_available_inline_and_as_a_download(): void
    {
        $record = $this->record(['customer' => 'Receipt PDF Customer', 'cs_no' => 'RECEIPT-PDF-CS']);
        $request = $this->registration($record);
        $this->documents($request->items()->sole());

        $inline = $this->get(route('lto.receipt.pdf', $record))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline;', $inline->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $inline->getContent());
        $parsed = (new Parser)->parseContent($inline->getContent());
        $this->assertCount(1, $parsed->getPages());
        $this->assertStringContainsString($record->customer, $parsed->getText());
        $this->assertStringContainsString($record->cs_no, $parsed->getText());
        $this->assertStringNotContainsString('PROCESSING LIFECYCLE', $parsed->getText());
        $this->assertStringNotContainsString('Step 1:', $parsed->getText());
        $this->assertStringNotContainsString('Payment mode', $parsed->getText());
        $this->assertStringContainsString('LTO Official Receipt', $parsed->getText());
        $this->assertStringContainsString('LTO Certificate of Registration', $parsed->getText());
        $this->assertStringContainsString('Vehicle Physical Plate', $parsed->getText());
        $this->assertStringContainsString('Received by:', $parsed->getText());
        $this->assertStringNotContainsString('Description', $parsed->getText());
        $this->assertStringNotContainsString('Branch', $parsed->getText());
        $this->assertStringNotContainsString('Area', $parsed->getText());
        $this->assertNotEmpty($parsed->getObjectsByType('XObject', 'Image'));

        $download = $this->get(route('lto.receipt.pdf', [$record, 'download' => 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload();
        $this->assertStringStartsWith('%PDF-', $download->getContent());
        $this->assertStringContainsString($record->cs_no, (new Parser)->parseContent($download->getContent())->getText());
    }

    #[DataProvider('openStatuses')]
    public function test_open_and_ongoing_registration_cannot_print_even_with_both_documents(string $status): void
    {
        $record = $this->record(['status' => 'Funds Requested', 'yana_status' => 'For Request']);
        $request = $this->registration($record, [
            'status' => $status,
        ]);
        $this->documents($request->items()->sole());

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, false);
    }

    public static function openStatuses(): array
    {
        return array_map(fn ($status) => [$status], array_diff(PaymentRequest::STATUSES, ['Registered', 'Completed', 'Closed', 'Finished']));
    }

    public function test_for_request_unrequested_vehicle_cannot_print(): void
    {
        $record = $this->record([
            'status' => 'Encoded',
            'yana_status' => 'For Request',
        ]);

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, false);
    }

    public function test_for_short_payment_vehicle_cannot_print_even_with_closed_registration_and_documents(): void
    {
        $record = $this->record([
            'status' => 'For Short Payment',
            'short_payment_status' => 'For Short Payment',
            'short_payment_amount' => 750.00,
        ]);
        $request = $this->registration($record);
        $this->documents($request->items()->sole());

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, false);
    }

    #[DataProvider('missingDocumentPairs')]
    public function test_closed_vehicle_requires_both_documents(bool $imported, array $types): void
    {
        $record = $this->record($imported ? ['imported_closed_at' => now()] : []);
        if ($imported) {
            $this->importedDocuments($record, $types);
        } else {
            $request = $this->registration($record);
            $this->documents($request->items()->sole(), $types);
        }

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, false);
    }

    public static function missingDocumentPairs(): array
    {
        return [
            'registration missing both' => [false, []],
            'registration missing CR' => [false, [VehicleRegistrationDocument::OFFICIAL_RECEIPT]],
            'registration missing OR' => [false, [VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION]],
            'import missing both' => [true, []],
            'import missing CR' => [true, [ImportedRegistrationDocument::OFFICIAL_RECEIPT]],
            'import missing OR' => [true, [ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION]],
        ];
    }

    public function test_another_vehicle_in_the_same_closed_request_cannot_supply_the_document_pair(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $other = $this->record();
        $otherItem = $request->items()->create([
            'lto_record_id' => $other->id, 'item_description' => 'Other vehicle registration', 'amount' => 2250,
        ]);
        $this->documents($otherItem);

        $this->assertReceiptUnavailable($record);
        $index = $this->get(route('lto.index'))->assertOk();
        $this->assertReceiptAction($index, $record, false);
        $this->assertReceiptAction($index, $other, false);
    }

    public function test_documents_from_different_requests_cannot_be_combined_into_a_complete_pair(): void
    {
        $record = $this->record();
        $first = $this->registration($record);
        $second = $this->registration($record);
        $this->documents($first->items()->sole(), [VehicleRegistrationDocument::OFFICIAL_RECEIPT]);
        $this->documents($second->items()->sole(), [VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION]);

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
    }

    public function test_closed_record_flags_do_not_bypass_an_open_registration(): void
    {
        $record = $this->record();
        $request = $this->registration($record, ['status' => 'Processing']);
        $this->documents($request->items()->sole());

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
    }

    public function test_registration_documents_awaiting_correction_cannot_be_printed(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $item = $request->items()->sole();
        $this->documents($item);
        $item->update(['registration_correction_requested_at' => now()]);

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);
    }

    public function test_active_short_payment_request_blocks_printing_until_paid(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $this->documents($request->items()->sole());
        $shortPayment = $this->registration($record, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'status' => 'For Approval',
        ]);

        $this->assertReceiptUnavailable($record);
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, false);

        $shortPayment->update(['status' => 'Paid']);
        $record->update(['short_payment_status' => 'Paid', 'short_payment_amount' => 750]);
        $this->get(route('lto.receipt', $record))->assertOk();
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, true);
    }

    public function test_receipt_acknowledges_documents_without_fee_descriptions_or_amounts(): void
    {
        $record = $this->record();
        $request = $this->registration($record, ['total_amount' => 12349]);
        $item = $request->items()->sole();
        $item->update([
            'amount' => 2350,
            'unit_snapshot' => [
                'lto_fee' => 1500, 'pnp_fee' => 500, 'misc_fee' => 250,
                'additional_fees' => [['item_name' => 'Registration adjustment', 'amount' => 100]],
            ],
        ]);
        $this->documents($item);
        $other = $this->record();
        $otherItem = $request->items()->create([
            'lto_record_id' => $other->id, 'item_description' => 'Other vehicle registration', 'amount' => 9999,
        ]);
        $this->documents($otherItem);
        $record->update(['lto_fee' => 50000, 'pnp_fee' => 20000]);

        $this->get(route('lto.receipt', $record))->assertOk()
            ->assertViewHas('totalAmount', 2350.0)
            ->assertViewHas('feeLines', fn ($lines) => array_sum(array_column($lines, 'amount')) === 2350.0)
            ->assertDontSee('2,350.00')->assertDontSee('Registration adjustment')
            ->assertDontSee($other->customer)->assertDontSee('12,349.00')->assertDontSee('50,000.00');
    }

    public function test_plate_availability_is_optional_for_a_closed_registration_receipt(): void
    {
        $record = $this->record(['has_physical_plate' => false]);
        $request = $this->registration($record);
        $item = $request->items()->sole();
        $item->update(['has_physical_plate' => true]);
        $this->documents($item);

        $this->get(route('lto.receipt', $record))->assertOk();
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, true);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, true);

        $record->update(['has_physical_plate' => true]);
        $this->get(route('lto.receipt', $record))->assertOk();
        $record->update(['has_physical_plate' => false]);
        $this->get(route('lto.receipt', $record))->assertOk();
    }

    public function test_imported_registration_can_print_without_a_physical_plate(): void
    {
        $record = $this->record(['imported_closed_at' => now(), 'has_physical_plate' => false]);
        $this->importedDocuments($record);

        $this->get(route('lto.receipt', $record))->assertOk();
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, true);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, true);
        $record->update(['has_physical_plate' => true]);
        $this->get(route('lto.receipt', $record))->assertOk();
    }

    public function test_a_missing_physical_plate_does_not_block_receipts_for_a_document_complete_request(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $this->documents($request->items()->sole());
        $other = $this->record(['has_physical_plate' => false]);
        $this->documents($request->items()->create(['lto_record_id' => $other->id, 'amount' => 1]));

        // Receipt printing is document-complete even while physical-plate
        // confirmation remains pending; the request status correctly stays
        // Partially Registered until that operational requirement is met.
        $this->assertSame('Partially Registered', $request->fresh()->displayStatus());
        $this->get(route('lto.receipt', $record))->assertOk();
        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $record, true);
        $this->assertReceiptAction($this->get(route('lto.show', $record))->assertOk(), $record, true);

        $other->update(['has_physical_plate' => true]);
        $this->get(route('lto.receipt', $record))->assertOk();
    }

    public function test_a_newer_on_going_registration_cannot_fall_back_to_an_older_receipt(): void
    {
        $record = $this->record();
        $older = $this->registration($record);
        $this->documents($older->items()->sole());
        $newer = $this->registration($record, ['status' => 'Processing']);

        $this->assertReceiptUnavailable($record);
        $this->documents($newer->items()->sole());
        $this->assertReceiptUnavailable($record);
        $newer->update(['status' => 'Closed']);
        $this->get(route('lto.receipt', $record))->assertOk()->assertSee($newer->request_series_code);
    }

    public function test_dealers_cannot_access_foreign_vehicle_receipts_or_foreign_requests_linked_to_local_vehicles(): void
    {
        $foreign = $this->record(['region' => 'CEBU']);
        $foreignRequest = $this->registration($foreign, ['from_region' => 'CEBU']);
        $this->documents($foreignRequest->items()->sole());

        $localWithForeignRequest = $this->record();
        $hiddenRequest = $this->registration($localWithForeignRequest, ['from_region' => 'CEBU']);
        $this->documents($hiddenRequest->items()->sole());

        $this->assertReceiptUnavailable($foreign);
        $this->assertReceiptUnavailable($localWithForeignRequest);
        $index = $this->get(route('lto.index'))->assertOk();
        $this->assertReceiptAction($index, $foreign, false);
        $this->assertReceiptAction($index, $localWithForeignRequest, false);
    }

    public function test_imported_closed_vehicle_receipts_display_documents_and_watermark(): void
    {
        $complete = $this->record(['status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now()]);
        $this->importedDocuments($complete);

        $response = $this->get(route('lto.receipt', $complete))->assertOk();
        $response->assertSee($complete->cs_no)
            ->assertSee('Imported as Registered')
            ->assertSee('LTO Official Receipt')
            ->assertSee('LTO Certificate of Registration')
            ->assertSee('class="rfp-security-watermark"', false)
            ->assertDontSee('Processing Lifecycle')
            ->assertDontSee('Payment mode');

        $this->assertReceiptAction($this->get(route('lto.index'))->assertOk(), $complete, true);
        $this->assertReceiptAction($this->get(route('lto.show', $complete))->assertOk(), $complete, true);
    }

    #[DataProvider('nonDealerRoles')]
    public function test_non_dealers_have_no_receipt_controls_and_cannot_access_receipt_endpoints(string $role): void
    {
        $user = User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'region' => 'NCR',
            ...($role === User::ROLE_GM ? ['brand' => 'HONDA', 'branch' => 'HONDA MAKATI'] : []),
        ]);
        $record = $this->record(['created_by' => $user->id]);
        $request = $this->registration($record, ['requested_by' => $user->id]);
        $this->documents($request->items()->sole());

        $this->actingAs($user);
        foreach (['lto.index', 'lto.show'] as $route) {
            $response = $this->get(route($route, $route === 'lto.show' ? $record : []))->assertOk();
            $this->assertReceiptAction($response, $record, false);
            $response->assertDontSee('id="vehicle-receipt-modal"', false)
                ->assertDontSee('js/vehicle-receipt.js', false);
        }
        $this->get(route('lto.receipt', $record))->assertForbidden();
        $this->get(route('lto.receipt.pdf', $record))->assertForbidden();
        $this->get(route('lto.receipt.pdf', [$record, 'download' => 1]))->assertForbidden();
    }

    public static function nonDealerRoles(): array
    {
        return [
            'LTO Staff' => [User::ROLE_LTO_STAFF],
            'LTO Supervisor' => [User::ROLE_LTO_SUPERVISOR],
            'LTO Admin' => [User::ROLE_LTO_ADMIN],
            'IT Admin' => [User::ROLE_IT_ADMIN],
            'GM' => [User::ROLE_GM],
        ];
    }

    public function test_printed_receipt_uses_the_saved_recipient_choice(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $this->documents($request->items()->sole());
        $this->patchJson(route('lto.receipt-recipient.update', $record), ['dealer_received_by' => 'representative'])->assertOk();
        $this->get(route('lto.receipt', $record))->assertOk()
            ->assertSee('Authorized Representative')->assertSee('Representative name:');
        $pdf = $this->get(route('lto.receipt.pdf', $record))->assertOk();
        $text = (new Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('Authorized Representative', preg_replace('/\s+/', ' ', $text));
        $this->patchJson(route('lto.receipt-recipient.update', $record), ['dealer_received_by' => 'customer'])->assertOk();
        $page = $this->get(route('lto.receipt', $record))->assertOk()->assertDontSee('Authorized Representative');
        $this->assertStringContainsString($record->customer, $page->getContent());
    }

    public function test_long_multiline_remarks_are_saved_and_printed_on_content_filled_sheets(): void
    {
        $record = $this->record();
        $request = $this->registration($record);
        $this->documents($request->items()->sole());

        $longWord = str_repeat('W', 170);
        $lines = array_map(fn (int $line) => sprintf('Remark line %03d', $line), range(1, 85));
        $remarks = "Received by A & B <dealer>\n".$longWord."\n".implode("\n", $lines);
        $draft = ['received_or' => '1', 'received_cr_photocopy' => '0', 'received_cr' => '0', 'received_plate' => '0', 'receipt_remarks' => $remarks];
        $url = route('lto.receipt', $record);

        $this->post($url, $draft)->assertOk()->assertSee($remarks);
        $this->assertFalse($record->fresh()->dealerReceiptSaved());
        $pdf = $this->post(route('lto.receipt.pdf', $record), $draft)->assertOk();
        $document = (new Parser)->parseContent($pdf->getContent());
        $this->assertCount(2, $document->getPages());
        $text = $document->getText();
        $this->assertStringContainsString($longWord, preg_replace('/\s+/', '', $text));
        preg_match_all('/Remark line \d{3}/', $text, $printedLines);
        $this->assertSame($lines, $printedLines[0]);
        $this->assertStringContainsString('Name and signature', $document->getPages()[1]->getText());

        $this->patch(route('lto.receipt-confirmation.update', $record), $draft)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->dealerReceiptSaved());
        $this->get($url)->assertOk()->assertSee($remarks);
        $this->get(route('lto.show', $record))->assertOk()->assertSee('>'.e($remarks).'</textarea>', false);
    }

    public function test_step_one_and_receipt_use_the_signed_transmittal_checklist_and_share_draft_remarks(): void
    {
        $record = $this->record(['has_physical_plate' => false, 'outstanding_balance' => 1500]);
        $request = $this->registration($record);
        $this->documents($request->items()->sole());
        $record->customerTransmittal->update(['type' => 'financing', 'vehicles' => [[
            'id' => $record->id, 'transmittal_type' => 'Financing', 'official_receipt' => true, 'has_physical_plate' => false,
        ]]]);
        $routeParameters = ['record' => $record, 'transmittal_stage' => 'or_cr'];

        $this->get(route('lto.show', $routeParameters))->assertOk()
            ->assertSee('name="received_or" value="1" checked', false)
            ->assertSee('name="received_cr_photocopy" value="1" checked', false)
            ->assertDontSee('name="received_cr" value="1" checked', false)
            ->assertDontSee('name="received_plate" value="1" checked', false)
            ->assertSeeInOrder(['<span class="dealer-receipt-check-label">CR Original Copy</span>', 'data-state-badge>Pending</span>'], false)
            ->assertSeeInOrder(['<span class="dealer-receipt-check-label">Physical Plate</span>', 'data-state-badge>Pending</span>'], false)
            ->assertDontSee('For submission to bank')
            ->assertDontSee('Unavailable (Partial)')
            ->assertSee('data-receipt-draft-form="dealer-receiving-form-'.$record->id.'"', false);
        $receiptUrl = route('lto.receipt', $routeParameters);
        $this->get($receiptUrl)->assertOk()
            ->assertSee('aria-label="Checked box for LTO Official Receipt"', false)
            ->assertSee('aria-label="Checked box for LTO Certificate of Registration (CR Photocopy)"', false)
            ->assertSee('aria-label="Unchecked box for LTO Certificate of Registration (CR Original Copy)"', false)
            ->assertSee('aria-label="Unchecked box for Vehicle Physical Plate"></span>', false)
            ->assertSeeInOrder([
                'aria-label="Unchecked box for LTO Certificate of Registration (CR Original Copy)"',
                '>Pending</span>',
                'aria-label="Unchecked box for Vehicle Physical Plate"',
                '>Pending</span>',
            ], false)
            ->assertDontSeeText('N/A');

        $remarks = 'Received by A & B <dealer>';
        $draft = ['received_or' => '1', 'received_cr_photocopy' => '0', 'received_cr' => '0', 'received_plate' => '1', 'receipt_remarks' => $remarks];
        $preview = $this->post($receiptUrl, $draft)->assertOk()->assertSee($remarks)
            ->assertSee('aria-label="Unchecked box for LTO Certificate of Registration (CR Photocopy)"', false)
            ->assertSee('aria-label="Unchecked box for Vehicle Physical Plate"', false);
        $this->assertSame(1, substr_count($preview->getContent(), 'class="receipt-remarks-text"'));
        $this->assertFalse($record->fresh()->dealerReceiptSaved());

        $pdf = $this->post(route('lto.receipt.pdf', [...$routeParameters, 'download' => 1]), $draft)->assertOk()->assertDownload();
        $document = (new Parser)->parseContent($pdf->getContent());
        $this->assertCount(1, $document->getPages());
        $this->assertStringContainsString($remarks, $document->getText());
        $this->assertSame(2, substr_count($document->getText(), 'Pending'));
        $this->assertStringNotContainsString('N/A', $document->getText());

        $this->patch(route('lto.receipt-confirmation.update', $routeParameters), [...$draft, 'received_plate' => '0'])
            ->assertSessionHasNoErrors();
        $this->get($receiptUrl)->assertOk()->assertSee($remarks);
        $this->get(route('lto.show', $routeParameters))->assertOk()->assertSee('>'.e($remarks).'</textarea>', false);

        $record->update(['has_original_cr' => true]);
        $confirmedReceipt = $this->get($receiptUrl)->assertOk();
        $confirmedReceipt->assertSeeInOrder(['aria-label="Unchecked box for Vehicle Physical Plate"', '>Pending</span>'], false);
        $this->assertSame(1, substr_count($confirmedReceipt->getContent(), '>Pending</span>'));
    }

    private function record(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY RS',
            'customer' => 'Receipt Customer '.Str::uuid(), 'address' => 'Makati City',
            'cs_no' => 'RECEIPT-CS-'.Str::uuid(), 'engine_no' => 'RECEIPT-ENGINE',
            'chassis_no' => 'RECEIPT-CHASSIS', 'status' => 'Closed', 'yana_status' => 'Registered',
            'lto_fee' => 1500, 'pnp_fee' => 500, 'misc_fee' => 250,
            'has_physical_plate' => true,
        ], $overrides));
        $this->transmitCustomerRecord($record);

        return $record;
    }

    private function registration(LtoRecord $record, array $overrides = []): PaymentRequest
    {
        $request = PaymentRequest::create(array_replace([
            'rfp_number' => 'RECEIPT-RFP-'.Str::uuid(), 'request_series_code' => 'RECEIPT-SERIES-'.Str::uuid(),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => $record->brand,
            'from_region' => $record->region, 'payment_mode' => 'Check', 'check_pay_to' => 'LTO',
            'total_amount' => 2250, 'status' => 'Closed', 'requested_by' => $this->dealer->id,
            'requested_date' => now()->toDateString(),
        ], $overrides));
        $request->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Vehicle registration fees', 'amount' => 2250,
            'unit_snapshot' => $record->only(['lto_fee', 'pnp_fee', 'misc_fee', 'convenience_fee', 'service_fee']),
        ]);

        return $request;
    }

    private function documents(PaymentRequestItem $item, ?array $types = null): void
    {
        foreach ($types ?? array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $item->registrationDocuments()->create(array_merge($this->documentAttributes($type), ['document_type' => $type]));
        }
    }

    private function importedDocuments(LtoRecord $record, ?array $types = null): void
    {
        foreach ($types ?? array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create(array_merge($this->documentAttributes($type), ['document_type' => $type]));
        }
    }

    private function documentAttributes(string $type): array
    {
        return [
            'disk' => 'registration_documents', 'path' => 'proof.pdf', 'original_name' => $type.'.pdf',
            'mime_type' => 'application/pdf', 'size' => 27, 'uploaded_by' => $this->dealer->id,
        ];
    }

    private function assertReceiptUnavailable(LtoRecord $record): void
    {
        $this->get(route('lto.receipt', $record))->assertNotFound();
        $this->get(route('lto.receipt.pdf', $record))->assertNotFound();
        $this->get(route('lto.receipt.pdf', [$record, 'download' => 1]))->assertNotFound();
    }

    private function assertReceiptAction(TestResponse $response, LtoRecord $record, bool $visible): void
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $receiptUrl = route('lto.receipt', $record);
        $actions = $xpath->query('//*[@data-receipt-open and (@href="'.$receiptUrl.'" or starts-with(@href,"'.$receiptUrl.'?"))]');
        $this->assertSame($visible ? 1 : 0, $actions->length, 'Receipt action visibility for '.$record->cs_no);
    }
}
