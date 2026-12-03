<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesCustomerTransmittals;
use Tests\TestCase;

class DealerReceiptDashboardTest extends TestCase
{
    use CreatesCustomerTransmittals, RefreshDatabase;

    public function test_receipt_authorization_status_and_filter_include_only_visible_completed_units_missing_signed_receipts(): void
    {
        $dealer = $this->dealer();
        $missing = $this->record();
        $authorizationOnly = $this->record();
        $this->document($authorizationOnly, DealerReceiptDocument::AUTHORIZATION_LETTER);
        $signedOnly = $this->record();
        $this->document($signedOnly, DealerReceiptDocument::SIGNED_RECEIPT);
        $this->record(['status' => 'Encoded', 'yana_status' => 'For Request', 'imported_closed_at' => null]);
        $this->record(['branch' => 'HONDA PASIG']);
        $this->record(['region' => 'CEBU']);

        $dashboard = $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingReceiptUploadsCount', 2);
        $this->assertSame(1, $this->xpath($dashboard)->query('//*[@id="dashboardDealerRegistrationTitle" and normalize-space(.)="Registration Documents"]')->length);
        $cardUrl = route('lto.index', ['scope' => 'units', 'unit_status' => 'pending_receipt_uploads']);
        $table = $this->get($cardUrl)->assertOk()
            ->assertViewHas('unitStatus', 'pending_receipt_uploads')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2
                && $rows->getCollection()->pluck('record.id')->sort()->values()->all() === [$missing->id, $authorizationOnly->id]);
        $xpath = $this->xpath($table);
        $this->assertSame(0, $xpath->query('//select[@name="unit_status"]/option[@value="pending_receipt_uploads"]')->length);

        $this->post(route('lto.receipt-documents.upload', $missing), [
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned receipt"),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingReceiptUploadsCount', 1);
        $this->get($cardUrl)->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1
            && $rows->first()['record']->id === $authorizationOnly->id);
    }

    public function test_done_status_filter_and_vehicle_badges_require_all_three_manual_receiving_checks(): void
    {
        $dealer = $this->dealer();
        $partial = $this->record(['dealer_received_or_at' => now(), 'dealer_received_cr_at' => now()]);
        $done = $this->record([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $dashboard = $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1]);
        $cardUrl = route('lto.index', ['scope' => 'units', 'unit_status' => 'done']);
        $this->assertSame('Completed Transmittal', trim($this->xpath($dashboard)->evaluate(
            'string(//tr[@data-table-row-key="'.$done->id.'"]//*[contains(@class,"status-card-tone-badge")])')));

        $table = $this->get($cardUrl)->assertOk()
            ->assertViewHas('unitStatus', 'done')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $done->id);
        $xpath = $this->xpath($table);
        $this->assertSame('Completed Transmittal', trim($xpath->evaluate('string(//*[@id="lto-vehicle-row-'.$done->id.'"]//*[@data-vehicle-status-badge])')));
        $this->assertSame('Completed', $xpath->evaluate('string(//*[@id="lto-vehicle-row-'.$done->id.'"]/@data-export-current-status)'));
        $this->assertStringContainsString('The dealer has received the physical plate.', $xpath->evaluate('string(//*[@id="lto-vehicle-row-'.$done->id.'"]//button[normalize-space(.)="Physical Plate"]/@data-document-notice)'));
        $or = $done->importedRegistrationDocuments()->where('document_type', ImportedRegistrationDocument::OFFICIAL_RECEIPT)->firstOrFail();
        $this->assertSame(route('lto.imported-registration.preview', [$done, $or]), $xpath->evaluate('string(//*[@data-vehicle-documents]//a[normalize-space(.)="OR"]/@href)'));
        $this->assertSame(1, $xpath->query('//*[@data-document-viewer="lto"]')->length);

