<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\AdminImportedTimelineUndo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminImportedTimelineUndoTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_undo_imported_requirements_with_password_and_preserve_document_history(): void
    {
        Storage::fake('registration_documents');
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'IMPORTED-UNDO', 'status' => 'Closed',
            'yana_status' => 'Registered', 'imported_closed_at' => now(), 'has_physical_plate' => true,
        ]);
        $path = 'imported-registrations/test.pdf';
        Storage::disk('registration_documents')->put($path, '%PDF-1.4 original');
        $document = $record->importedRegistrationDocuments()->create([
            'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => $path,
            'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 17,
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR']);
        $page = $this->actingAs($admin)->get(route('lto.show', $record))->assertOk()->assertSee('Undo Official Receipt');
        preg_match('/name="state_token" value="([a-f0-9]{64})"/', $page->getContent(), $match);
        $this->assertNotEmpty($match[1] ?? null);
        $token = app(AdminImportedTimelineUndo::class)->stateToken($record->fresh());
        $this->assertSame($token, $match[1]);
        $payload = ['state_token' => $token, 'action' => 'official_receipt', 'password' => 'password'];
        $this->actingAs($staff)->post(route('lto.imported-timeline.undo', $record), $payload)->assertForbidden();
        $this->actingAs($admin)->post(route('lto.imported-timeline.undo', $record), [...$payload, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertModelExists($document);
        $this->post(route('lto.imported-timeline.undo', $record), $payload)->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        Storage::disk('registration_documents')->assertExists($path);
        $this->assertSame('On Going', $record->fresh()->status);
        $this->assertNotNull($record->fresh()->imported_closed_at);
        $audit = DB::table('imported_timeline_undo_audits')->sole();
        $this->assertSame($path, json_decode($audit->previous_state, true)['document']['path']);
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Undo history')->assertSee($admin->name);
        $this->get(route('lto.imported-timeline.download', [$record, $audit->id]))->assertOk()->assertDownload('receipt.pdf');
        $this->post(route('lto.imported-timeline.undo', $record), $payload)->assertSessionHasErrors('undo');
        $this->assertDatabaseCount('imported_timeline_undo_audits', 1);

        $plateToken = app(AdminImportedTimelineUndo::class)->stateToken($record->fresh());
        $this->post(route('lto.imported-timeline.undo', $record), [
            'state_token' => $plateToken, 'action' => 'physical_plate', 'password' => 'password',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->has_physical_plate);
        $this->assertSame('On Going', $record->fresh()->status);
        $this->assertDatabaseCount('imported_timeline_undo_audits', 2);
    }
}
