<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerTransmittalResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_reset_removes_signed_scans_and_releases_vehicles_from_their_forms(): void
    {
        $record = $this->transmittedRecord();
        $counts = app(ResetLtoData::class)->reset([ResetLtoData::TARGET_DOCUMENTS]);

        $this->assertSame(1, $counts['customer_transmittals']);
        $this->assertDatabaseEmpty('customer_transmittals');
        $this->assertNull($record->fresh()->customer_transmittal_id);
        Storage::disk('customer_transmittal_reset_tests')->assertMissing('customer-transmittals/signed.pdf');
    }

    public function test_full_reset_includes_transmittal_forms_and_private_files(): void
    {
        $this->transmittedRecord();
        $counts = app(ResetLtoData::class)->reset([ResetLtoData::TARGET_ALL]);

        $this->assertSame(1, $counts['customer_transmittals']);
        $this->assertDatabaseEmpty('customer_transmittals');
        $this->assertDatabaseEmpty('lto_records');
        Storage::disk('customer_transmittal_reset_tests')->assertMissing('customer-transmittals/signed.pdf');
    }

    private function transmittedRecord(): LtoRecord
    {
        config(['registration-documents.disk' => 'customer_transmittal_reset_tests']);
        Storage::fake('customer_transmittal_reset_tests');
        Storage::disk('customer_transmittal_reset_tests')->put('customer-transmittals/signed.pdf', '%PDF-1.4 signed scan');
        $form = CustomerTransmittal::create([
            'type' => 'cash', 'status' => 'Transmitted', 'prepared_by_name' => 'LTO Staff',
            'records_count' => 1, 'vehicles' => [], 'transmitted_at' => now(),
            'disk' => 'customer_transmittal_reset_tests', 'path' => 'customer-transmittals/signed.pdf',
        ]);

        return LtoRecord::create([
            'cs_no' => 'TRANSMITTAL-RESET', 'customer' => 'RESET CUSTOMER', 'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer_transmittal_id' => $form->id,
        ]);
    }
}
