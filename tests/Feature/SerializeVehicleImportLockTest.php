<?php

namespace Tests\Feature;

use App\Http\Middleware\SerializeVehicleImport;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleSpreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SerializeVehicleImportLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        VehicleFeeCatalog::flushCache();
    }

    public function test_middleware_releases_area_and_user_locks_after_normal_request_and_exception(): void
    {
        $user = User::factory()->create([
            'role' => 'LTO Supervisor',
            'region' => 'NCR',
            'branch' => 'LTO NCR Department',
            'status' => 'active',
        ]);

        $middleware = new SerializeVehicleImport;
        $request = Request::create('/lto/import', 'POST');
        $request->setUserResolver(fn () => $user);

        $response = $middleware->handle($request, fn () => new Response('ok', 200));
        $this->assertSame(200, $response->getStatusCode());

        // Both locks must be free immediately after normal completion
        $areaLock = Cache::lock('vehicle-import-area:NCR', 10);
        $userLock = Cache::lock('vehicle-import-user:'.$user->id, 10);
        $this->assertTrue($areaLock->get());
        $this->assertTrue($userLock->get());
        $areaLock->release();
        $userLock->release();

        // Both locks must also be released when an exception occurs inside the handler
        try {
            $middleware->handle($request, function () {
                throw new \RuntimeException('Simulated import crash');
            });
            $this->fail('Expected RuntimeException to be rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated import crash', $e->getMessage());
        }

        $areaLockAfter = Cache::lock('vehicle-import-area:NCR', 10);
        $userLockAfter = Cache::lock('vehicle-import-user:'.$user->id, 10);
        $this->assertTrue($areaLockAfter->get());
        $this->assertTrue($userLockAfter->get());
        $areaLockAfter->release();
        $userLockAfter->release();
    }

    public function test_middleware_reports_conflict_when_area_lock_is_actively_held(): void
    {
        $user = User::factory()->create([
            'role' => 'LTO Supervisor',
            'region' => 'NCR',
            'branch' => 'LTO NCR Department',
            'status' => 'active',
        ]);

        $activeLock = Cache::lock('vehicle-import-area:NCR', 60);
        $this->assertTrue($activeLock->get());

        $middleware = new class extends SerializeVehicleImport
        {
            public const WAIT_SECONDS = 0;
        };

        // Verify the real middleware class defines a 5-minute TTL rather than 30 minutes
        $this->assertSame(300, SerializeVehicleImport::LOCK_SECONDS);

        $request = Request::create('/lto/import', 'POST');
        $request->setUserResolver(fn () => $user);

        try {
            $middleware->handle($request, fn () => new Response('ok', 200));
            $this->fail('Expected ValidationException when area lock is held.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'Another import action in your area is currently processing.',
                implode(' ', $e->errors()['token'] ?? [])
            );
        } finally {
            $activeLock->release();
        }
    }

    public function test_dynamics_22_column_released_report_with_hidden_sheet_previews_cleanly(): void
    {
        foreach ([
            'GEELY EX5 EM-I MAX',
            'GEELY EMGRAND LUXURY',
            'GEELY COOLRAY SPORT PLUS',
            'GEELY EX2 MAX',
            'GEELY EX5 EM-I PRO',
            'GEELY GX3 PRO COMFORT',
        ] as $model) {
            ModelFeeReference::create([
                'brand' => 'GEELY',
                'model' => $model,
                'region' => 'NCR',
                'lto_fee' => 2500,
                'pnp_fee' => 500,
                'misc_fee' => 300,
            ]);
        }
        VehicleFeeCatalog::flushCache();

        $admin = User::factory()->create([
            'role' => 'ITAdmin',
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $headers = [
            '(Do Not Modify) New Vehicle Delivery Order ID',
            '(Do Not Modify) Row Checksum',
            '(Do Not Modify) Modified On',
            'BU',
            'Description (BU) (Business Unit)',
            'Site',
            'NVSO Date Completed (NV Sales Order No.) (NV Sales Order)',
            'Description (Product) (Product)',
            'Description2 (Product) (Product)',
            'CS No. (Stock Number) (Inventory New Vehicle)',
            'Engine No. (Stock Number) (Inventory New Vehicle)',
            'Chassis No. (Stock Number) (Inventory New Vehicle)',
            'Exterior Color (NV Sales Order No.) (NV Sales Order)',
            'Customer',
            'Method of Payment (NV Sales Order No.) (NV Sales Order)',
            'Financing Company (NV Sales Order No.) (NV Sales Order)',
            'Outstanding/Financing Amount (NV Sales Order No.) (NV Sales Order)',
            'BU (NV Sales Order No.) (NV Sales Order)',
            'NV Delivery Order No.',
            'Created On',
            'Sales Person (NV Sales Order No.) (NV Sales Order)',
            'Status (NV Sales Order No.) (NV Sales Order)',
        ];

        $rows = [
            ['id1', 'chk1', '9/29/2026 8:03', 'GS07', 'Geely', 'GS07-GEELY Gorordo-Sales', '9/24/2026', 'Geely EX5 EM-i Max', 'Geely EX5 EM-i Max 2027', 'FB452', 'ENG1', 'CHS1', 'Blue', 'RODOLFO JR. ARREZA CHUA', 'Bank PO', 'BPI', '500000.00', 'GS07', 'VDR-1', '9/24/2026 14:50', 'Sales 1', 'Active'],
            ['id2', 'chk2', '11/16/2026 9:35', 'GS07', 'Geely', 'GS07-GEELY Talisay Cebu-Sales', '9/24/2026', 'Geely EX5 EM-i Max', 'Geely EX5 EM-i Max 2027', 'FB449', 'ENG2', 'CHS2', 'Blue', 'MARIA NIZA LOPEZ BATOCAEL', 'Bank Financing', 'RCBC', '1230400.00', 'GS07', 'VDR-2', '9/24/2026 16:24', 'Sales 2', 'Active'],
            ['', '', '', 'GS07', 'Geely', 'GS07-GEELY Tarlac-Sales', '10/2/2026', 'Geely Emgrand Luxury', 'Geely Emgrand Luxury', 'JA168B', 'ENG3', 'CHS3', 'DARK BLUE', 'Oloyede Owolabi Akinwumi', 'Bank PO', 'BPI', '559200.00', 'GS07', 'VDR-3', '10/2/2026 12:35', 'Sales 3', 'Active'],
            ['', '', '', 'GS07', 'Geely', 'GS07-GEELY Lipa-Sales', '10/31/2026', 'Geely EX2 Max', 'GEELY EX2 MAX 2027', 'LS096', 'ENG4', 'CHS4', 'White', 'JANINE LADRILLO DAHINO', 'Bank PO', 'BPI', '830400.00', 'GS07', 'VDR-4', '10/31/2026 12:47', 'Sales 4', 'Active'],
            ['', '', '', 'GS07', 'Geely', 'GS07-GEELY Pampanga-Sales', '10/17/2026', 'Geely GX3 Pro Comfort', 'Geely GX3 Pro Comfort', 'BF493', 'ENG5', 'CHS5', 'White', 'THERESE ELAINE PARAS QUIAMBAO', 'Cash', '', '0.00', 'GS07', 'VDR-5', '10/17/2026 10:24', 'Sales 5', 'Active'],
        ];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Released Report LTO ALL Bra...');
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $hidden = $book->createSheet();
        $hidden->setTitle('hiddenSheet');
        $hidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $hidden->setCellValue('A1', 'xts_newvehicledeliveryorder:metadata');

        $path = tempnam(sys_get_temp_dir(), 'yana_').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        try {
            $file = new UploadedFile($path, 'Released Report LTO ALL Branches.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $preview = app(VehicleSpreadsheet::class)->preview($file, $admin);

            $this->assertSame([], $preview['errors']);
            $this->assertSame([], $preview['rejected']);
            $this->assertCount(5, $preview['rows']);
            foreach ($preview['rows'] as $row) {
                $this->assertTrue($row['variant_matched'], 'Expected matched fee variant for '.$row['original_model']);
            }
        } finally {
            @unlink($path);
        }
    }
}
