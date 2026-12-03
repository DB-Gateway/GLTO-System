<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LtoPhysicalPlateTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_statuses_use_the_latest_active_request_and_the_matching_vehicle(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $vehicle = $this->record($staff, 'ACTIVE-REGISTRATION', false);
        $sibling = $this->record($staff, 'OTHER-REGISTRATION', true);

        foreach (['Processing', 'Processing', 'Cancelled'] as $index => $status) {
            $request = PaymentRequest::create([
                'rfp_number' => 'REGISTRATION-STATUS-'.$index, 'request_type' => 'LTO Registration Fees',
                'status' => $status, 'brand' => 'HONDA', 'from_region' => 'NCR', 'requested_by' => $staff->id,
            ]);
            $item = $request->items()->create(['lto_record_id' => $vehicle->id, 'amount' => 100, 'has_physical_plate' => true]);
            $document = [
                'document_type' => 'official_receipt', 'disk' => 'registration_documents', 'path' => 'or.pdf',
                'original_name' => 'or.pdf', 'mime_type' => 'application/pdf', 'size' => 20, 'uploaded_by' => $staff->id,
            ];
            if ($index === 1) {
                $activeItem = $item;
                $crCopy = $item->registrationDocuments()->create(array_replace($document, ['document_type' => 'certificate_of_registration']));
                $request->items()->create(['lto_record_id' => $sibling->id, 'amount' => 100])->registrationDocuments()->create($document);
            } else {
                $item->registrationDocuments()->create($document);
            }
        }

        $row = '//*[@id="lto-vehicle-row-'.$vehicle->id.'"]';
        $documents = $row.'/td[@data-vehicle-documents]';
        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.index'))->assertOk());
        $this->assertSame('OR CR Copy CR Original Physical Plate', $xpath->evaluate('normalize-space('.$documents.')'));
        $this->assertSame(1, $xpath->query($documents.'//button[@data-document-available="false" and @disabled and not(@data-document-notice) and normalize-space(.)="OR"]')->length);
        $copyLink = $xpath->query($documents.'//a[@data-document-available="true" and normalize-space(.)="CR Copy"]')->item(0);
        $this->assertSame('Uploaded.', $copyLink->getAttribute('data-audit'));
        $this->assertSame(route('rfp.registration.preview', [$activeItem->payment_request_id, $activeItem, $crCopy]), $copyLink->getAttribute('href'));

        $or = $activeItem->registrationDocuments()->create($document);
        $vehicle->update(['has_physical_plate' => true]);
        $xpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $this->assertSame(3, $xpath->query($documents.'//*[@data-document-available="true"]')->length);
        $orLink = $xpath->query($documents.'//a[normalize-space(.)="OR"]')->item(0);
        $this->assertSame('Confirmed.', $orLink->getAttribute('data-audit'));
        $this->assertSame(route('rfp.registration.preview', [$activeItem->payment_request_id, $activeItem, $or]), $orLink->getAttribute('href'));
    }

    public function test_table_shows_the_documents_column_beside_cs_no_and_keeps_plate_number_separate(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $withPlate = $this->record($staff, 'WITH-PLATE', true);
        $withoutPlate = $this->record($staff, 'NO-PLATE', false);
        $withPlate->update(['status' => 'Closed']);
        $withoutPlate->update(['status' => 'Closed']);

        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.index'))->assertOk());
        $row = '//tr[@data-record-id="'.$withPlate->id.'"]';
        $this->assertSame('MV FILE / FILE NO', trim($xpath->evaluate('string(//th[@data-sort-field="mv_file_no"]/a/span[1])')));
        $this->assertSame('PLATE NUMBER', trim($xpath->evaluate('string(//th[@data-sort-field="plate_assignment"]/a/span[1])')));
        $this->assertSame('ADDRESS', trim($xpath->evaluate('string(//th[@data-sort-field="address"]/a/span[1])')));
        $this->assertSame('MV-WITH-PLATE', trim($xpath->evaluate('string('.$row.'/td[@data-vehicle-field="mv_file_no"])')));
        $this->assertSame('123 MAKATI AVENUE', trim($xpath->evaluate('string('.$row.'/td[@data-vehicle-field="address"])')));
        $plateCell = $xpath->query($row.'/td[@data-vehicle-field="plate_assignment"]')->item(0);
        $this->assertSame('ABC123', trim($plateCell->textContent));
        $this->assertSame(1, $xpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and @data-export-ignore]')->length);
        $this->assertSame(1, $xpath->query($row.'/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents]//button[@data-physical-plate-edit]')->length);
        $this->assertSame(1, $xpath->query('//tr[@data-record-id="'.$withoutPlate->id.'"]/td[@data-vehicle-documents]//button[@data-physical-plate-edit and @data-document-available="false"]')->length);
        $this->assertSame('Physical Plate for vehicle WITH-PLATE (available)', $xpath->evaluate('string('.$row.'//button[@data-physical-plate-edit]/@aria-label)'));
        $this->assertSame(route('lto.physical-plate.update', $withPlate), $xpath->evaluate('string('.$row.'//button[@data-physical-plate-edit]/@data-update-url)'));
        $this->assertSame('true', $xpath->evaluate('string('.$row.'//button[@data-physical-plate-edit]/@data-document-available)'));
        $this->assertSame(1, $xpath->query('//th[@data-sort-field="branch"]/following-sibling::th[1][@data-sort-field="plate_assignment"]')->length);
        $this->assertSame(1, $xpath->query($row.'/td[@data-vehicle-field="branch"]/following-sibling::td[1][@data-vehicle-field="plate_assignment"]')->length);
    }

    public function test_edit_page_places_padded_physical_plate_confirm_and_undo_card_below_brand_and_model(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'EDIT-PHYSICAL-PLATE', true);
        $record->update(['status' => 'Closed']);
        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.edit', $record))->assertOk());

        $card = '//div[contains(concat(" ", normalize-space(@class), " "), " vehicle-form-layout ")]'
            .'/div[1]/div[contains(concat(" ", normalize-space(@class), " "), " vehicle-brand-container ")]'
            .'/following-sibling::dl[contains(concat(" ", normalize-space(@class), " "), " vehicle-details-grid ")]'
            .'/div[@id="physical-plate-field" and contains(concat(" ", normalize-space(@class), " "), " vehicle-detail-card ") and @style="padding: 18px;"]';
        $this->assertSame(1, $xpath->query($card)->length);
        $this->assertSame(1, $xpath->query($card.'/dt[normalize-space(.)="Physical Plate"]')->length);
        $this->assertSame(1, $xpath->query($card.'//button[@data-confirm-physical-plate]')->length);
        $this->assertSame(1, $xpath->query($card.'//button[@data-undo-physical-plate]')->length);
        $this->assertSame(1, $xpath->query($card.'//*[@data-update-url and @data-saved-physical-plate]')->length);
        $this->assertSame(0, $xpath->query($card.'//input[@data-physical-plate-checkbox]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="physical-plate-heading"]')->length);
    }

    public function test_indicator_buttons_allow_only_authorized_roles_to_save_changes(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'ROLE-PLATE', true);
        $record->update(['status' => 'Closed', 'has_original_cr' => true]);
        foreach ([User::ROLE_LTO_SUPERVISOR => true, User::ROLE_DEALERS => false, User::ROLE_CNC => false] as $role => $editable) {
            $xpath = $this->xpath($this->actingAs($this->user($role))->get(route('lto.index'))->assertOk());
            $documents = '//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-documents]';
            $this->assertSame(2, $xpath->query($documents.'//button[@data-document-available="false" and @disabled and not(@data-document-notice)]')->length);
            foreach (['CR Original', 'Physical Plate'] as $label) {
                $button = $xpath->query($documents.'//button[@data-document-available="true" and normalize-space(.)="'.$label.'"]')->item(0);
                $this->assertNotNull($button);
                $this->assertSame(1, $xpath->query('.//input[@type="checkbox" and @checked]', $button)->length);
                $this->assertSame($editable, $button->hasAttribute('data-update-url'));
                $this->assertSame(!$editable, $button->hasAttribute('data-document-notice'));
            }
        }
    }

    public function test_registration_identity_fields_are_searchable_in_the_lto_table(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'SEARCH-PLATE', false);
        $other = $this->record($staff, 'OTHER-PLATE', false);
        $other->update(['plate_assignment' => 'XYZ999', 'address' => '999 CEBU ROAD']);

        foreach (['MV-SEARCH-PLATE', 'ABC123', '123 MAKATI AVENUE'] as $term) {
            $this->actingAs($staff)->get(route('lto.index', ['search' => $term]))->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()['record']->is($record));
        }
    }

    public function test_staff_and_supervisors_can_save_confirmed_plate_availability_in_both_directions(): void
    {
        foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR] as $role) {
            $actor = $this->user($role);
            $record = $this->record($actor, $role.'-SAVE', false);
            foreach ([true, false] as $hasPlate) {
                $this->actingAs($actor)->patchJson(route('lto.physical-plate.update', $record), [
                    'has_physical_plate' => $hasPlate, 'physical_plate_confirmed' => true,
                    'plate_assignment' => 'DO NOT CHANGE', 'status' => 'Closed',
                ])->assertOk()->assertJsonPath('has_physical_plate', $hasPlate)->assertJsonStructure(['display_status', 'request_statuses']);
                $saved = $record->fresh();
                $this->assertSame($hasPlate, $saved->has_physical_plate);
                $this->assertSame($actor->id, $saved->updated_by);
                $this->assertSame('ABC123', $saved->plate_assignment);
                $this->assertSame('Encoded', $saved->status);
            }
        }
    }

    public function test_table_updates_require_a_valid_boolean_and_explicit_confirmation(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'VALIDATE-PLATE', false);
        foreach ([
            [['has_physical_plate' => true], 'physical_plate_confirmed'],
            [['has_physical_plate' => true, 'physical_plate_confirmed' => false], 'physical_plate_confirmed'],
            [['has_physical_plate' => 'yes', 'physical_plate_confirmed' => true], 'has_physical_plate'],
            [['physical_plate_confirmed' => true], 'has_physical_plate'],
        ] as [$payload, $field]) {
            $this->actingAs($staff)->patchJson(route('lto.physical-plate.update', $record), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertFalse($record->fresh()->has_physical_plate);
        }
    }

    public function test_table_updates_enforce_role_and_record_visibility(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'ACCESS-PLATE', false);
        $payload = ['has_physical_plate' => true, 'physical_plate_confirmed' => true];
        foreach ([User::ROLE_IT_ADMIN, User::ROLE_LTO_ADMIN, User::ROLE_DEALERS, User::ROLE_GM] as $role) {
            $this->actingAs($this->user($role))->patchJson(route('lto.physical-plate.update', $record), $payload)
                ->assertForbidden();
        }
        $this->actingAs($this->user(User::ROLE_LTO_STAFF))
            ->patchJson(route('lto.physical-plate.update', $record), $payload)->assertNotFound();
        $inactive = $this->user(User::ROLE_LTO_SUPERVISOR);
        $inactive->update(['status' => 'inactive']);
        $this->actingAs($inactive)->patchJson(route('lto.physical-plate.update', $record), $payload)->assertUnauthorized();
        $record->update(['region' => 'SOUTH LUZON']);
        $this->actingAs($this->user(User::ROLE_LTO_SUPERVISOR))
            ->patchJson(route('lto.physical-plate.update', $record), $payload)->assertNotFound();
        $this->assertFalse($record->fresh()->has_physical_plate);
    }

    public function test_plate_visibility_requires_closed_or_short_payment_status_without_documents(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $records = collect([
            ['Encoded', false], ['Under Registration', false], ['Closed', true], ['For Short Payment', true],
        ])->map(function ($case, $index) use ($staff) {
            $record = $this->record($staff, 'VISIBILITY-'.$index, true);
            $record->update(['status' => $case[0]]);

            return [$record, $case[1]];
        });
        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.index', ['units_per_page' => 100]))->assertOk());
        foreach ($records as [$record, $visible]) {
            $row = '//tr[@data-record-id="'.$record->id.'"]';
            $this->assertSame(1, $xpath->query($row)->length);
            $this->assertSame($visible ? 1 : 0, $xpath->query($row.'//button[@data-physical-plate-edit]')->length, $record->status);
            $edit = $this->get(route('lto.edit', $record))->assertOk();
            $show = $this->get(route('lto.show', $record))->assertOk();
            if ($visible) {
                $edit->assertSee('id="physical-plate-field"', false);
                $show->assertSee('data-saved-physical-plate', false);
            } else {
                $edit->assertDontSee('id="physical-plate-field"', false)->assertDontSee('name="has_physical_plate"', false);
                $show->assertDontSee('data-saved-physical-plate', false);
            }
        }
    }

    public function test_vehicle_details_show_original_cr_copy_with_physical_plate(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $record = $this->record($staff, 'ORIGINAL-CR-VISIBILITY', false);

        $this->actingAs($staff)->get(route('lto.show', $record))->assertOk()
            ->assertDontSee('data-saved-physical-plate', false)
            ->assertDontSee('data-saved-original-cr', false);

        $record->update(['status' => 'Registered']);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-saved-physical-plate', false)
            ->assertSee('data-saved-original-cr', false);
    }

    public function test_either_imported_or_rfp_document_makes_the_field_visible_without_confirming_a_pair(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'PLATE-VISIBILITY', 'request_type' => 'LTO Registration Fees',
            'requested_by' => $staff->id, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Processing', 'total_amount' => 1000,
        ]);
        $visible = [];
        foreach (['imported', 'rfp'] as $source) {
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $record = $this->record($staff, $source.'-'.$type, false);
                $attributes = ['document_type' => $type, 'disk' => 'registration_documents',
                    'path' => $source.'-'.$type.'.pdf', 'original_name' => $source.'-'.$type.'.pdf',
                    'mime_type' => 'application/pdf', 'size' => 20, 'uploaded_by' => $staff->id];
                if ($source === 'imported') {
                    $record->importedRegistrationDocuments()->create($attributes);
                } else {
                    $item = $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Fee', 'amount' => 500]);
                    $item->registrationDocuments()->create($attributes);
                }
                $visible[] = $record;
                $this->actingAs($staff)->get(route('lto.edit', $record))->assertOk()->assertSee('id="physical-plate-field"', false);
            }
        }
        $withoutDocuments = $this->record($staff, 'SIBLING-WITHOUT-DOCUMENTS', true);
        $rfp->items()->create(['lto_record_id' => $withoutDocuments->id, 'item_description' => 'Fee', 'amount' => 500]);
        $xpath = $this->xpath($this->get(route('lto.index', ['units_per_page' => 100]))->assertOk());
        foreach ($visible as $record) {
            $this->assertSame(1, $xpath->query('//tr[@data-record-id="'.$record->id.'"]//button[@data-physical-plate-edit]')->length);
        }
        $this->assertSame(0, $xpath->query('//tr[@data-record-id="'.$withoutDocuments->id.'"]//button[@data-physical-plate-edit]')->length);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'region' => $role === User::ROLE_CNC ? User::CNC_LUZON : 'NCR',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
        ]);
    }

    private function record(User $staff, string $csNo, bool $hasPlate): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'PLATE CUSTOMER', 'cs_no' => $csNo, 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id, 'mv_file_no' => 'MV-'.$csNo, 'plate_assignment' => 'ABC123',
            'address' => '123 MAKATI AVENUE', 'has_physical_plate' => $hasPlate,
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
