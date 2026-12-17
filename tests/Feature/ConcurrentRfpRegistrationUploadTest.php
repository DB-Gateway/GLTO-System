<?php

namespace Tests\Feature;

use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RequestActivityLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConcurrentRfpRegistrationUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_keep_activity_lock_preserves_batch_lease_until_explicitly_released(): void
    {
        Storage::fake('registration_documents');

        $uploader = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $otherStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        [$rfp, $items] = $this->createRfpWithVehicles($uploader, 2);

        $this->actingAs($uploader)
            ->postJson(route('rfp.activity.acquire', $rfp), ['action' => 'uploading registration documents'])
            ->assertOk()
            ->assertJson(['success' => true, 'in_conflict' => false]);

        $this->actingAs($uploader)
            ->postJson(route('rfp.registration.upload', [$rfp, $items[0]]), [
                ...$this->documentPair($items[0]->unit_snapshot),
                'keep_activity_lock' => '1',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        // Another user must still see the active lock while the batch continues.
        $lock = app(RequestActivityLock::class);
        $this->assertNotNull($lock->checkRequest($rfp, $otherStaff));

        $this->actingAs($uploader)
            ->postJson(route('rfp.registration.upload', [$rfp, $items[1]]), [
                ...$this->documentPair($items[1]->unit_snapshot),
                'keep_activity_lock' => '1',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNotNull($lock->checkRequest($rfp, $otherStaff));

        $this->actingAs($uploader)
            ->postJson(route('rfp.activity.release', $rfp))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNull($lock->checkRequest($rfp, $otherStaff));
        $this->assertSame(2, $items[0]->registrationDocuments()->count());
        $this->assertSame(2, $items[1]->registrationDocuments()->count());
        $this->assertSame('Processing', $rfp->fresh()->status);
    }

    public function test_default_store_without_keep_activity_lock_releases_lease_immediately(): void
    {
        Storage::fake('registration_documents');

        $uploader = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $otherStaff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        [$rfp, $items] = $this->createRfpWithVehicles($uploader, 1);

        $this->actingAs($uploader)
            ->postJson(route('rfp.registration.upload', [$rfp, $items[0]]), $this->documentPair($items[0]->unit_snapshot))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNull(app(RequestActivityLock::class)->checkRequest($rfp, $otherStaff));
    }

    public function test_validation_only_precheck_validates_without_storing_files(): void
    {
        Storage::fake('registration_documents');

        $uploader = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        [$rfp, $items] = $this->createRfpWithVehicles($uploader, 2);

        foreach ($items as $item) {
            $this->actingAs($uploader)
                ->postJson(route('rfp.registration.upload', [$rfp, $item]), [
                    'official_receipt' => $this->pdf('official_receipt', $item->unit_snapshot),
                    'validation_only' => '1',
                ])
                ->assertOk()
                ->assertJson(['success' => true, 'validated' => true]);
        }

        $this->assertSame(0, $items[0]->registrationDocuments()->count());
        $this->assertSame(0, $items[1]->registrationDocuments()->count());
        $this->assertSame([], Storage::disk('registration_documents')->allFiles());
    }

    /** @return array{PaymentRequest, array<int, \App\Models\PaymentRequestItem>} */
    private function createRfpWithVehicles(User $user, int $count): array
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'CONCURRENT-'.Str::uuid(),
            'request_type' => 'LTO Registration Fees',
            'brand' => 'MG',
            'from_region' => 'NCR',
            'requested_by' => $user->id,
            'payment_mode' => 'Check',
            'total_amount' => 1000 * $count,
            'status' => 'Approved',
        ]);

        $items = [];
        for ($i = 1; $i <= $count; $i++) {
            $items[] = $rfp->items()->create([
                'unit_snapshot' => [
                    'brand' => 'MG',
                    'region' => 'NCR',
                    'cs_no' => "CS000{$i}",
                    'customer' => "CUSTOMER {$i}",
                    'address' => "123 TEST STREET {$i}, QUEZON CITY",
                    'model' => 'MG ZS',
                    'color' => 'WHITE',
                    'engine_no' => "ENG0000000{$i}",
                    'chassis_no' => "CHS0000000000000{$i}",
                    'mv_file_no' => "1301-0000000000{$i}",
                    'plate_assignment' => "ABC 100{$i}",
                ],
                'item_description' => "Registration fees #{$i}",
                'amount' => 1000,
            ]);
        }

        return [$rfp, $items];
    }

    private function documentPair(array $vehicle): array
    {
        return [
            'official_receipt' => $this->pdf('official_receipt', $vehicle),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $vehicle),
            'has_physical_plate' => '0',
        ];
    }

    private function pdf(string $type, array $vehicle): UploadedFile
    {
        $text = $type === 'official_receipt'
            ? "OFFICIAL RECEIPT\nRECEIVED FROM: "
            : "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: ";
        $text .= $vehicle['customer']
            ."\nADDRESS: ".$vehicle['address']
            ."\nMODEL: ".$vehicle['model']
            ."\nCOLOR: ".$vehicle['color']
            ."\nENGINE NO.: ".$vehicle['engine_no']
            ."\nCHASSIS NO.: ".$vehicle['chassis_no']
            ."\nMV FILE NO.: ".$vehicle['mv_file_no']
            ."\nPLATE NO.: ".$vehicle['plate_assignment'];

        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        $lines = array_map(fn ($line) => "({$line}) Tj T*", explode("\n", $escaped));
        $stream = "BT\n/F1 12 Tf\n72 720 Td\n14 TL\n".implode("\n", $lines)."\nET\n";

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n",
            "4 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n{$stream}endstream\nendobj\n",
            "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $object) {
            $offsets[] = strlen($pdf);
            $pdf .= $object;
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        $path = tempnam(sys_get_temp_dir(), 'rfp-concurrent-');
        file_put_contents($path, $pdf);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        $suffix = $type === 'official_receipt' ? 'OR' : 'CR';

        return new UploadedFile($path, "{$vehicle['customer']} {$suffix}.pdf", 'application/pdf', null, true);
    }
}
