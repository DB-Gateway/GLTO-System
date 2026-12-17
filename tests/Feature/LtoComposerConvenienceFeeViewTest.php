<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\ScopedFeeRate;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoComposerConvenienceFeeViewTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('payeeStates')]
    public function test_composer_restores_the_fee_and_its_payee_dependent_field_state(string $payee, bool $applies, bool $required): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $unit = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'FEE CUSTOMER', 'cs_no' => 'COMPOSER-FEE', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $response = $this->actingAs($staff)->withSession(['_old_input' => [
            'check_pay_to' => $payee, 'convenience_fee' => '1234.50',
        ]])->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk();

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $input = $xpath->query('//input[@name="convenience_fee"]')->item(0);
        $this->assertNotNull($input);
        $this->assertSame('text', $input->getAttribute('type'));
        $this->assertSame('decimal', $input->getAttribute('inputmode'));
        $this->assertSame('1234.50', $input->getAttribute('value'));
        $this->assertTrue($input->hasAttribute('data-composer-shared-field'));
        $this->assertSame($required, $input->hasAttribute('required'));
        $this->assertSame(! $applies, $input->hasAttribute('disabled'));
        $this->assertSame(! $applies, $input->parentNode->hasAttribute('hidden'));
        $this->assertSame('Convenience Fee (₱ per vehicle, set for all) *', trim($xpath->evaluate('string(//label[@for="composerConvenienceFee"])')));
        $this->assertSame('RFP Registration', trim($xpath->evaluate('string(//div[contains(@class,"unified-composer-review-heading")]//h2)')));
        $this->assertStringNotContainsString('Inspect the selected vehicles and request details before previewing.', $response->getContent());
        $this->assertSame($applies ? strtoupper(trim($payee)) : '', $xpath->evaluate('string(//select[@name="check_pay_to"]/option[@selected]/@value)'));
        $this->assertSame(0, $xpath->query('//input[@id="composerServiceFee" or @name="service_fee"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-composer-service-fee]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="composerSeriesHint" or @id="composerDateHint"]')->length);
        $this->assertStringNotContainsString('Editable. Format:', $response->getContent());
    }

    public static function payeeStates(): array
    {
        return [
            'Rehistro PH' => ['REHISTRO PH', true, true],
            'case insensitive Rehistro PH' => ['  Rehistro PH  ', true, true],
            'Gateway liaison' => ['AUGUSTO CEASAR CRUZ', true, false],
            'unavailable payee' => ['Others', false, false],
        ];
    }

    public function test_liaison_editor_prefills_the_convenience_fee_shown_in_the_fees_schedule(): void
    {
        AreaFeeRate::where('area', 'NCR')->update(['lto_convenience_fee' => 19.25]);
        ScopedFeeRate::updateOrCreate(['area' => 'NCR', 'brand' => 'HONDA', 'branch' => ''], [
            'pnp_fee' => 100, 'misc_fee' => 50, 'lto_convenience_fee' => 54.25,
        ]);
        ModelFeeReference::updateOrCreate(['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'CITY'], [
            'lto_fee' => 5817, 'use_model_fees' => false,
        ]);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $unit = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'FEE CUSTOMER', 'cs_no' => 'LIAISON-PRESET', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $fees = $this->actingAs($admin)->get(route('fees.index', [
            'brand' => 'HONDA', 'region' => 'NCR', 'search' => 'CITY',
        ]))->assertOk();
        $feesDocument = new DOMDocument;
        @$feesDocument->loadHTML($fees->getContent());
        $preset = (new DOMXPath($feesDocument))->evaluate('string(//tr[@data-fee-model="CITY"]/@data-row-lto-conv)');
        $this->assertSame('54.25', $preset);

        $composer = $this->actingAs($staff)->withSession(['_old_input' => ['check_pay_to' => 'AUGUSTO CEASAR CRUZ']])
            ->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk();
        $composer->assertSee('data-liaison-convenience-fee="54.25"', false);
        $composerDocument = new DOMDocument;
        @$composerDocument->loadHTML($composer->getContent());
        $xpath = new DOMXPath($composerDocument);
        $this->assertSame($preset, $xpath->evaluate('string(//input[@id="composerConvenienceFee" and not(@disabled)]/@value)'));
    }

    public function test_plate_requests_restore_values_in_the_shared_reorderable_table_with_separate_totals(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $unit = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'PLATE CUSTOMER', 'cs_no' => 'INLINE-PLATE', 'status' => 'Encoded',
            'yana_status' => 'For Request', 'created_by' => $staff->id,
        ]);
        $response = $this->actingAs($staff)->withSession(['_old_input' => ['short_payments' => [[
            'lto_record_id' => $unit->id, 'item_name' => 'Regular Plate Request', 'plate_number' => '8', 'amount' => '250.50',
        ]]]])->get(route('lto.index', ['compose_record' => $unit->id, 'compose_type' => 'registration']))->assertOk();
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $table = $xpath->query('//table[@id="unifiedProcessingTable"]//section[@data-composer-inline-fees]//table[@data-table-key="lto-composer-plate-requests"]')->item(0);
        $this->assertNotNull($table);
        $this->assertTrue($table->hasAttribute('data-resizable-columns'));
        $this->assertSame('true', $table->getAttribute('data-table-fill-width'));
        $this->assertFalse($table->hasAttribute('data-table-reorder'));
        $this->assertSame('auto', $table->getAttribute('data-table-row-height'));
        $this->assertSame(0, $xpath->query('./tfoot', $table)->length);
        $this->assertSame(3, $xpath->query('//section[@data-composer-inline-fees]/*[@class="unified-composer-fee-totals"]/*')->length);
        $this->assertSame(['vehicle-customer', 'plate-request-type', 'plate-details', 'amount', 'actions'], array_map(
            fn ($cell) => $cell->getAttribute('data-column-key'), iterator_to_array($xpath->query('./thead/tr/th', $table))
        ));
        $this->assertSame(['vehicle-customer', 'plate-request-type', 'plate-details', 'amount', 'actions'], array_map(
            fn ($cell) => $cell->getAttribute('data-lto-column-key'), iterator_to_array($xpath->query('./tbody/tr/td', $table))
        ));
        $this->assertSame('plate-request:0', $xpath->evaluate('string(./tbody/tr/@data-table-row-key)', $table));
        $this->assertSame('250.50', $xpath->evaluate('string(.//input[@data-composer-short-amount]/@value)', $table));
        $this->assertSame('8', $xpath->evaluate('string(.//input[@data-composer-plate-number]/@value)', $table));
    }
}