        $this->patch(route('lto.receipt-confirmation.update', $partial), [
            'received_or' => true, 'received_cr' => true, 'received_plate' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('customerReceivedCounts', ['or' => 2, 'cr' => 2, 'plate' => 2]);
        $this->get($cardUrl)->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 2);

        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR',
        ]);
        $dashboard = $this->actingAs($supervisor)->get(route('dashboard'))->assertOk();
        $this->assertSame('Completed Transmittal', $this->xpath($dashboard)->evaluate(
            'normalize-space(//tr[@data-table-row-key="'.$done->id.'"]//*[contains(@class,"status-card-tone-badge tone-green")])'));
    }

    public function test_customer_receiving_filter_urls_still_return_matches_without_dropdown_options(): void
    {
        $dealer = $this->dealer();
        $this->actingAs($dealer);
        $orOnly = $this->record();
        $orAndCr = $this->record();
        $allReceived = $this->record();
        $uploadedOnly = $this->record();
        $this->document($uploadedOnly, DealerReceiptDocument::SIGNED_RECEIPT);

        foreach ([[$orOnly, false, false], [$orAndCr, true, false], [$allReceived, true, true]] as [$record, $cr, $plate]) {
            $this->patch(route('lto.receipt-confirmation.update', $record), [
                'received_or' => true, 'received_cr' => $cr, 'received_plate' => $plate,
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        foreach ([['branch' => 'HONDA PASIG'], ['region' => 'CEBU'], [
            'status' => 'Processing', 'yana_status' => 'For Request', 'imported_closed_at' => null,
        ]] as $overrides) {
            $this->record(array_replace([
                'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            ], $overrides));
        }

        $dashboard = $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1]);
        $xpath = $this->xpath($dashboard);
        $this->assertSame(0, $xpath->query('//*[@id="dashboardCustomerReceivedTitle"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="dashboardDealerRegistrationTitle" and normalize-space(.)="Registration Documents"]')->length);

        foreach (['customer_received_or', 'customer_received_cr', 'customer_received_plate'] as $filter) {
            $table = $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => $filter]))->assertOk()
                ->assertViewHas('unitStatus', $filter)
                ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->all() === [$allReceived->id]);
            $this->assertSame(0, $this->xpath($table)->query('//select[@name="unit_status"]/option[@value="'.$filter.'"]')->length);
        }

        $this->post(route('lto.receipt-confirmation.undo', $orAndCr), ['password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('customerReceivedCounts', ['or' => 1, 'cr' => 1, 'plate' => 1]);
        $this->get(route('lto.index', ['unit_status' => 'customer_received_cr']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->id === $allReceived->id);
    }

    public function test_customer_receiving_filters_show_zero_for_customers_without_dealer_confirmations(): void
    {
        $this->record();
        $dashboard = $this->actingAs($this->dealer())->get(route('dashboard'))->assertOk()
            ->assertViewHas('customerReceivedCounts', ['or' => 0, 'cr' => 0, 'plate' => 0]);
        $this->assertSame(0, $this->xpath($dashboard)->query('//*[@id="dashboardCustomerReceivedTitle"]')->length);
        foreach (['customer_received_or', 'customer_received_cr', 'customer_received_plate'] as $filter) {
            $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => $filter]))->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        }
    }

    public function test_dealer_receiving_count_and_filter_only_include_lto_closed_units_missing_a_confirmation(): void
    {
        $dealer = $this->dealer();
        $pending = $this->record(['dealer_received_or_at' => now()]);
        $this->record([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        $this->record([
            'status' => 'Processing', 'yana_status' => 'For Request', 'imported_closed_at' => null,
        ]);

        $dashboard = $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('dealerPendingReceivingCount', 1);
        $this->assertSame(1, $this->xpath($dashboard)->query('//*[@id="dashboardDealerRegistrationTitle" and normalize-space(.)="Registration Documents"]')->length);
        $filterUrl = route('lto.index', ['scope' => 'units', 'unit_status' => 'pending_dealer_receipts']);
        $this->get($filterUrl)->assertOk()
            ->assertViewHas('unitStatus', 'pending_dealer_receipts')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1
                && $rows->first()['record']->id === $pending->id);
    }

    public function test_receiving_filter_urls_remain_role_scoped_and_the_options_are_hidden(): void
    {
        $record = $this->record([
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now(),
        ]);
        foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_ADMIN, User::ROLE_IT_ADMIN, User::ROLE_GM, User::ROLE_CENTRAL_ADMIN, User::ROLE_CNC] as $role) {
            $user = User::factory()->create(['role' => $role, 'region' => 'NCR', 'status' => 'active']);
            if ($user->isLTOStaff()) {
                $record->forceFill(['created_by' => $user->id])->save();
            }
            $dashboard = $this->actingAs($user)->get(route('dashboard'))->assertOk();
            $xpath = $this->xpath($dashboard);
            $this->assertSame(0, $xpath->query('//*[@id="dashboardCustomerReceivedTitle"]')->length);
            foreach (['customer_received_or', 'customer_received_cr', 'customer_received_plate'] as $filter) {
                $table = $this->get(route('lto.index', ['unit_status' => $filter]))->assertOk()
                    ->assertViewHas('unitStatus', $user->isDealerPortalViewer() ? $filter : '');
                $this->assertSame(0, $this->xpath($table)->query('//select[@name="unit_status"]/option[starts-with(@value,"customer_received_")]')->length);
            }
            $this->assertSame(1, $xpath->query('//*[@id="dashboardDealerRegistrationTitle" or @id="dashboardOngoingRegistrationTitle"][normalize-space(.)="Registration Documents"]')->length);
            if (! $user->isDealerPortalViewer()) {
                foreach (['done', 'pending_receipt_uploads', 'pending_dealer_receipts'] as $filter) {
                    $table = $this->get(route('lto.index', ['unit_status' => $filter]))->assertOk()
                        ->assertViewHas('unitStatus', '');
                    $tableXpath = $this->xpath($table);
                    $this->assertSame(0, $tableXpath->query('//select[@name="unit_status"]/option[@value="done" or @value="pending_receipt_uploads" or @value="pending_dealer_receipts"]')->length);
                    $canViewRegistrationProgress = $user->isLTOStaff() || $user->isLTOSupervisor() || $user->isLTOAdmin();
                    $this->assertSame($canViewRegistrationProgress ? 2 : 0, $tableXpath->query('//*[@data-vehicle-documents]//a[@data-audit!=""]')->length);
                    $this->assertSame(0, $tableXpath->query('//*[@data-vehicle-documents]//button[contains(@data-document-notice,"The dealer has received")]')->length);
                }
            }
        }
    }

    private function dealer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
    }

    private function record(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'Dealer Customer', 'cs_no' => 'RECEIPT-DASH-'.Str::uuid(),
            'status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now(), 'has_physical_plate' => true,
        ], $overrides));
        if ($record->imported_closed_at) {
            foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
                $record->importedRegistrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
                ]);
            }
        }

        $this->transmitCustomerRecord($record);

        return $record;
    }

    private function document(LtoRecord $record, string $type): void
    {
        $record->dealerReceiptDocuments()->create([
            'document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
        ]);
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
