<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RegistrationDraftCleanupTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('closedRequestStorageStates')]
    public function test_closed_request_discards_browser_drafts_only_after_every_server_file_can_be_read(string $status, string $storageState): void
    {
        Storage::fake('registration_documents');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-DRAFT-CLEANUP', 'request_series_code' => 'HON NCR 10 001 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'requested_by' => $staff->id, 'requested_date' => '2026-10-28',
            'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR', 'total_amount' => 1600, 'status' => $status,
        ]);

        for ($index = 1; $index <= 2; $index++) {
            $record = LtoRecord::create([
                'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
                'cs_no' => 'DRAFT-CS-'.$index, 'engine_no' => 'ENGINE-'.$index, 'chassis_no' => 'CHASSIS-'.$index,
                'customer' => 'Draft Customer '.$index, 'status' => 'Closed', 'created_by' => $staff->id,
            ]);
            $item = $rfp->items()->create([
                'lto_record_id' => $record->id, 'item_description' => 'Registration fees', 'amount' => 800,
            ]);
            foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
                $path = 'registration/'.$index.'/'.$type.'.pdf';
                $document = $item->registrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => $path,
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
                    'uploaded_by' => $staff->id,
                ]);
                Storage::disk('registration_documents')->put($path, 'Saved document bytes');
                if ($index === 2 && $type === VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION) {
                    if ($storageState === 'missing') {
                        Storage::disk('registration_documents')->delete($path);
                    } elseif ($storageState === 'empty') {
                        Storage::disk('registration_documents')->put($path, '');
                    } elseif ($storageState === 'metadata missing') {
                        $document->delete();
                    }
                }
            }
        }

        if ($storageState === 'unavailable') {
            Storage::shouldReceive('disk')->with('registration_documents')->andThrow(new RuntimeException('Storage is offline.'));
        }

        $response = $this->actingAs($staff)->get(route('rfp.show', $rfp))->assertOk();
        if ($storageState === 'available') {
            $response->assertSee('id="rfp-registration-draft-cleanup"', false);
        } else {
            $response->assertDontSee('id="rfp-registration-draft-cleanup"', false);
        }
    }

    public static function closedRequestStorageStates(): iterable
    {
        foreach (['Closed', 'Finished'] as $status) {
            foreach (['available', 'missing', 'empty', 'metadata missing', 'unavailable'] as $storageState) {
                yield $status.' / '.$storageState => [$status, $storageState];
            }
        }
    }
}
