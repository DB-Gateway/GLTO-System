<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\ResetLtoData;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ImportedRegistrationCleanupTest extends TestCase
{
    // Laravel runs after-commit callbacks when each explicit transaction below commits.
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('local');
        Storage::fake('registration_documents');
    }

    public function test_deleting_a_vehicle_removes_its_imported_documents_only_after_commit(): void
    {
        $record = $this->registeredRecord('DELETE-CLOSED');
        $other = $this->registeredRecord('KEEP-CLOSED');
        $paths = $record->importedRegistrationDocuments()->pluck('path')->all();
        $otherPaths = $other->importedRegistrationDocuments()->pluck('path')->all();

        DB::transaction(function () use ($record, $paths) {
            $record->delete();

            $this->assertDatabaseMissing('lto_records', ['id' => $record->id]);
            $this->assertDatabaseMissing('imported_registration_documents', ['lto_record_id' => $record->id]);
            Storage::disk('registration_documents')->assertExists($paths);
        });

        Storage::disk('registration_documents')->assertMissing($paths);
        Storage::disk('registration_documents')->assertExists($otherPaths);
        $this->assertDatabaseHas('lto_records', ['id' => $other->id]);
        $this->assertDatabaseCount('imported_registration_documents', 2);
    }

    public function test_rolling_back_vehicle_deletion_keeps_its_documents_and_files(): void
    {
        $record = $this->registeredRecord('ROLLBACK-CLOSED');
        $paths = $record->importedRegistrationDocuments()->pluck('path')->all();

        try {
            DB::transaction(function () use ($record) {
                $record->delete();
                throw new RuntimeException('Simulated vehicle deletion failure.');
            });
            $this->fail('The simulated vehicle deletion must roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated vehicle deletion failure.', $exception->getMessage());
        }

        $this->assertDatabaseHas('lto_records', ['id' => $record->id]);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
        // A later unrelated commit must not execute a rolled-back cleanup callback.
        DB::transaction(fn () => User::factory()->create());
        Storage::disk('registration_documents')->assertExists($paths);
    }

    public function test_reset_cleans_imported_registration_metadata_and_private_files(): void
    {
        $record = $this->registeredRecord('RESET-CLOSED');
        $paths = $record->importedRegistrationDocuments()->pluck('path')->all();
        Storage::disk('registration_documents')->put('unrelated/kept.pdf', '%PDF-1.4');

        $counts = app(ResetLtoData::class)->reset();

        $this->assertSame(2, $counts['imported_registration_documents']);
        $this->assertSame(0, $counts['vehicle_registration_documents']);
        $this->assertSame(1, $counts['lto_records']);
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('imported_registration_documents');
        Storage::disk('registration_documents')->assertMissing($paths);
        Storage::disk('registration_documents')->assertExists('unrelated/kept.pdf');
    }

    public function test_failed_reset_retains_imported_registration_metadata_and_files(): void
    {
        $record = $this->registeredRecord('RESET-ROLLBACK');
        $paths = $record->importedRegistrationDocuments()->pluck('path')->all();
        DB::unprepared("CREATE TRIGGER prevent_imported_reset BEFORE DELETE ON lto_records BEGIN SELECT RAISE(ABORT, 'Simulated reset failure'); END");

        try {
            app(ResetLtoData::class)->reset();
            $this->fail('The simulated reset failure must roll back.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Simulated reset failure', $exception->getMessage());
        }

        $this->assertDatabaseHas('lto_records', ['id' => $record->id]);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        Storage::disk('registration_documents')->assertExists($paths);
        DB::transaction(fn () => User::factory()->create());
        Storage::disk('registration_documents')->assertExists($paths);
    }

    public function test_reset_overview_counts_direct_import_registration_documents(): void
    {
        $this->registeredRecord('COUNT-CLOSED');
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $this->actingAs($admin)->get(route('admin.lto-data-reset.index'))
            ->assertOk()->assertViewHas('counts', fn ($counts) => $counts['Registration documents'] === 2);

        $this->assertDatabaseCount('imported_registration_documents', 2);
    }

    private function registeredRecord(string $csNo): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR',
            'model' => 'MG 5', 'customer' => 'Imported Customer', 'cs_no' => $csNo,
            'status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = "imported-registrations/{$record->id}/{$type}.pdf";
            $contents = "%PDF-1.4\n{$label}";
            Storage::disk('registration_documents')->put($path, $contents);
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $path,
                'original_name' => "{$type}.pdf", 'mime_type' => 'application/pdf', 'size' => strlen($contents),
            ]);
        }

        return $record;
    }
}
