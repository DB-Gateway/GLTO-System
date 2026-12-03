<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleBranches;
use App\Support\VehicleFields;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VehicleBranchAliasAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
    }

    public function test_owned_records_with_either_branch_spelling_are_visible_only_in_the_assigned_area(): void
    {
        $staff = $this->staff();
        $canonical = LtoRecord::create($this->payload('ALIAS-CANONICAL'));
        $legacy = LtoRecord::create([...$this->payload('ALIAS-LEGACY'), 'branch' => 'SUZUKI SANTA ROSA']);
        $other = LtoRecord::create([...$this->payload('ALIAS-OTHER'), 'branch' => 'SUZUKI SAN PABLO', 'created_by' => null]);

        $visibleIds = app(LtoRequestWorkflow::class)->visibleRecords($staff)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$canonical->id, $legacy->id], $visibleIds);
        $this->get(route('lto.show', $canonical))->assertOk();
        $this->get(route('lto.show', $legacy))->assertOk();
        $this->get(route('lto.show', $other))->assertNotFound();
    }

    public function test_staff_with_an_alias_assignment_can_create_for_its_canonical_branch_and_area(): void
    {
        $this->staff();

        $this->post(route('lto.store'), $this->payload('ALIAS-CREATE'))
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('SUZUKI STA. ROSA', $record->branch);
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->get(route('lto.show', $record))->assertOk();
    }

    public function test_editing_a_legacy_alias_keeps_the_canonicalized_record_accessible(): void
    {
        $this->staff();
        $values = [...$this->payload('ALIAS-EDIT'), 'branch' => 'SUZUKI SANTA ROSA'];
        $record = LtoRecord::create($values);

        $this->get(route('lto.edit', $record))->assertOk();
        $this->put(route('lto.update', $record), [...$values, 'customer' => 'Updated Alias Customer'])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $record));

        $record->refresh();
        $this->assertSame('SUZUKI STA. ROSA', $record->branch);
        $this->assertSame('Updated Alias Customer', $record->customer);
        $this->get(route('lto.show', $record))->assertOk();
    }

    public function test_importing_five_canonical_entries_for_an_alias_assignment_keeps_them_accessible(): void
    {
        $staff = $this->staff();
        $spreadsheet = app(VehicleSpreadsheet::class);
        $preview = $spreadsheet->preview($this->file([
            VehicleFields::headers(),
            ...array_map(fn ($index) => [
                'SUZUKI STA. ROSA', 'SOUTH LUZON', 'Suzuki XL7', 'White', '2026-10-01',
                'ALIAS-IMPORT-'.$index, 'ENGINE-'.$index, 'CHASSIS-'.$index, 'Alias Import Customer', 'For Request',
            ], range(1, 5)),
        ]), $staff);

        $this->assertSame([], $preview['rejected']);
        $this->assertSame([], $preview['errors']);
        $this->assertSame('SUZUKI STA. ROSA', $preview['rows'][0]['values']['branch']);
        $result = $spreadsheet->persist($preview, $staff, app(LtoRequestWorkflow::class)->visibleRecords($staff));

        $this->assertSame(5, $result['imported']);
        $this->assertDatabaseCount('lto_records', 5);
        $record = LtoRecord::where('cs_no', 'ALIAS-IMPORT-1')->sole();
        $this->assertSame('SUZUKI STA. ROSA', $record->branch);
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->get(route('lto.show', $record))->assertOk();
    }

    public function test_unknown_branch_names_preserve_exact_visibility_without_adding_normalized_names(): void
    {
        $branch = 'Legacy  department';
        $staff = $this->staff($branch);
        $assigned = LtoRecord::create([...$this->payload('UNKNOWN-ASSIGNED'), 'branch' => $branch]);
        LtoRecord::create([...$this->payload('UNKNOWN-NORMALIZED'), 'branch' => 'LEGACY DEPARTMENT', 'created_by' => null]);
        LtoRecord::create([...$this->payload('UNKNOWN-OTHER'), 'branch' => 'Other department', 'created_by' => null]);

        $this->assertSame([$branch], VehicleBranches::namesFor($branch));
        $this->assertSame([$assigned->id], app(LtoRequestWorkflow::class)->visibleRecords($staff)->pluck('id')->all());
        $this->assertSame([], VehicleBranches::namesFor(null));
        $this->assertSame([], VehicleBranches::namesFor('   '));
        $this->assertFalse(VehicleBranches::same(null, ''));
        $this->assertTrue(VehicleBranches::same(' suzuki santa rosa ', 'SUZUKI STA. ROSA'));
        $this->assertFalse(VehicleBranches::same('SUZUKI STA. ROSA', 'SUZUKI SAN PABLO'));
    }

    private function staff(string $branch = 'SUZUKI SANTA ROSA'): User
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'SUZUKI', 'branch' => $branch, 'region' => 'SOUTH LUZON',
        ]);
        $this->actingAs($staff);

        return $staff;
    }

    private function payload(string $csNo): array
    {
        return [
            'brand' => 'SUZUKI', 'branch' => 'SUZUKI STA. ROSA', 'region' => 'SOUTH LUZON',
            'model' => 'Suzuki XL7', 'color' => 'White', 'customer' => 'Alias Customer',
            'cs_no' => $csNo, 'yana_status' => 'For Request',
            'created_by' => auth()->id(),
        ];
    }

    private function file(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'vehicle-alias-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
