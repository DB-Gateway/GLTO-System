<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SidebarContextAndClickableRowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake((string) config('registration-documents.disk', 'registration_documents'));
        RfpRates::ensureModelFeeReferences();
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function assertActiveSidebarLink(string $html, string $expectedHref): void
    {
        $xpath = $this->xpath($html);
        $activeLinks = $xpath->query('//aside//nav//a[@aria-current="page"]');
        $this->assertSame(1, $activeLinks->length, 'Expected exactly one active sidebar link.');
        $activeLink = $activeLinks->item(0);
        $this->assertSame($expectedHref, $activeLink->getAttribute('href'));
        $classes = preg_split('/\s+/', trim((string) $activeLink->getAttribute('class')));
        $this->assertContains('is-active', $classes);
    }

    private function createRegisteredVehicle(User $staff, array $overrides = []): array
    {
        $record = LtoRecord::create(array_merge([
            'cs_no' => 'NAVROW'.random_int(100, 999),
            'brand' => 'HONDA',
            'model' => 'CITY',
            'customer' => 'Navigation Context Customer',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ], $overrides));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-NAV-'.uniqid(),
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'HON NCR 12 '.random_int(100, 999).' 26',
            'status' => 'Registered',
            'requested_by' => $staff->id,
            'closed_at' => now(),
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 1500,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'registration_verified_at' => now(),
            'registration_verified_by' => $staff->id,
        ]);

        $disk = (string) config('registration-documents.disk', 'registration_documents');
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id,
                'document_type' => $type,
                'disk' => $disk,
                'path' => $path,
                'original_name' => $name,
                'mime_type' => 'application/pdf',
                'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }

        return [$record, $rfp];
    }

    public function test_opening_vehicle_from_transmittals_keeps_transmittals_sidebar_active_for_all_roles(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $itAdmin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $centralAdmin = User::factory()->create(['role' => User::ROLE_CENTRAL_ADMIN, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        [$cashRecord] = $this->createRegisteredVehicle($staff, ['cs_no' => 'TXCASH01']);
        [$finRecord] = $this->createRegisteredVehicle($staff, [
            'cs_no' => 'TXFIN01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'financing_company' => 'BDO',
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cashForm = $workflow->create($staff, [$cashRecord->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $workflow->upload($cashForm, $staff, UploadedFile::fake()->createWithContent('cash-signed.pdf', '%PDF-1.4 signed'));

        $cncDealerForm = $workflow->create($staff, [$finRecord->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => false, 'physical_plate' => true,
        ]);
        $workflow->upload($cncDealerForm, $staff, UploadedFile::fake()->createWithContent('fin-dealer-signed.pdf', '%PDF-1.4 signed'));
        $finRecord->refresh();
        $finRecord->forceFill([
            'dealer_received_or_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
            'dealer_receiving_stages' => [
                'or_cr' => ['saved_at' => now()->toISOString(), 'received_or' => true, 'received_cr_photocopy' => true, 'received_plate' => true],
            ],
        ])->save();

        $cncForm = $workflow->create($staff, [$finRecord->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name);
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 signed'));

        // Also create a financing vehicle without any transmittal form yet so we verify CNC & Dealer keep Transmittals active even without transmittal_id
        [$pendingCncRecord] = $this->createRegisteredVehicle($staff, [
            'cs_no' => 'TXFINPEND',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 250000,
            'financing_company' => 'BPI',
        ]);

        $cases = [
            [$dealer, $cashRecord, $cashForm],
            [$centralAdmin, $cashRecord, $cashForm],
            [$cnc, $finRecord, $cncForm],
            [$staff, $cashRecord, $cashForm],
            [$supervisor, $cashRecord, $cashForm],
            [$ltoAdmin, $cashRecord, $cashForm],
            [$itAdmin, $cashRecord, $cashForm],
        ];

        foreach ($cases as [$viewer, $record, $form]) {
            // Units mode table row
            $indexHtml = $this->actingAs($viewer)->get(route('customer-transmittals.index'))->assertOk()->getContent();
            $indexXpath = $this->xpath($indexHtml);
            $unitRowHref = $indexXpath->evaluate('string(//tr[@id="transmittal-unit-'.$record->id.'"]/@data-row-href)');
            $this->assertStringContainsString('from=transmittals', $unitRowHref, "Missing from=transmittals on units row for {$viewer->role}");

            $showHtml = $this->actingAs($viewer)->get($unitRowHref)->assertOk()->getContent();
            $this->assertActiveSidebarLink($showHtml, route('customer-transmittals.index'));

            // Forms mode table row
            $formsHtml = $this->actingAs($viewer)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()->getContent();
            $formsXpath = $this->xpath($formsHtml);
            $formRowHref = $formsXpath->evaluate('string(//tr[@data-record-id="'.$record->id.'" and @data-transmittal-id="'.$form->id.'"]/@data-row-href)');
            $this->assertStringContainsString('from=transmittals', $formRowHref, "Missing from=transmittals on forms row for {$viewer->role}");

            $fromFormsShowHtml = $this->actingAs($viewer)->get($formRowHref)->assertOk()->getContent();
            $this->assertActiveSidebarLink($fromFormsShowHtml, route('customer-transmittals.index'));

            // Vehicles in Group of Transmittal table on customer-transmittals.show
            $txShowResponse = $this->actingAs($viewer)->get(route('customer-transmittals.show', $form));
            $txShowLocation = (string) $txShowResponse->headers->get('Location');
            $txShowHtml = $txShowResponse->status() === 302
                ? $this->get($txShowLocation)->assertOk()->getContent()
                : $txShowResponse->assertOk()->getContent();
            $txShowXpath = $this->xpath($txShowHtml);
            $groupRowHref = $txShowXpath->evaluate('string(//table[@data-table-key="customer-transmittal-vehicles"]//tbody//tr[@data-row-href][1]/@data-row-href)');
            if ($groupRowHref !== '') {
                $this->assertStringContainsString('from=transmittals', $groupRowHref, "Missing from=transmittals on group table row for {$viewer->role}");
            } elseif ($txShowResponse->status() === 302) {
                $this->assertStringContainsString('from=transmittals', $txShowLocation, "Missing transmittals context on unified redirect for {$viewer->role}");
            }
        }

        // CNC clicking an untransmitted financing vehicle (no transmittal_id) from Transmittals still keeps Transmittals active
        $cncPendingIndex = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk()->getContent();
        $cncPendingHref = $this->xpath($cncPendingIndex)->evaluate('string(//tr[@id="transmittal-unit-'.$pendingCncRecord->id.'"]/@data-row-href)');
        $this->assertStringContainsString('from=transmittals', $cncPendingHref);
        $this->assertActiveSidebarLink($this->actingAs($cnc)->get($cncPendingHref)->assertOk()->getContent(), route('customer-transmittals.index'));
    }

    public function test_dealer_receiving_actions_preserve_transmittals_sidebar_active_state(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        [$record] = $this->createRegisteredVehicle($staff, ['cs_no' => 'DLRKEEP01']);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $workflow->upload($form, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));

        $showUrl = route('lto.show', [$record, 'section' => 'vehicle', 'transmittal_id' => $form->id, 'from' => 'transmittals']);
        $showHtml = $this->actingAs($dealer)->get($showUrl)->assertOk()->getContent();
        $this->assertActiveSidebarLink($showHtml, route('customer-transmittals.index'));

        // Hidden from=transmittals inputs are present on dealer receipt forms
        $xpath = $this->xpath($showHtml);
        $this->assertGreaterThan(0, $xpath->query('//form[@data-dealer-receipt-form]//input[@type="hidden" and @name="from" and @value="transmittals"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//form[@data-dealer-receipt-upload]//input[@type="hidden" and @name="from" and @value="transmittals"]')->length);
        $this->assertSame(route('customer-transmittals.index'), $xpath->evaluate('string(//a[@data-back-link]/@href)'));

        // Uploading signed receipt preserves from=transmittals on redirect
        $uploadResp = $this->actingAs($dealer)->post(route('lto.receipt-documents.upload', $record), [
            'from' => 'transmittals',
            'transmittal_stage' => 'or_cr',
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 receipt'),
        ]);
        $uploadResp->assertRedirect();
        $this->assertStringContainsString('from=transmittals', (string) $uploadResp->headers->get('Location'));
        $this->assertActiveSidebarLink($this->actingAs($dealer)->get((string) $uploadResp->headers->get('Location'))->assertOk()->getContent(), route('customer-transmittals.index'));

        // Saving received items preserves from=transmittals on redirect
        $saveResp = $this->actingAs($dealer)->patch(route('lto.receipt-confirmation.update', $record), [
            'from' => 'transmittals',
            'transmittal_stage' => 'or_cr',
            'received_or' => 1,
            'received_cr' => 1,
            'received_cr_photocopy' => 1,
            'received_plate' => 1,
            'dealer_received_by' => 'customer',
        ]);
        $saveResp->assertRedirect();
        $this->assertStringContainsString('from=transmittals', (string) $saveResp->headers->get('Location'));
        $this->assertActiveSidebarLink($this->actingAs($dealer)->get((string) $saveResp->headers->get('Location'))->assertOk()->getContent(), route('customer-transmittals.index'));
    }

    public function test_opening_vehicle_from_area_transfers_keeps_area_transfers_sidebar_active_and_spoofed_from_is_ignored(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);

        $availableVehicle = LtoRecord::create([
            'cs_no' => 'TRAVAIL01', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Available Transfer Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $transferredVehicle = LtoRecord::create([
            'cs_no' => 'TRDONE02', 'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'Transferred Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $transferredVehicle->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $supervisor->id,
            'assigned_to' => $staff->id, 'responded_at' => now(),
        ]);

        $transfersHtml = $this->actingAs($staff)->get(route('transfers.index'))->assertOk()->getContent();
        $transfersXpath = $this->xpath($transfersHtml);

        $availableHref = $transfersXpath->evaluate('string(//tr[@id="transfer-available-row-'.$availableVehicle->id.'"]/@data-row-href)');
        $transferHref = $transfersXpath->evaluate('string(//tr[@id="transfer-history-row-'.$transfer->id.'"]/@data-row-href)');
        $this->assertStringContainsString('from=transfers', $availableHref);
        $this->assertStringContainsString('from=transfers', $transferHref);

        $this->assertActiveSidebarLink($this->actingAs($staff)->get($availableHref)->assertOk()->getContent(), route('transfers.index'));
        $this->assertActiveSidebarLink($this->actingAs($staff)->get($transferHref)->assertOk()->getContent(), route('transfers.index'));

        // Opening Edit Vehicle from Area Transfers keeps Area Transfers active
        $editHtml = $this->actingAs($staff)->get(route('lto.edit', [$availableVehicle, 'from' => 'transfers']))->assertOk()->getContent();
        $this->assertActiveSidebarLink($editHtml, route('transfers.index'));

        // Opening normally from Vehicle Records keeps Vehicle Records active
        $vehicleHtml = $this->actingAs($staff)->get(route('lto.show', [$availableVehicle, 'section' => 'vehicle']))->assertOk()->getContent();
        $this->assertActiveSidebarLink($vehicleHtml, route('lto.index'));

        // Dealer cannot view Area Transfers, so spoofing ?from=transfers safely stays on Vehicle Records
        $dealerSpoofHtml = $this->actingAs($dealer)->get(route('lto.show', [$availableVehicle, 'from' => 'transfers']))->assertOk()->getContent();
        $this->assertActiveSidebarLink($dealerSpoofHtml, route('lto.index'));
    }

    public function test_all_vehicle_tables_use_clickable_rows_without_underlined_cs_links_or_eye_icons(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        [$record, $rfp] = $this->createRegisteredVehicle($staff, ['cs_no' => 'CLICKROW1']);
        $available = LtoRecord::create([
            'cs_no' => 'CLICKTR02', 'brand' => 'HONDA', 'model' => 'BRV', 'customer' => 'Clickable Transfer Cust',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $available->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $staff->id,
            'assigned_to' => $staff->id, 'responded_at' => now(),
        ]);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$record->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);

        $pages = [
            'Vehicle Records' => route('lto.index'),
            'Area Transfers' => route('transfers.index'),
            'Transmittals (Units)' => route('customer-transmittals.index'),
            'Transmittals (Forms)' => route('customer-transmittals.index', ['view' => 'forms']),
            'Dashboard' => route('dashboard'),
        ];

        foreach ($pages as $label => $url) {
            $html = $this->actingAs($staff)->followingRedirects()->get($url)->assertOk()->getContent();
            $xpath = $this->xpath($html);

            $this->assertStringNotContainsString('M2 12s3.5-7', $html, "Eye icon SVG still present on {$label}");
            $this->assertSame(0, $xpath->query('//table//a[contains(@class,"unified-icon-action") and starts-with(@aria-label,"Edit vehicle ")]')->length, "Edit vehicle icon still present in table on {$label}");
            $this->assertSame(0, $xpath->query('//a[contains(@class,"unified-strong-link")]')->length, "Underlined CS link still present on {$label}");
            $this->assertGreaterThan(0, $xpath->query('//tr[@data-row-href]')->length, "Expected clickable tr[data-row-href] on {$label}");
            $this->assertGreaterThan(0, $xpath->query('//span[contains(@class,"unified-cs-no")]')->length, "Expected plain CS No. span on {$label}");
        }
    }
}
