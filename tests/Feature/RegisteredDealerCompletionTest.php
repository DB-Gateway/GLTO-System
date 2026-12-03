<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\DealerReceiptWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class RegisteredDealerCompletionTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    #[DataProvider('registeredStatuses')]
    public function test_registration_is_registered_until_the_dealer_finishes(string $status): void
    {
        [$record, $rfp] = $this->registration($status);
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertSame('REGISTERED', $rfp->displayStatus());
        $this->assertFalse($rfp->isCompleted());
        $this->assertSame('REGISTERED', strtoupper($workflow->vehicleDisplayStatus($record)));
        $this->assertSame('Registered', VehicleFields::exportRegistrationStatus($record));

        $this->receive($record);
        $this->assertSame('COMPLETED', $rfp->fresh()->displayStatus());
        $this->assertTrue($rfp->fresh()->isCompleted());
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh()));
        $this->assertSame('Completed', VehicleFields::exportRegistrationStatus($record->fresh()));
    }

    public static function registeredStatuses(): array
    {
        return [['Registered'], ['Completed'], ['Closed'], ['Finished']];
    }

    public function test_request_requires_every_vehicle_and_reverts_when_dealer_receipt_is_undone(): void
    {
        [$first, $rfp] = $this->registration();
        [$second] = $this->registration(request: $rfp);
        $dealer = $this->dealer();
        $this->actingAs($dealer);

        $this->confirm($first)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($first->fresh(), $dealer));
        $this->assertSame('REGISTERED', $rfp->fresh()->displayStatus());
        $this->get(route('lto.index', ['unit_status' => 'registered']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $second->id);
        $this->get(route('lto.index', ['rfp_status' => 'Completed']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->confirm($second)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', $rfp->fresh()->displayStatus());
        $this->get(route('lto.index', ['unit_status' => 'registered']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->get(route('lto.index', ['rfp_status' => 'Registered']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->get(route('lto.index', ['rfp_status' => 'Completed']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('<strong>COMPLETED</strong>', false);
        $this->get(route('lto.index', ['unit_status' => 'done']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2)
            ->assertSee('COMPLETED');

        $this->post(route('lto.receipt-confirmation.undo', $second), ['password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('REGISTERED', $rfp->fresh()->displayStatus());
        $this->assertFalse($rfp->fresh()->isCompleted());
        $this->get(route('lto.index', ['unit_status' => 'done']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
    }

    public function test_registered_filter_url_still_works_without_a_dealer_dropdown_option(): void
    {
        [$record] = $this->registration();
        $this->actingAs($this->dealer());
        $this->get(route('dashboard'))->assertOk()->assertDontSee('id="dashboardCustomerReceivedTitle"', false);
        $this->get(route('lto.index', ['unit_status' => 'registered']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->assertDontSee('<option value="registered"', false);
        $this->transmitCustomerRecord($record);
        $this->confirm($record)->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1])->assertSee('COMPLETED');
    }

    public function test_imported_registered_vehicle_can_be_completed_and_undone(): void
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'IMPORTED-REGISTERED',
            'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'imported_closed_at' => now(),
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }
        $dealer = $this->dealer();
        $this->actingAs($dealer);
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Registered', $workflow->vehicleDisplayStatus($record, $dealer));
        $this->confirm($record)->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', $workflow->vehicleDisplayStatus($record->fresh(), $dealer));
        $this->post(route('lto.receipt-confirmation.undo', $record), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('Registered', $workflow->vehicleDisplayStatus($record->fresh(), $dealer));
    }

    public function test_migration_renames_legacy_statuses_and_preserves_dealer_completion(): void
    {
        [$record, $rfp] = $this->registration('Completed');
        $record->update(['yana_status' => 'Completed']);
        $this->receive($record);
        $migration = require database_path('migrations/2026_11_13_020000_rename_registration_completed_statuses_to_registered.php');
        $migration->up();
        $this->assertSame('Registered', $record->fresh()->status);
        $this->assertSame('Registered', $record->fresh()->yana_status);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertSame('COMPLETED', $rfp->fresh()->displayStatus());
        $this->assertTrue(app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query())->whereKey($record)->exists());
        $migration->down();
        $this->assertSame('Completed', $record->fresh()->status);
        $migration->up();
        $this->assertSame('Registered', $record->fresh()->status);
    }

    public function test_import_options_show_registered_and_normalize_older_completed_values(): void
    {
        $this->assertSame(['For Request', 'Registered'], VehicleFields::definitions()['yana_status']['options']);
        foreach (['Registered', 'Closed', 'Completed'] as $status) {
            $this->assertSame('Registered', VehicleFields::normalizeStatus($status));
        }
    }

    public function test_request_export_uses_registered_and_completed_statuses_and_filters(): void
    {
        [$record] = $this->registration();
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($supervisor);

        foreach (['Registered', 'Completed'] as $status) {
            if ($status === 'Completed') {
                $this->receive($record);
            }
            $response = $this->get(route('rfp.export.list', ['status' => $status]))->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'glps-status-');
            try {
                file_put_contents($path, $response->streamedContent());
                $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
                $this->assertSame(2, $book->getActiveSheet()->getHighestDataRow());
                $this->assertSame(strtoupper($status), $book->getActiveSheet()->getCell('D2')->getValue());
                $book->disconnectWorksheets();
            } finally {
                unlink($path);
            }
        }
    }

    private function registration(string $status = 'Registered', ?PaymentRequest $request = null): array
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'REGISTERED-'.LtoRecord::count(),
            'status' => $status, 'has_physical_plate' => true,
        ]);
        $request ??= PaymentRequest::create([
            'rfp_number' => 'REGISTERED-'.PaymentRequest::count(), 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI',
            'from_region' => 'NCR', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'status' => $status, 'total_amount' => 1000,
        ]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 1000]);
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create($this->document($type));
        }

        return [$record, $request->fresh()];
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
            'original_name' => 'proof.pdf', 'mime_type' => 'application/pdf', 'size' => 15];
    }

    private function receive(LtoRecord $record): void
    {
        $record->update(['dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now()]);
    }

    private function dealer(): User
    {
        return User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active',
            'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
    }

    private function confirm(LtoRecord $record): \Illuminate\Testing\TestResponse
    {
        return $this->patch(route('lto.receipt-confirmation.update', $record), [
            'received_or' => true, 'received_cr' => true, 'received_plate' => true,
        ]);
    }
}
