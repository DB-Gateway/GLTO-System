<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\VehicleSpreadsheet;
use App\Services\VehicleTemplate;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VehicleRegistrationIdentityFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'region' => 'NCR', 'brand' => 'MG', 'branch' => 'MG OTIS',
        ]));
    }

    public function test_manual_entry_and_edit_preserve_registration_identity_fields(): void
    {
        $this->get(route('lto.create'))->assertOk()
            ->assertSee('name="mv_file_no"', false)->assertSee('name="plate_assignment"', false)
            ->assertSee('name="address"', false)->assertSee('ALL CAPS');

        $this->post(route('lto.store'), $this->payload())->assertSessionHasNoErrors();
        $record = LtoRecord::sole();
        $this->assertSame('001234567890123', $record->mv_file_no);
        $this->assertSame('NAA 1234', $record->plate_assignment);
        $this->assertSame('123 SAMPLE STREET, MAKATI CITY', $record->address);

        $this->put(route('lto.update', $record), [...$this->payload(),
            'mv_file_no' => '009876543210', 'plate_assignment' => ' NBB 9876 ',
            'address' => '456 NEW ROAD, MAKATI CITY',
        ])->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertSame('009876543210', $record->mv_file_no);
        $this->assertSame('NBB 9876', $record->plate_assignment);
        $this->assertSame('456 NEW ROAD, MAKATI CITY', $record->address);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('009876543210')->assertSee('NBB 9876')->assertSee('456 NEW ROAD, MAKATI CITY');
    }

    public function test_lowercase_customer_is_rejected_without_silently_changing_the_name(): void
    {
        $this->post(route('lto.store'), [...$this->payload(), 'customer' => 'Abram Lance Cuviñar'])
            ->assertSessionHasErrors(['customer' => 'CUSTOMER NAME must be entered in ALL CAPS.']);
        $this->assertDatabaseEmpty('lto_records');

        $this->post(route('lto.store'), [...$this->payload(), 'customer' => 'ABRAM LANCE CUVIÑAR'])
            ->assertSessionHasNoErrors();
        $record = LtoRecord::sole();
        $this->put(route('lto.update', $record), [...$this->payload(), 'customer' => 'ABRAM LANCE Cuviñar'])
            ->assertSessionHasErrors('customer');
        $this->assertSame('ABRAM LANCE CUVIÑAR', $record->fresh()->customer);
    }

    public function test_template_and_import_keep_leading_zeros_and_recognize_registration_heading_aliases(): void
    {
        $book = app(VehicleTemplate::class)->create();
        $sheet = $book->getActiveSheet();
        $this->assertSame(VehicleFields::headers(), $sheet->rangeToArray('A1:M1')[0]);
        $this->assertSame('@', $sheet->getStyle('K2')->getNumberFormat()->getFormatCode());
        $this->assertSame('@', $sheet->getStyle('L2')->getNumberFormat()->getFormatCode());
        $sheet->setCellValue('K1', 'FILE NO.');
        $sheet->setCellValue('L1', 'PLATE NUMBER');
        $sheet->setCellValue('M1', 'CUSTOMER ADDRESS');
        for ($row = 2; $row <= 6; $row++) {
            $sheet->fromArray(['MG OTIS', 'NCR', 'MG 5', 'White', null, 'IDENTITY-'.$row,
                'ENGINE-'.$row, 'CHASSIS-'.$row, 'CUSTOMER '.$row, 'For Request',
                null, 'NAA 123'.$row, '123 SAMPLE STREET, MAKATI CITY'], null, 'A'.$row);
            $sheet->setCellValueExplicit('K'.$row, '0000123400'.$row, DataType::TYPE_STRING);
        }
        $service = app(VehicleSpreadsheet::class);
        $preview = $service->preview($this->xlsx($book), auth()->user());
        $this->assertSame([], $preview['rejected']);
        $service->persist($preview, auth()->user(), LtoRecord::query());
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'IDENTITY-2', 'mv_file_no' => '00001234002',
            'plate_assignment' => 'NAA 1232', 'address' => '123 SAMPLE STREET, MAKATI CITY']);
    }

    public function test_import_preview_rejects_lowercase_customer_and_preserves_its_original_value(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(VehicleFields::headers(), null, 'A1');
        for ($row = 2; $row <= 6; $row++) {
            $sheet->fromArray(['MG OTIS', 'NCR', 'MG 5', 'White', null, 'NAME-'.$row,
                'ENGINE-'.$row, 'CHASSIS-'.$row, $row === 3 ? 'Customer Three' : 'CUSTOMER '.$row,
                'For Request'], null, 'A'.$row);
        }
        $preview = app(VehicleSpreadsheet::class)->preview($this->xlsx($book), auth()->user());
        $this->assertCount(1, $preview['rejected']);
        $this->assertSame(3, $preview['rejected'][0]['row']);
        $this->assertStringContainsString('ALL CAPS', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertDatabaseEmpty('lto_records');
    }

    private function payload(): array
    {
        return ['brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'cs_no' => 'MANUAL-IDENTITY', 'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'customer' => 'ABRAM LANCE CUVINAR', 'mv_file_no' => '001234567890123',
            'plate_assignment' => 'NAA 1234', 'address' => '123 SAMPLE STREET, MAKATI CITY'];
    }

    private function xlsx(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'vehicle-identity-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
