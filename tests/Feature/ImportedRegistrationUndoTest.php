<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\RegistrationDocumentText;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ImportedRegistrationUndoTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('registration_documents');
        $this->staff = $this->user(User::ROLE_LTO_STAFF);
        $this->actingAs($this->staff);
    }

    public function test_edit_page_has_separate_drop_zones_and_undo_forms_for_saved_documents(): void
    {
        $record = $this->registeredRecord();
        $response = $this->get(route('lto.edit', $record))->assertOk()
            ->assertSee('js/imported-registration.js')->assertSee('css/imported-registration.css');
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new DOMXPath($dom);

        $this->assertSame(2, $xpath->query('//*[@data-imported-document-zone]')->length);
        $this->assertSame(2, $xpath->query('//*[@data-imported-document-zone]//input[@type="file" and @disabled]')->length);
        $this->assertSame(2, $xpath->query('//*[@data-undo-imported-document and not(@hidden)]')->length);
        $this->assertSame(2, $xpath->query('//form[starts-with(@id, "undo-imported-document-") and not(ancestor::form)]')->length);
        $this->assertSame('Closed', $xpath->evaluate('string(//*[@data-imported-registration-status])'));

        $this->postJson(route('lto.imported-registration.undo', [$record, $record->importedRegistrationDocuments->first()]))->assertOk();
        $dom = new DOMDocument;
        @$dom->loadHTML($this->get(route('lto.edit', $record))->assertOk()->getContent());
        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@data-imported-document-zone]//input[@type="file" and not(@disabled)]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-undo-imported-document and not(@hidden)]')->length);
        $this->assertSame('On Going', $xpath->evaluate('string(//*[@data-imported-registration-status])'));
        $this->get(route('lto.index'))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->sole()->rfp_status === 'On Going');
    }

    public static function incompleteDocuments(): array
    {
        return [
            'no documents' => [[]],
            'OR only' => [['official_receipt']],
            'CR only' => [['certificate_of_registration']],
            'OR only with a short payment in progress' => [['official_receipt'], 'Approved'],
        ];
    }

    #[DataProvider('incompleteDocuments')]
    public function test_existing_imported_vehicles_with_missing_documents_show_on_going(array $types, string $shortPaymentStatus = 'None'): void
    {
        $record = $this->registeredRecord();
        $record->importedRegistrationDocuments()->whereNotIn('document_type', $types)->delete();
        $record->update(['short_payment_status' => $shortPaymentStatus]);

        $response = $this->get(route('lto.index'))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->sole()->rfp_status === 'On Going'
                && ! $records->sole()->rfp_selectable);
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//span[contains(@class, "badge") and normalize-space(.)="On Going"]')->length);

        $this->get(route('lto.edit', $record))->assertOk()->assertSee('On Going');
        $this->get(route('lto.show', $record))->assertOk()->assertSee('On Going');
    }

    public static function uploaders(): array
    {
        return [[User::ROLE_LTO_STAFF], [User::ROLE_LTO_SUPERVISOR]];
    }

    #[DataProvider('uploaders')]
    public function test_undo_removes_only_the_chosen_document_and_retains_imported_status(string $role): void
    {
        $record = $this->registeredRecord();
        $document = $record->importedRegistrationDocuments->firstWhere('document_type', 'official_receipt');
        $certificate = $record->importedRegistrationDocuments->firstWhere('document_type', 'certificate_of_registration');
        $user = $role === User::ROLE_LTO_STAFF ? $this->staff : $this->user($role);

        $this->actingAs($user)->postJson(route('lto.imported-registration.undo', [$record, $document]))
            ->assertOk()->assertJson(['success' => true]);

        $this->assertModelMissing($document);
        Storage::disk($document->disk)->assertMissing($document->path);
        $this->assertModelExists($certificate);
        Storage::disk($certificate->disk)->assertExists($certificate->path);
        $this->assertSame('On Going', $record->fresh()->status);
        $this->assertSame('Closed', $record->fresh()->yana_status);
        $this->assertNotNull($record->fresh()->imported_closed_at);
        $this->assertSame($user->id, $record->fresh()->updated_by);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_undo_then_upload_returns_the_new_saved_filename_and_undo_action(): void
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->andReturn(
            "OFFICIAL RECEIPT\nName: IMPORTED CUSTOMER\nEngine No: ENGINE-001\nChassis No: CHASSIS-001\nMV File No: MV-001\nPlate No: ABC1234\nAddress: 123 OTIS MANILA",
            "CERTIFICATE OF REGISTRATION\nName: IMPORTED CUSTOMER\nEngine No: ENGINE-001\nChassis No: CHASSIS-001\nMV File No: MV-001\nPlate No: ABC1234\nAddress: 123 OTIS MANILA"
        );
        $record = $this->registeredRecord();
        $document = $record->importedRegistrationDocuments->firstWhere('document_type', 'official_receipt');
        $certificate = $record->importedRegistrationDocuments->firstWhere('document_type', 'certificate_of_registration');
        $this->postJson(route('lto.imported-registration.undo', [$record, $document]))->assertOk();
        $file = UploadedFile::fake()->createWithContent('IMPORTED CUSTOMER OR.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

        $response = $this->postJson(route('lto.imported-registration.upload', $record), ['official_receipt' => $file])
            ->assertOk()->assertJsonPath('documents.official_receipt.original_name', 'IMPORTED CUSTOMER OR.pdf')
            ->assertJsonPath('documents.certificate_of_registration.original_name', $certificate->original_name);
        $replacement = $record->importedRegistrationDocuments()->where('document_type', 'official_receipt')->sole();
        $response->assertJsonPath('documents.official_receipt.undo_url', route('lto.imported-registration.undo', [$record, $replacement]));
        Storage::disk($replacement->disk)->assertExists($replacement->path);
        Storage::disk($certificate->disk)->assertExists($certificate->path);
        $this->get(route('lto.index'))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->sole()->rfp_status === 'Closed');
        $this->get(route('lto.edit', $record))->assertOk()->assertDontSee('On Going');

        // A stale Undo action must not remove a later upload.
        $this->postJson(route('lto.imported-registration.undo', [$record, $document]))->assertNotFound();
        $this->assertModelExists($replacement);
    }

    public function test_native_undo_returns_to_the_edit_page(): void
    {
        $record = $this->registeredRecord();
        $document = $record->importedRegistrationDocuments->first();

        $this->post(route('lto.imported-registration.undo', [$record, $document]), ['return_to_edit' => '1'])
            ->assertRedirect(route('lto.edit', $record))->assertSessionHas('success');
    }

    public static function unauthorizedUsers(): array
    {
        return [
            [User::ROLE_IT_ADMIN, 'active'],
            [User::ROLE_LTO_ADMIN, 'active'],
            [User::ROLE_DEALERS, 'active'],
            [User::ROLE_LTO_STAFF, 'inactive'],
            [User::ROLE_LTO_SUPERVISOR, 'inactive'],
        ];
    }

    #[DataProvider('unauthorizedUsers')]
    public function test_undo_requires_an_active_uploader(string $role, string $status): void
    {
        $record = $this->registeredRecord();
        $document = $record->importedRegistrationDocuments->first();

        $this->actingAs($this->user($role, $status))
            ->postJson(route('lto.imported-registration.undo', [$record, $document]))->assertForbidden();

        $this->assertModelExists($document);
        Storage::disk($document->disk)->assertExists($document->path);
    }

    public function test_undo_rejects_another_area_or_a_document_from_another_vehicle(): void
    {
        $record = $this->registeredRecord();
        $other = $this->registeredRecord('OTHER-UNIT');
        $document = $record->importedRegistrationDocuments->first();

        $this->postJson(route('lto.imported-registration.undo', [$other, $document]))->assertNotFound();
        $this->actingAs($this->user(User::ROLE_LTO_STAFF, region: 'CEBU'))
            ->postJson(route('lto.imported-registration.undo', [$record, $document]))->assertForbidden();

        $this->assertModelExists($document);
        Storage::disk($document->disk)->assertExists($document->path);
    }

    public function test_undo_preserves_the_file_until_commit_and_keeps_it_after_rollback(): void
    {
        $record = $this->registeredRecord();
        $document = $record->importedRegistrationDocuments->first();

        try {
            DB::transaction(function () use ($record, $document) {
                app(ImportedRegistrationWorkflow::class)->undo($record, $document, $this->staff);
                $this->assertModelMissing($document);
                Storage::disk($document->disk)->assertExists($document->path);
                throw new RuntimeException('Simulated rollback');
            });
            $this->fail('The transaction must roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated rollback', $exception->getMessage());
        }

        DB::transaction(fn () => User::factory()->create());
        $this->assertModelExists($document);
        Storage::disk($document->disk)->assertExists($document->path);
    }

    private function registeredRecord(string $csNo = 'IMPORTED-UNIT'): LtoRecord
    {
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'customer' => 'IMPORTED CUSTOMER', 'cs_no' => $csNo, 'status' => 'Closed',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001', 'mv_file_no' => 'MV-001',
            'plate_assignment' => 'ABC1234', 'address' => '123 OTIS MANILA',
            'has_physical_plate' => true,
            'yana_status' => 'Closed', 'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
            'created_by' => $this->staff->id,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = "imported-registrations/{$record->id}/{$type}.pdf";
            Storage::disk('registration_documents')->put($path, '%PDF-1.4');
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'registration_documents', 'path' => $path,
                'original_name' => 'IMPORTED CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf',
                'mime_type' => 'application/pdf', 'size' => 8,
                'uploaded_by' => $this->staff->id,
            ]);
        }

        return $record;
    }

    private function user(string $role, string $status = 'active', string $region = 'NCR'): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => $status, 'brand' => 'MG', 'region' => $region,
            'branch' => 'LTO '.$region.' Department',
        ]);
    }
}
