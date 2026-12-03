<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LtoRecordShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehicle_show_page_displays_left_progress_timeline_and_single_column_form(): void
    {
        $user = User::factory()->create([
            'role' => 'LTO Staff',
            'region' => 'NCR',
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'NCR',
            'region' => 'NCR',
            'model' => 'CITY RS',
            'color' => 'Ignite Red',
            'cs_no' => 'CS-SHOW-TEST-001',
            'engine_no' => 'ENG-001',
            'chassis_no' => 'CHAS-001',
            'customer' => 'Test Customer',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('lto.show', $record));

        $response->assertOk();
        $response->assertSee('vehicle-show-grid-container');
        $response->assertSee('vehicle-timeline-column');
        $response->assertSee('rfp-timeline-guide-card');
        $response->assertSee('vehicle-form-single-col');
        $response->assertSee('Vehicle Encoded / Imported');
        $response->assertSee('CS-SHOW-TEST-001');
    }

    public function test_vehicle_show_page_displays_rfp_progress_steps_when_attached_to_rfp(): void
    {
        $staff = User::factory()->create([
            'role' => 'LTO Staff',
            'region' => 'NCR',
        ]);

        $supervisor = User::factory()->create([
            'role' => 'LTO Supervisor',
            'region' => 'NCR',
        ]);

        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'NCR',
            'region' => 'NCR',
            'model' => 'XPANDER CROSS',
            'color' => 'Sunrise Orange',
            'cs_no' => 'CS-RFP-SHOW-002',
            'customer' => 'Jane Doe',
            'status' => 'Funds Requested',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-9999',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'request_series_code' => 'Mit NCR 10 999 26',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'status' => 'Processing',
            'requested_by' => $staff->id,
            'approved_by' => $supervisor->id,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 5000.00,
            'item_description' => 'LTO Registration',
        ]);

        $response = $this->actingAs($staff)->get(route('lto.show', $record));

        $response->assertOk();
        $response->assertSee('Vehicle Encoded / Imported');
        $response->assertSee('Request Created (RFP Submitted)');
        $response->assertDontSee('Payment Approval');
        $response->assertSee('Physical Plate, OR & CR Availability');
        $response->assertDontSee('LTO Supervisor Verification');
        $response->assertSee('Registration Closed');
        $response->assertSee('href="'.route('rfp.show', $rfp).'"', false);
    }

    public function test_linked_request_fee_table_uses_saved_fees_and_one_convenience_fee_for_all_vehicles(): void
    {
        $staff = User::factory()->create(['role' => 'LTO Staff', 'region' => 'NCR']);
        $records = collect([1, 2])->map(fn ($number) => LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'SAVED-FEE-'.$number, 'customer' => 'FEE CUSTOMER '.$number,
            'status' => 'Funds Requested', 'yana_status' => 'For Request', 'created_by' => $staff->id,
            'lto_fee' => 9999, 'service_fee' => 8888,
        ]));
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-SAVED-FEES', 'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR', 'brand' => 'HONDA', 'request_series_code' => 'HON NCR 11 001 26',
            'check_pay_to' => 'REHISTRO PH', 'total_amount' => 2260, 'convenience_fee' => 60,
            'status' => 'Processing', 'requested_by' => $staff->id,
            'rate_snapshot' => ['convenience_fee_mode' => 'request', 'processing_channel' => 'Rehistro PH'],
        ]);
        foreach ($records as $record) {
            $rfp->items()->create([
                'lto_record_id' => $record->id, 'amount' => 1100,
                'unit_snapshot' => ['lto_fee' => 1000, 'service_fee' => 100, 'pnp_fee' => 0, 'misc_fee' => 0, 'convenience_fee' => 0],
            ]);
        }

        $response = $this->actingAs($staff)->get(route('lto.show', $records->first()))->assertOk();
        $response->assertDontSee('Linked RFP fees');
        $response->assertDontSee('data-rfp-fee-summary', false);

        $summaryHtml = view('rfp._fee-summary', ['rfp' => $rfp->fresh('items')])->render();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$summaryHtml);
        $xpath = new DOMXPath($dom);
        $table = '//*[@data-rfp-fee-summary]//table';
        $this->assertSame(1, $xpath->query($table)->length);
        $this->assertSame('₱2,000.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-fee="lto_fee"]/b)')));
        $this->assertSame('₱200.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-fee="service_fee"]/b)')));
        $this->assertSame(1, $xpath->query($table.'//td[@data-saved-request-convenience-fee]')->length);
        $this->assertSame('₱60.00', trim($xpath->evaluate('string('.$table.'//td[@data-saved-request-convenience-fee])')));
        $this->assertSame('₱2,260.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-request-total]/b)')));
        $this->assertStringContainsString('Amounts cover the entire request.', $summaryHtml);
    }

    public function test_linked_short_payment_fee_table_excludes_carried_registration_fees_without_changing_saved_amounts(): void
    {
        $staff = User::factory()->create(['role' => 'LTO Staff', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'LEGACY-SHORT-FEES', 'customer' => 'SHORT PAYMENT CUSTOMER',
            'status' => 'For Short Payment', 'yana_status' => 'For Request', 'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LEGACY-SHORT-FEES', 'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR', 'brand' => 'HONDA', 'request_series_code' => 'HON NCR 11 002 26',
            'check_pay_to' => 'REHISTRO PH', 'total_amount' => 1360.25, 'convenience_fee' => 60,
            'status' => 'Processing', 'requested_by' => $staff->id,
            'rate_snapshot' => ['convenience_fee_mode' => 'request', 'processing_channel' => 'Rehistro PH'],
        ]);
        $rfp->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Unpaid Registration Fee: CITY', 'amount' => 1000,
        ]);
        $rfp->items()->create([
            'lto_record_id' => $record->id, 'item_description' => 'Late registration penalty',
            'short_type' => 'Penalty Fees', 'amount' => 300.25,
        ]);

        $response = $this->actingAs($staff)->get(route('lto.show', $record))->assertOk();
        $response->assertDontSee('Linked RFP fees');
        $response->assertDontSee('data-rfp-fee-summary', false);

        $summaryHtml = view('rfp._fee-summary', ['rfp' => $rfp->fresh('items')])->render();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$summaryHtml);
        $xpath = new DOMXPath($dom);
        $table = '//*[@data-rfp-fee-summary]//table';
        $this->assertSame('₱300.25', trim($xpath->evaluate('string('.$table.'//tbody/tr/td[1])')));
        $this->assertSame('₱60.00', trim($xpath->evaluate('string('.$table.'//td[@data-saved-request-convenience-fee])')));
        $this->assertSame('₱360.25', trim($xpath->evaluate('string('.$table.'//*[@data-saved-request-total]/b)')));
        $this->assertStringNotContainsString('1,360.25', $xpath->query($table)->item(0)->textContent);
        $this->assertSame('1360.25', $rfp->fresh()->total_amount);
        $this->assertSame(2, $rfp->items()->count());
    }

    public function test_imported_registration_show_page_renders_baseline_validation_and_loading_elements(): void
    {
        $staff = User::factory()->create([
            'role' => 'LTO Staff',
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'NCR',
            'region' => 'NCR',
            'model' => 'CITY RS',
            'color' => 'Ignite Red',
            'cs_no' => 'CS-IMPORTED-001',
            'engine_no' => 'ENG-001',
            'chassis_no' => 'CHAS-001',
            'customer' => 'Imported Customer',
            'status' => 'Closed',
            'imported_closed_at' => now(),
            'has_physical_plate' => true,
            'created_by' => $staff->id,
        ]);

        $response = $this->actingAs($staff)->get(route('lto.show', $record))->assertOk();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($dom);

        // Upload progress modal with loading track
        $modal = $xpath->query('//dialog[@id="rfp-upload-progress-modal"]');
        $this->assertSame(1, $modal->length);
        $this->assertSame(1, $xpath->query('.//*[@class="gls-document-loading-track"]', $modal->item(0))->length);
        $this->assertSame(1, $xpath->query('.//*[@class="gls-document-loading-fill"]', $modal->item(0))->length);

        // Form and drop zones matching baseline
        $form = $xpath->query('//form[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-upload ")]');
        $this->assertSame(1, $form->length);
        $this->assertSame((string) $record->id, $form->item(0)->getAttribute('data-item-id'));

        $this->assertSame(2, $xpath->query('//*[@data-registration-drop-zone]')->length);
        $this->assertSame(2, $xpath->query('//input[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-file-input ")]')->length);

        // Checking progress and actions
        $this->assertSame(1, $xpath->query('//*[@data-registration-check-status]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-registration-check-progress]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-registration-validation-summary]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-registration-validation-details]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-registration-check-retry]')->length);
        $this->assertSame(1, $xpath->query('//button[@data-vehicle-upload-submit]')->length);

        // Validation modal
        $this->assertSame(1, $xpath->query('//dialog[@id="rfp-registration-validation-modal"]')->length);

        // Inline script functions from baseline
        $content = $response->getContent();
        $this->assertStringContainsString('checkRegistrationDocuments', $content);
        $this->assertStringContainsString('sendRegistrationUpload', $content);
        $this->assertStringContainsString('uploadDocuments', $content);
        $this->assertStringContainsString('restoreFilesFromIndexedDB', $content);
        $this->assertStringContainsString('openUploadProgress', $content);
        $this->assertStringContainsString('data-registration-check-progress', $content);
    }
}
