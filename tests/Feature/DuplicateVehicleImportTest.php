<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PendingVehicleImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DuplicateVehicleImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_filename_prompts_to_continue_without_replacing_saved_progress_after_login(): void
    {
        $staff = $this->staff();
        $token = $this->stage();
        $this->post(route('lto.import.remove'), ['token' => $token, 'row' => 3])
            ->assertRedirect(route('lto.import.review', ['token' => $token]))->assertSessionHasNoErrors();
        $this->post(route('lto.import.minimize'), ['token' => $token, 'return_to' => 'lto'])->assertRedirect();
        $path = 'vehicle-imports/'.$token.'.json';
        $preview = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        // Seed already-saved documents to verify that a duplicate upload preserves them.
        $savedFiles = [];
        foreach (['official_receipt' => 'OR', 'certificate_of_registration' => 'CR'] as $type => $suffix) {
            $savedFiles[] = $file = 'vehicle-imports/'.$token.'/2/'.Str::uuid().'.pdf';
            Storage::disk('local')->put($file, '%PDF-1.4 saved document');
            $preview['registration_documents'][2][$type] = [
                'path' => $file, 'original_name' => 'CUSTOMER 001 '.$suffix.'.pdf', 'mime_type' => 'application/pdf',
            ];
        }
        Storage::disk('local')->put($path, json_encode($preview, JSON_THROW_ON_ERROR));
        $original = Storage::disk('local')->get($path);
        $this->post(route('logout'))->assertRedirect('/');
        $this->actingAs($staff);

        // Changed contents and direct imports must also prompt for the saved filename.
        $this->upload(prefix: 'CHANGED', saveAsDraft: false)->assertRedirect(route('lto.index'))
            ->assertSessionHas('existing_vehicle_import', $token)->assertSessionMissing('vehicle_import_errors');

        $this->assertDatabaseCount('vehicle_import_drafts', 1);
        $this->assertDatabaseEmpty('lto_records');
        $this->assertSame($original, Storage::disk('local')->get($path));
        foreach ($savedFiles as $file) {
            Storage::disk('local')->assertExists($file);
        }
        $index = $this->get(route('lto.index'))->assertOk()->assertSee('data-existing-import-draft', false)
            ->assertSee('A saved draft for this filename already exists. Would you like to continue it?')
            ->assertSee(route('lto.import.review', ['token' => $token]));
        $document = new \DOMDocument;
        @$document->loadHTML($index->getContent());
        $this->assertSame(1, (new \DOMXPath($document))->query('//details[@data-import-draft-control and @open]')->length);
        $this->get(route('lto.import.review', ['token' => $token]))->assertOk()
            ->assertSee('CUSTOMER 001 OR.pdf')->assertSee('CUSTOMER 001 CR.pdf')->assertDontSee('CHANGED-001')
            ->assertViewHas('preview', fn ($preview) => count($preview['rows']) === 4);
    }

    public function test_filename_matching_ignores_letter_case(): void
    {
        $this->staff();
        $token = $this->stage();
        $this->upload(filename: 'REGISTERED-VEHICLES.xlsx')->assertRedirect(route('lto.index'))
            ->assertSessionHas('existing_vehicle_import', $token);
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
    }

    public function test_a_duplicate_found_while_staging_also_prompts_instead_of_creating_another_draft(): void
    {
        $this->staff();
        $token = $this->stage();
        // Simulate a draft becoming available after the initial controller check.
        $this->partialMock(PendingVehicleImport::class, function (MockInterface $mock) {
            $mock->shouldReceive('findByFilename')->once()->ordered()->andReturnNull();
            $mock->shouldReceive('findByFilename')->once()->ordered()->passthru();
        });

        $this->upload()->assertRedirect(route('lto.index'))->assertSessionHas('existing_vehicle_import', $token)
            ->assertSessionMissing('vehicle_import_errors');
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
        $this->assertSame(['vehicle-imports/'.$token.'.json'], Storage::disk('local')->files('vehicle-imports'));
    }

    public function test_another_accounts_same_filename_does_not_block_or_expose_its_draft(): void
    {
        $this->staff();
        $first = $this->stage();
        $this->staff();
        $second = $this->stage();

        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('vehicle_import_drafts', 2);
        $this->get(route('lto.index'))->assertOk()->assertDontSee($first)
            ->assertViewHas('importDrafts', fn ($drafts) => count($drafts) === 1 && $drafts[0]['token'] === $second);
    }

    public function test_expired_missing_and_cancelled_drafts_allow_the_filename_to_be_uploaded_again(): void
    {
        $this->staff();
        $expired = $this->stage();
        $this->travel(8)->days();
        $replacement = $this->stage();
        $this->assertNotSame($expired, $replacement);
        Storage::disk('local')->assertMissing('vehicle-imports/'.$expired.'.json');

        Storage::disk('local')->delete('vehicle-imports/'.$replacement.'.json');
        $newToken = $this->stage();
        $this->assertNotSame($replacement, $newToken);
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
        $this->post(route('lto.import.cancel'), ['token' => $newToken])->assertRedirect(route('lto.index'));
        $this->assertNotSame($newToken, $this->stage());
        $this->assertDatabaseCount('vehicle_import_drafts', 1);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_different_filenames_create_separate_drafts(): void
    {
        $this->staff();
        $first = $this->stage();
        $second = $this->upload(filename: 'another-workbook.xlsx')->assertOk()->viewData('token');

        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('vehicle_import_drafts', 2);
        $this->get(route('lto.index'))->assertOk()->assertSee('registered-vehicles.xlsx')->assertSee('another-workbook.xlsx');
    }

    private function staff(): User
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'LTO NCR Department',
        ]);
        $this->actingAs($staff);

        return $staff;
    }

    private function stage(): string
    {
        return $this->upload()->assertOk()->assertViewIs('lto.import-review')->viewData('token');
    }

    private function upload(string $filename = 'registered-vehicles.xlsx', string $prefix = 'SAVED', bool $saveAsDraft = true): TestResponse
    {
        $book = new Spreadsheet;
        $rows = [['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS']];
        foreach (range(1, 5) as $index) {
            $identity = sprintf('%03d', $index);
            $rows[] = ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-20', $prefix.'-'.$identity,
                'ENGINE-'.$identity, 'CHASSIS-'.$identity, 'CUSTOMER '.$identity, $index === 1 ? 'Closed' : 'For Request'];
        }
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'duplicate-import-');
        try {
            (new Xlsx($book))->save($path);

            return $this->post(route('lto.import'), [
                'file' => new UploadedFile($path, $filename, null, null, true), 'save_as_draft' => $saveAsDraft,
            ]);
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }
}
