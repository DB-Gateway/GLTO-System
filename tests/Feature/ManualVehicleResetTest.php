<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ManualVehicleDocument;
use App\Services\ResetLtoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualVehicleResetTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('resetTargets')]
    public function test_source_documents_follow_the_selected_reset_scope(string $target, bool $removed): void
    {
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY', 'customer' => 'MANUAL CUSTOMER', 'cs_no' => 'MANUAL-RESET-001']);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $path = 'manual-entries/'.$record->id.'/source.pdf';
        Storage::disk($disk)->put($path, 'synthetic source');
        ManualVehicleDocument::create(['lto_record_id' => $record->id, 'disk' => $disk, 'path' => $path,
            'original_name' => 'source.pdf', 'mime_type' => 'application/pdf', 'size' => 16]);

        $counts = app(ResetLtoData::class)->reset([$target]);

        $this->assertSame($removed ? 1 : 0, $counts['manual_vehicle_documents']);
        $this->assertDatabaseCount('manual_vehicle_documents', $removed ? 0 : 1);
        if ($removed) {
            Storage::disk($disk)->assertMissing($path);
        } else {
            Storage::disk($disk)->assertExists($path);
        }
        $this->assertDatabaseCount('lto_records', in_array($target, [ResetLtoData::TARGET_ALL, ResetLtoData::TARGET_RECORDS], true) ? 0 : 1);
    }

    public static function resetTargets(): array
    {
        return [
            'all data' => [ResetLtoData::TARGET_ALL, true],
            'vehicles' => [ResetLtoData::TARGET_RECORDS, true],
            'documents' => [ResetLtoData::TARGET_DOCUMENTS, true],
            'payments preserve source' => [ResetLtoData::TARGET_PAYMENT_REQUESTS, false],
            'import drafts preserve source' => [ResetLtoData::TARGET_IMPORT_DRAFTS, false],
        ];
    }
}
