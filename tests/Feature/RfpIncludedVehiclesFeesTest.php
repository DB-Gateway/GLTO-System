<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ImportedRegistrationDocument;
use App\Models\PaymentRequest;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RfpIncludedVehiclesFeesTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_fees_and_totals_share_one_vehicle_table_using_saved_amounts(): void
    {
        [$record, $rfp] = $this->request();
        $rfp->update(['total_amount' => 2230, 'convenience_fee' => 80, 'rate_snapshot' => ['convenience_fee_mode' => 'request']]);
        foreach ([[500, 775, 'Regular Plate Request', 100], [1000, 1375, 'Fees & Penalties', 200]] as [$lto, $amount, $type, $extra]) {
            $rfp->items()->create([
                'lto_record_id' => $record->id, 'item_description' => 'Saved registration fees', 'amount' => $amount,
                'unit_snapshot' => [...$record->only(['brand', 'branch', 'model', 'cs_no', 'customer', 'color', 'engine_no', 'chassis_no', 'plate_assignment']),
                    'lto_fee' => $lto, 'pnp_fee' => 50, 'misc_fee' => 25, 'service_fee' => 100, 'convenience_fee' => 0,
                    'additional_fees' => [['item_name' => $type, 'amount' => $extra, 'plate_number' => $type === 'Regular Plate Request' ? '0' : null]],
                ],
            ]);
        }
        $record->update(['lto_fee' => 9999, 'pnp_fee' => 9999, 'misc_fee' => 9999, 'service_fee' => 9999]);
        $before = $rfp->fresh()->toArray();
        $xpath = $this->page($rfp);
        $table = '//table[@data-table-key="rfp-included-vehicles"]';

        $this->assertSame(1, $xpath->query($table)->length);
        $this->assertSame(1, $xpath->query('//h2[normalize-space(.)="Included vehicles"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-rfp-included-vehicles]/div[contains(@class,"lto-table-heading")]')->length);
        $this->assertSame(0, $xpath->query('//h2[normalize-space(.)="Vehicle fees saved with this request"]')->length);
        $this->assertSame(1, $xpath->query($table.'/tbody/tr')->length);
        $this->assertSame('₱1,500.00', trim($xpath->evaluate('string('.$table.'/tbody/tr/td[@data-saved-vehicle-fee="lto_fee"])')));
        $this->assertSame('₱2,150.00', trim($xpath->evaluate('string('.$table.'/tbody/tr/td[last()])')));
        $this->assertSame('₱1,850.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-fee="total"]/b)')));
        $this->assertSame('₱100.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-additional-fee="Regular Plate Request"]/b)')));
        $this->assertSame('₱200.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-additional-fee="Fees & Penalties"]/b)')));
        $this->assertSame(1, $xpath->query($table.'//tr[@data-saved-request-convenience-fee]')->length);
        $this->assertSame('₱80.00', trim($xpath->evaluate('string('.$table.'//tr[@data-saved-request-convenience-fee]/td)')));
        $this->assertSame('₱2,230.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-request-total]/b)')));
        $columns = $xpath->query($table.'/thead/tr/th')->length;
        foreach ($xpath->query($table.'/tfoot/tr') as $row) {
            $count = 0;
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof \DOMElement) $count += max(1, (int) $cell->getAttribute('colspan'));
            }
            $this->assertSame($columns, $count);
        }
        $this->assertSame($before, $rfp->fresh()->toArray());
        $this->assertSame(2, $rfp->items()->count());
    }

    public function test_short_payment_lines_for_the_same_vehicle_are_combined_without_registration_fee_columns(): void
    {
        [$record, $rfp] = $this->request();
        $rfp->update(['request_type' => 'LTO Fees - Short Payment', 'total_amount' => 350, 'convenience_fee' => 50,
            'rate_snapshot' => ['convenience_fee_mode' => 'request']]);
        foreach ([100, 200] as $amount) {
            $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Penalty', 'short_type' => 'Fees & Penalties', 'amount' => $amount]);
        }
        $xpath = $this->page($rfp);
        $table = '//table[@data-table-key="rfp-included-vehicles"]';
        $this->assertSame(1, $xpath->query($table.'/tbody/tr')->length);
        $this->assertSame(6, $xpath->query($table.'/thead/tr/th')->length);
        $this->assertSame('₱300.00', trim($xpath->evaluate('string('.$table.'/tbody/tr/td[last()])')));
        $this->assertSame('₱350.00', trim($xpath->evaluate('string('.$table.'//*[@data-saved-request-total]/b)')));
        $this->assertSame(2, $rfp->items()->count());
    }

    public function test_requests_without_vehicle_details_keep_their_fee_summary(): void
    {
        [, $rfp] = $this->request();
        $rfp->update(['total_amount' => 2000, 'rate_snapshot' => ['lto_fee' => 2000]]);
        $rfp->items()->create(['item_description' => 'Manual registration (LTO 2000)', 'amount' => 2000]);
        $xpath = $this->page($rfp);
        $this->assertSame(0, $xpath->query('//table[@data-table-key="rfp-included-vehicles"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-rfp-fee-summary]')->length);
        $this->assertSame('₱2,000.00', trim($xpath->evaluate('string(//*[@data-saved-request-total]/b)')));
    }

    public function test_imported_registered_progress_opens_its_linked_request_and_hides_included_vehicles(): void
    {
        [$record, $rfp] = $this->request();
        $staff = User::query()->sole();
        $record->update([
            'status' => 'Closed',
            'yana_status' => 'Closed',
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
            'has_physical_plate' => true,
        ]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => 'registration_documents',
                'path' => $type.'.pdf',
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 100,
                'uploaded_by' => $staff->id,
            ]);
        }
        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => $record->model,
            'amount' => 1000,
        ]);
        $unlinkedRecord = LtoRecord::create([
            'brand' => 'MG',
            'region' => 'NCR',
            'branch' => 'MG OTIS',
            'model' => 'MG 3',
            'cs_no' => 'IMPORTED-NO-RFP',
            'customer' => 'IMPORTED CUSTOMER',
            'status' => 'Closed',
            'yana_status' => 'Closed',
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
        ]);

        $index = $this->get(route('lto.index'))->assertOk()->getContent();
        $indexDocument = new DOMDocument;
        @$indexDocument->loadHTML('<?xml encoding="UTF-8">'.$index);
        $indexXpath = new DOMXPath($indexDocument);
        $requestUrl = route('rfp.show', [$rfp, 'record_id' => $record->id]).'#registration-documents';
        $this->assertSame(1, $indexXpath->query('//a[@class="registration-progress-label" and @href="'.$requestUrl.'"]')->length);
        $dashboard = $this->get(route('dashboard'))->assertOk()->getContent();
        $dashboardDocument = new DOMDocument;
        @$dashboardDocument->loadHTML('<?xml encoding="UTF-8">'.$dashboard);
        $dashboardXpath = new DOMXPath($dashboardDocument);
        $this->assertSame(1, $dashboardXpath->query('//tr[@data-table-row-key="'.$record->id.'" and @data-row-href="'.$requestUrl.'"]')->length);
        $unlinkedUrl = route('lto.show', $unlinkedRecord).'#imported-registration-documents';
        $this->assertSame(1, $indexXpath->query('//a[@class="registration-progress-label" and @href="'.$unlinkedUrl.'"]')->length);

        $requestPage = $this->get(route('rfp.show', [$rfp, 'record_id' => $record->id]))
            ->assertOk()->getContent();
        $requestDocument = new DOMDocument;
        @$requestDocument->loadHTML('<?xml encoding="UTF-8">'.$requestPage);
        $requestXpath = new DOMXPath($requestDocument);
        $this->assertSame(0, $requestXpath->query('//*[@data-rfp-included-vehicles]')->length);
        $this->assertSame(1, $requestXpath->query('//*[@id="registration-documents"]')->length);
        $this->assertSame(1, $requestXpath->query('//article[@id="vehicle-registration-'.$rfp->items()->sole()->id.'"]')->length);
        $this->assertSame(1, $requestXpath->query('//a[@data-filename="official_receipt.pdf" and contains(@href, "/lto/'.$record->id.'/imported-registration-documents/")]')->length);

        $regularPage = $this->get(route('rfp.show', $rfp))->assertOk()->getContent();
        $regularDocument = new DOMDocument;
        @$regularDocument->loadHTML('<?xml encoding="UTF-8">'.$regularPage);
        $this->assertSame(1, (new DOMXPath($regularDocument))->query('//*[@data-rfp-included-vehicles]')->length);
    }

    private function request(): array
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS']);
        $this->actingAs($staff);
        $record = LtoRecord::create(['brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS', 'model' => 'MG 5',
            'cs_no' => 'INCLUDED-001', 'customer' => 'SAVED FEES CUSTOMER', 'color' => 'White',
            'engine_no' => 'ENGINE001', 'chassis_no' => 'CHASSIS001', 'plate_assignment' => 'ABC 1234', 'status' => 'For Request', 'created_by' => $staff->id]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-INCLUDED', 'request_series_code' => 'MG NCR 11 001 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'total_amount' => 1000, 'status' => 'Approved', 'requested_by' => $staff->id]);

        return [$record, $rfp];
    }

    private function page(PaymentRequest $rfp): DOMXPath
    {
        $html = $this->get(route('rfp.show', $rfp))->assertOk()->getContent();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }
}
