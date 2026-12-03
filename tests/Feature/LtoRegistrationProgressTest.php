<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LtoRegistrationProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_legacy_list_urls_redirect_to_lto_and_preserve_filters(): void
    {
        $this->get(route('rfp.index'))->assertRedirect(route('lto.index'));
        $this->get(route('rfp.index', ['search' => 'ABC', 'page' => 2, 'status' => 'Paid']))
            ->assertRedirect(route('lto.index', ['search' => 'ABC', 'page' => 2, 'rfp_status' => 'Paid']));
        foreach (['queue', 'requests'] as $tab) {
            $this->get(route('rfp.index', ['tab' => $tab, 'status' => 'Approved']))
                ->assertRedirect(route('lto.index', ['rfp_status' => 'Approved']));
        }
        $this->get(route('rfp.queue', ['search' => 'ABC', 'status' => 'Paid']))
            ->assertRedirect(route('lto.index', ['search' => 'ABC', 'rfp_status' => 'Paid']));
        $this->get(route('rfp.index', ['tab' => 'timeline', 'selected_rfp' => 3]))
            ->assertRedirect(route('rfp.timeline', ['selected_rfp' => 3]));
        $this->assertFalse(view()->exists('rfp.index'));
    }

    public function test_vehicle_upload_progress_advances_from_zero_to_half_to_complete(): void
    {
        Storage::fake('registration_documents');
        config(['registration-documents.disk' => 'registration_documents']);
        $record = $this->record('PROGRESS-UNIT');
        $rfp = $this->registration($record);
        $item = $rfp->items()->sole();

        foreach ([0 => null, 1 => 'official_receipt', 2 => 'certificate_of_registration'] as $count => $type) {
            if ($type) {
                $file = UploadedFile::fake()->createWithContent($type.'.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF");
                $this->post(route('rfp.registration.upload', [$rfp, $item]), [$type => $file])
                    ->assertRedirect()->assertSessionHasNoErrors();
            }
            $response = $this->get(route('lto.index'))->assertOk()->assertViewIs('lto.index');
            $xpath = $this->xpath($response->getContent());
            $bar = $xpath->query('//*[@role="progressbar"]')->item(0);
            $this->assertNotNull($bar);
            $this->assertSame((string) $count, $bar->getAttribute('aria-valuenow'));
            $this->assertSame('2', $bar->getAttribute('aria-valuemax'));
            $this->assertSame('width: '.($count * 50).'%', $bar->firstElementChild->getAttribute('style'));
            $this->assertSame(1, $xpath->query('//a[@href="'.route('rfp.show', $rfp).'#registration-documents"]')->length);
        }
        $this->assertSame('Closed', $rfp->fresh()->status);
        $response->assertDontSee('Uploads complete; awaiting verification');
        $item->update(['registration_correction_requested_at' => now(), 'registration_review_notes' => 'Replace CR']);
        $this->get(route('lto.index'))->assertOk()->assertSee('Corrections requested');
    }

    public function test_vehicle_progress_uses_its_registration_even_when_a_short_payment_is_newer(): void
    {
        $record = $this->record('PROGRESS-SHORT');
        $rfp = $this->registration($record);
        $this->document($rfp->items()->sole(), 'official_receipt');
        $short = $this->registration($record, ['request_type' => 'LTO Fees - Short Payment']);
        $this->document($short->items()->sole(), 'certificate_of_registration');
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk()->getContent());
        $this->assertSame('1', $xpath->evaluate('string(//*[@role="progressbar"]/@aria-valuenow)'));
        $this->assertSame(1, $xpath->query('//a[@href="'.route('rfp.show', $rfp).'#registration-documents"]')->length);
    }

    public function test_imported_registration_progress_uses_the_imported_documents(): void
    {
        $record = $this->record('PROGRESS-IMPORTED', ['imported_closed_at' => now(), 'status' => 'Closed']);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->documentAttributes($type));
        }
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk()->getContent());
        $this->assertSame('2', $xpath->evaluate('string(//*[@role="progressbar"]/@aria-valuenow)'));
        $this->assertSame(2, $xpath->query('//a[@href="'.route('lto.show', $record).'#imported-registration-documents"]')->length);
    }

    public function test_imported_registration_detail_uses_the_rfp_document_section_design(): void
    {
        $record = $this->record('PROGRESS-IMPORTED-DESIGN', [
            'imported_closed_at' => now(),
            'imported_closed_by' => $this->staff->id,
            'status' => 'Closed',
            'has_physical_plate' => true,
        ]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->documentAttributes($type));
        }

        $response = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($response->getContent());

        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents" and contains(@class,"rfp-registration")]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//article[contains(@class,"rfp-registration-vehicle")]')->length);
        $this->assertSame(2, $xpath->query('//*[@id="imported-registration-documents"]//div[contains(@class,"rfp-registration-file") and contains(@class,"has-document")]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//span[normalize-space(.)="Imported as Registered"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//dl[contains(@class,"rfp-registration-identity")]')->length);
        $this->assertSame(2, $xpath->query('//*[@id="imported-registration-documents"]//input[@type="file"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//form[@data-imported-registration-form and @action="'.route('lto.imported-registration.upload', $record).'"]')->length);
        $this->assertSame(2, $xpath->query('//*[@id="imported-registration-documents"]//div[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-files ")]//input[@type="file"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//*[@data-registration-validation-details]')->length);
        $this->assertSame(1, $xpath->query('//script[contains(@src,"js/registration-validation.js")]')->length);
        $this->assertSame(1, $xpath->query('//script[contains(@src,"js/registration-upload-progress.js")]')->length);
        $this->assertSame(1, $xpath->query('//script[contains(@src,"js/imported-registration.js")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@id="imported-registration-upload-progress-modal" and contains(@class,"rfp-upload-progress-modal")]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-upload-progress-files"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//div[contains(@class,"rfp-physical-plate-container")]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"rfp-vehicle-navigator-card")]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"rfp-timeline-guide-card")]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"vehicle-section-title") and normalize-space(.)="Vehicle Information"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="imported-registration-documents"]//*[contains(normalize-space(.),"To upload or replace an OR or CR")]')->length);
        $this->assertSame('1', $xpath->evaluate('string(//*[@id="imported-registration-documents"]//progress/@value)'));
    }

    public function test_non_imported_registration_detail_keeps_the_vehicle_information_card(): void
    {
        $record = $this->record('PROGRESS-NORMAL-DETAIL');
        $this->registration($record, ['status' => PaymentRequest::STATUS_FOR_APPROVAL]);

        $xpath = $this->xpath($this->get(route('lto.show', $record))->assertOk()->getContent());

        $this->assertSame(1, $xpath->query('//*[contains(@class,"vehicle-section-title") and normalize-space(.)="Vehicle Information"]')->length);
    }

    public function test_incomplete_imported_registration_detail_shows_the_rfp_upload_layout(): void
    {
        $record = $this->record('PROGRESS-IMPORTED-INCOMPLETE', [
            'imported_closed_at' => now(),
            'imported_closed_by' => $this->staff->id,
            'status' => 'Closed',
            'has_physical_plate' => false,
        ]);

        $response = $this->get(route('lto.show', $record))->assertOk();
        $xpath = $this->xpath($response->getContent());

        $this->assertSame('0', $xpath->evaluate('string(//*[@id="imported-registration-documents"]//progress/@value)'));
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//span[normalize-space(.)="On Going"]')->length);
        $this->assertSame(2, $xpath->query('//*[@id="imported-registration-documents"]//div[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-file ") and not(contains(@class,"has-document"))]')->length);
        $this->assertSame(2, $xpath->query('//*[@id="imported-registration-documents"]//input[@type="file" and not(@disabled)]')->length);
        $this->assertSame('false', $xpath->evaluate('string(//*[@data-imported-registration-status]/@data-physical-plate-available)'));
        $this->assertSame(1, $xpath->query('//*[@id="imported-registration-documents"]//button[@data-save-imported-documents]')->length);
    }

    public function test_request_filter_keeps_vehicle_progress_and_batch_actions_in_the_current_table(): void
    {
        $first = $this->record('PROGRESS-FIRST');
        $second = $this->record('PROGRESS-SECOND');
        $rfp = $this->registration($first, ['status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $item = $rfp->items()->create(['lto_record_id' => $second->id, 'item_description' => 'Fee', 'amount' => 5000]);
        $this->document($rfp->items()->first(), 'official_receipt');
        $this->document($item, 'official_receipt');
        $this->document($item, 'certificate_of_registration');
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'NCR', 'status' => 'active']);
        $response = $this->actingAs($supervisor)->get(route('lto.index', ['scope' => 'requests']))
            ->assertOk()->assertViewIs('lto.index')->assertDontSee('data-rfp-select', false)
            ->assertDontSee('data-batch-approve', false);
        $xpath = $this->xpath($response->getContent());
        $bars = $xpath->query('//*[@role="progressbar"]');
        $this->assertSame(2, $bars->length);
        $this->assertEqualsCanonicalizing(['1', '2'], array_map(fn ($bar) => $bar->getAttribute('aria-valuenow'), iterator_to_array($bars)));
        foreach ($bars as $bar) {
            $this->assertSame('2', $bar->getAttribute('aria-valuemax'));
        }
        $this->assertSame(1, $xpath->query('//form[@data-processing-filters]/input[@name="scope" and @value="requests"]')->length);
    }

    public function test_vehicle_progress_does_not_include_another_vehicles_documents_or_rejected_requests(): void
    {
        $record = $this->record('PROGRESS-EMPTY');
        $other = $this->record('PROGRESS-OTHER', ['region' => 'CEBU']);
        $rfp = $this->registration($record);
        $otherItem = $rfp->items()->create(['lto_record_id' => $other->id, 'item_description' => 'Fee', 'amount' => 5000]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($otherItem, $type);
        }
        $rejected = $this->registration($record, ['status' => 'Rejected']);
        $this->document($rejected->items()->sole(), 'official_receipt');
        $response = $this->get(route('lto.index'))->assertOk()->assertDontSee($other->cs_no);
        $xpath = $this->xpath($response->getContent());
        $this->assertSame('0', $xpath->evaluate('string(//*[@role="progressbar"]/@aria-valuenow)'));
    }

    public function test_ready_for_or_cr_upload_includes_open_funds_requested_units_only_with_incomplete_uploads(): void
    {
        $expectedIds = [];
        foreach ([PaymentRequest::STATUS_FOR_APPROVAL, 'Approved', 'Paid', 'Released', 'Processing', 'To be verified'] as $status) {
            foreach ([[], ['official_receipt'], ['certificate_of_registration'], array_keys(VehicleRegistrationDocument::TYPES)] as $index => $types) {
                $record = $this->record('READY-'.str_replace(' ', '-', $status).'-'.$index, ['status' => 'Funds Requested']);
                $rfp = $this->registration($record, ['status' => $status]);
                $item = $rfp->items()->sole();
                foreach ($types as $type) {
                    $this->document($item, $type);
                }
                if (count($types) < 2) {
                    $expectedIds[] = $record->id;
                } else {
                    $item->update(['registration_correction_requested_at' => now()]);
                }
            }
        }

        $response = $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload', 'per_page' => 100]))
            ->assertOk()->assertViewHas('totalFilteredUnits', count($expectedIds))
            ->assertViewHas('rows', function ($rows) use ($expectedIds) {
                $this->assertEqualsCanonicalizing($expectedIds, $rows->pluck('record.id')->all());

                return $rows->total() === count($expectedIds)
                    && $rows->every(fn ($row) => $row['record']->rfp_status === 'Funds Requested');
            });
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(count($expectedIds), $xpath->query('//a[@class="registration-progress-label"]')->length);
        $this->assertSame(0, $xpath->query('//*[@role="progressbar" and @aria-valuenow="2"]')->length);
    }

    public function test_ready_for_or_cr_upload_excludes_closed_units_and_fully_documented_imported_registrations(): void
    {
        $record = $this->record('READY-IMPORTED-COMPLETE', [
            'imported_closed_at' => now(), 'status' => 'Closed', 'yana_status' => 'Closed',
        ]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->documentAttributes($type));
        }
        $this->registration($record, ['status' => 'Approved']);
        foreach ([['status' => ' closed '], ['yana_status' => 'Closed'], ['imported_closed_at' => now()]] as $index => $attributes) {
            $record = $this->record('READY-CLOSED-UNIT-'.$index, $attributes);
            $this->registration($record, ['status' => 'Approved']);
        }
        foreach (['Closed', 'Finished'] as $status) {
            $record = $this->record('READY-CLOSED-RFP-'.$status, ['status' => 'Funds Requested']);
            $this->registration($record, ['status' => $status]);
            $this->registration($record, ['status' => 'Approved']);
        }
        $record = $this->record('READY-CLOSED-TIMESTAMP');
        $this->registration($record, ['status' => 'Processing', 'closed_at' => now()]);

        $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload']))
            ->assertOk()->assertViewHas('totalFilteredUnits', 0)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0)
            ->assertDontSee('Imported as Registered');
    }

    public function test_ready_for_or_cr_upload_matches_the_registration_shown_in_the_progress_label(): void
    {
        $complete = $this->record('READY-LATEST-COMPLETE', ['status' => 'Funds Requested']);
        $this->registration($complete);
        $latest = $this->registration($complete);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($latest->items()->sole(), $type);
        }

        $incomplete = $this->record('READY-LATEST-INCOMPLETE', ['status' => 'Funds Requested']);
        $older = $this->registration($incomplete);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($older->items()->sole(), $type);
        }
        $latest = $this->registration($incomplete, ['status' => PaymentRequest::STATUS_FOR_APPROVAL]);
        $this->document($latest->items()->sole(), 'official_receipt');
        foreach (['Rejected', 'Cancelled'] as $status) {
            $inactive = $this->registration($incomplete, ['status' => $status]);
            $this->document($inactive->items()->sole(), 'certificate_of_registration');
            $onlyInactive = $this->record('READY-INACTIVE-'.$status);
            $this->registration($onlyInactive, ['status' => $status]);
        }
        $short = $this->registration($incomplete, ['request_type' => 'LTO Fees - Short Payment', 'status' => 'Paid']);
        $this->document($short->items()->sole(), 'certificate_of_registration');
        $foreign = $this->registration($incomplete, ['from_region' => 'CEBU']);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($foreign->items()->sole(), $type);
        }
        $outsideArea = $this->record('READY-OUTSIDE-AREA', ['region' => 'CEBU']);
        $this->registration($outsideArea, ['from_region' => 'CEBU']);
        $this->record('READY-NO-REQUEST');

        $response = $this->get(route('lto.index', ['unit_status' => 'ready_for_or_cr_upload']))
            ->assertOk()->assertViewHas('totalFilteredUnits', 1)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->sole()['record']->id === $incomplete->id);
        $xpath = $this->xpath($response->getContent());
        $this->assertSame('1', $xpath->evaluate('string(//*[@role="progressbar"]/@aria-valuenow)'));
        $this->assertSame(1, $xpath->query('//a[@class="registration-progress-label" and @href="'.route('rfp.show', $latest).'#registration-documents"]')->length);
    }

    public function test_need_of_or_and_cr_filters_show_only_units_missing_each_document(): void
    {
        $orMissing = $this->record('NEED-OR-MISSING', ['status' => 'Funds Requested']);
        $orMissingRfp = $this->registration($orMissing);
        $this->document($orMissingRfp->items()->sole(), 'certificate_of_registration');

        $crMissing = $this->record('NEED-CR-MISSING', ['status' => 'Funds Requested']);
        $crMissingRfp = $this->registration($crMissing);
        $this->document($crMissingRfp->items()->sole(), 'official_receipt');

        $bothMissing = $this->record('NEED-BOTH-MISSING', ['status' => 'Funds Requested']);
        $this->registration($bothMissing);

        $complete = $this->record('NEED-DOCUMENTS-COMPLETE', ['status' => 'Funds Requested']);
        $completeRfp = $this->registration($complete);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($completeRfp->items()->sole(), $type);
        }

        $correction = $this->record('NEED-CORRECTION', ['status' => 'Funds Requested']);
        $correctionRfp = $this->registration($correction);
        $correctionItem = $correctionRfp->items()->sole();
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
            $this->document($correctionItem, $type);
        }
        $correctionItem->update(['registration_correction_requested_at' => now()]);

        $importedCrMissing = $this->record('NEED-IMPORTED-CR-MISSING', [
            'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id, 'status' => 'Closed',
        ]);
        $importedCrMissing->importedRegistrationDocuments()->create($this->documentAttributes('official_receipt'));

        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('needOrCount', 3)
            ->assertViewHas('needCrCount', 4);

        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'need_of_or', 'per_page' => 100]))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 3
                && $rows->pluck('record.id')->sort()->values()->all() === collect([$orMissing->id, $bothMissing->id, $correction->id])->sort()->values()->all());

        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'need_of_cr', 'per_page' => 100]))
            ->assertOk()->assertViewHas('rows', function ($rows) use ($crMissing, $bothMissing, $correction, $importedCrMissing) {
                $this->assertEqualsCanonicalizing(
                    [$crMissing->id, $bothMissing->id, $correction->id, $importedCrMissing->id],
                    $rows->pluck('record.id')->all()
                );

                return true;
            });
    }

    private function record(string $cs, array $attributes = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'cs_no' => $cs, 'customer' => 'Progress Customer', 'brand' => 'HONDA',
            'region' => 'NCR', 'branch' => 'HONDA MAKATI', 'model' => 'CITY', 'status' => 'Encoded',
        ], $attributes));
    }

    private function registration(LtoRecord $record, array $attributes = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_merge([
            'rfp_number' => 'RFP-'.uniqid(), 'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA', 'from_region' => 'NCR', 'payment_mode' => 'Check',
            'total_amount' => 5000, 'status' => 'Processing', 'requested_by' => $this->staff->id,
        ], $attributes));
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Fee', 'amount' => 5000]);

        return $rfp;
    }

    private function document($item, string $type): void
    {
        $item->registrationDocuments()->create($this->documentAttributes($type));
    }

    private function documentAttributes(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => $type.'.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20, 'uploaded_by' => $this->staff->id];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
