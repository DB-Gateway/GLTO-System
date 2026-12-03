<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class LtoProcessorFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $staffA;

    private User $staffB;

    private User $foreignStaff;

    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('registration_documents');

        $this->supervisor = User::factory()->create([
            'name' => 'Supervisor Sam',
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $this->staffA = User::factory()->create([
            'name' => 'Staff Alice',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);

        $this->staffB = User::factory()->create([
            'name' => 'Staff Bob',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);

        $this->foreignStaff = User::factory()->create([
            'name' => 'Staff Charlie',
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'CEBU',
            'branch' => 'HONDA CEBU',
        ]);
    }

    public function test_lto_supervisor_sees_responsible_staff_for_each_record_in_lto_index_table_and_show(): void
    {
        $recA = $this->createRecord($this->staffA, 'CS-STAFF-A');
        $recB = $this->createRecord($this->staffB, 'CS-STAFF-B');

        // Transferred record assigned to Staff A
        $transferredRec = $this->createRecord($this->foreignStaff, 'CS-TRANSFERRED-A', [
            'region' => 'NCR',
            'transfer_status' => 'Transferred',
            'transfer_from_area' => 'CEBU',
            'transfer_to_area' => 'NCR',
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $transferredRec->id,
            'from_area' => 'CEBU',
            'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED,
            'requested_by' => $this->foreignStaff->id,
            'assigned_to' => $this->staffA->id,
            'assigned_by' => $this->supervisor->id,
            'assigned_at' => now(),
            'assignment_version' => 1,
        ]);

        // Record with an RFP requested by Staff B
        $rfpRec = $this->createRecord($this->staffA, 'CS-RFP-B');
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-PROC-001',
            'request_series_code' => 'SERIES-PROC-001',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_by' => $this->staffB->id,
            'total_amount' => 5000,
            'status' => 'Processing',
        ]);
        $rfp->items()->create(['lto_record_id' => $rfpRec->id, 'item_description' => 'Reg Fee', 'amount' => 5000]);

        // Supervisor visits index table and sees who is responsible
        $response = $this->actingAs($this->supervisor)->get(route('lto.index'))->assertOk();

        $response->assertSee('Responsible:');
        $response->assertSee($this->staffA->staffLabel());
        $response->assertSee($this->staffB->staffLabel());
        $response->assertSee($this->staffA->name);
        $response->assertSee($this->staffB->name);

        // Supervisor visits show view and sees responsible staff
        $this->actingAs($this->supervisor)->get(route('lto.show', $recA))->assertOk()
            ->assertSee('Responsible:')
            ->assertSee($this->staffA->staffLabel());

        $this->actingAs($this->supervisor)->get(route('lto.show', $recB))->assertOk()
            ->assertSee('Responsible:')
            ->assertSee($this->staffB->staffLabel());

        $this->actingAs($this->supervisor)->get(route('lto.show', $transferredRec))->assertOk()
            ->assertSee('Responsible:')
            ->assertSee($this->staffA->staffLabel());

        // Staff A only has permission to view their own records (isolation)
        $this->actingAs($this->staffA)->get(route('lto.index'))->assertOk()
            ->assertSee($recA->cs_no)
            ->assertSee($transferredRec->cs_no)
            ->assertDontSee($recB->cs_no);

        $this->actingAs($this->staffA)->get(route('lto.show', $recB))->assertNotFound();
    }

    public function test_lto_supervisor_has_processor_dropdown_with_his_lto_staffs(): void
    {
        $response = $this->actingAs($this->supervisor)->get(route('lto.index'))->assertOk();

        // Supervisor sees the processor dropdown
        $response->assertSee('Processor');
        $response->assertSee('All Processors');
        $response->assertSee($this->staffA->name);
        $response->assertSee($this->staffB->name);

        // Foreign staff from CEBU must NOT be in NCR supervisor's dropdown
        $response->assertDontSee($this->foreignStaff->name);

        // LTO Staff should not see the processor filter dropdown
        $staffResponse = $this->actingAs($this->staffA)->get(route('lto.index'))->assertOk();
        $staffResponse->assertDontSee('id="processorFilter"', false);
    }

    public function test_lto_supervisor_can_filter_index_table_by_processor(): void
    {
        $recA1 = $this->createRecord($this->staffA, 'CS-FILTER-A1');
        $recA2 = $this->createRecord($this->staffA, 'CS-FILTER-A2');
        $recB1 = $this->createRecord($this->staffB, 'CS-FILTER-B1');

        // Filter by Staff A
        $responseA = $this->actingAs($this->supervisor)->get(route('lto.index', [
            'processor' => $this->staffA->id,
        ]))->assertOk();

        $responseA->assertSee($recA1->cs_no);
        $responseA->assertSee($recA2->cs_no);
        $responseA->assertDontSee($recB1->cs_no);
        $responseA->assertSee('Processor:');
        $responseA->assertSee($this->staffA->name);

        // Filter by Staff B
        $responseB = $this->actingAs($this->supervisor)->get(route('lto.index', [
            'processor' => $this->staffB->id,
        ]))->assertOk();

        $responseB->assertDontSee($recA1->cs_no);
        $responseB->assertDontSee($recA2->cs_no);
        $responseB->assertSee($recB1->cs_no);
        $responseB->assertSee('Processor:');
        $responseB->assertSee($this->staffB->name);

        // Reset filter shows all
        $responseAll = $this->actingAs($this->supervisor)->get(route('lto.index'))->assertOk();
        $responseAll->assertSee($recA1->cs_no);
        $responseAll->assertSee($recA2->cs_no);
        $responseAll->assertSee($recB1->cs_no);
    }

    public function test_processor_filter_scopes_live_search_and_export(): void
    {
        $recA = $this->createRecord($this->staffA, 'CS-SEARCH-A');
        $recB = $this->createRecord($this->staffB, 'CS-SEARCH-B');

        // Live search with processor filter
        $searchResponse = $this->actingAs($this->supervisor)->getJson(route('lto.search', [
            'search' => 'CS-SEARCH',
            'processor' => $this->staffA->id,
        ]))->assertOk();

        $titles = collect($searchResponse->json('vehicles'))->pluck('title')->all();
        $this->assertContains($recA->cs_no, $titles);
        $this->assertNotContains($recB->cs_no, $titles);

        // Export with processor filter
        $exportResponse = $this->actingAs($this->supervisor)->get(route('lto.export', [
            'processor' => $this->staffA->id,
        ]))->assertOk();

        $rows = $this->excelRows($exportResponse->streamedContent());
        $exportContent = json_encode($rows);
        $this->assertStringContainsString($recA->cs_no, $exportContent);
        $this->assertStringNotContainsString($recB->cs_no, $exportContent);
    }

    public function test_unassigned_processor_filter_shows_only_unassigned_records(): void
    {
        $assigned = $this->createRecord($this->staffA, 'CS-ASSIGNED');
        $unassigned = LtoRecord::create([
            'cs_no' => 'CS-UNASSIGNED',
            'customer' => 'Walk-in Customer',
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'model' => 'CITY',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => null,
        ]);

        $response = $this->actingAs($this->supervisor)->get(route('lto.index', [
            'processor' => 'unassigned',
        ]))->assertOk();

        $response->assertSee($unassigned->cs_no);
        $response->assertDontSee($assigned->cs_no);
    }

    private function createRecord(User $creator, string $csNo, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'cs_no' => $csNo,
            'customer' => 'Customer '.$csNo,
            'brand' => 'HONDA',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'model' => 'CITY',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $creator->id,
        ], $attributes));
    }

    private function excelRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'filter-export-');
        try {
            file_put_contents($path, $content);
            $book = IOFactory::load($path);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }
}
