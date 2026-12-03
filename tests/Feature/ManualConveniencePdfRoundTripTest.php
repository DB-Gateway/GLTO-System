<?php

namespace Tests\Feature;

use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualConveniencePdfRoundTripTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('manualFees')]
    public function test_export_preview_and_import_preserve_the_fee_and_add_it_once(string $type, string $fee, bool $marker): void
    {
        $this->actingAs($this->staff());
        $source = $this->source($type, $fee, $marker);
        $preview = $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('request.pdf', app(RfpPdf::class)->render($source)),
        ])->assertOk();
        $draft = $preview->viewData('draft');

        $this->assertSame($fee, $draft['convenience_fee']);
        $this->assertSame($marker ? 'request' : null, $draft['rate_snapshot']['convenience_fee_mode'] ?? null);
        $xpath = $this->xpath($preview->getContent());
        $field = $xpath->query('//input[@name="convenience_fee"]')->item(0);
        $this->assertNotNull($field);
        $this->assertSame($fee, $field->getAttribute('value'));
        $this->assertFalse($field->hasAttribute('disabled'));
        $this->assertSame(0, $xpath->query('//*[@id="importConvenienceFeeField" and @hidden]')->length);

        $this->post(route('rfp.import.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();
        $imported = PaymentRequest::latest('id')->first();
        $this->assertNotSame($source->id, $imported->id);
        $this->assertSame($fee, $imported->convenience_fee);
        $this->assertSame($source->total_amount, $imported->total_amount);
        $this->assertSame('1000.00', $imported->items()->sole()->amount);
        $this->assertSame('request', $imported->rate_snapshot['convenience_fee_mode']);
    }

    public static function manualFees(): array
    {
        return [
            'registration' => ['LTO Registration Fees', '123.45', true],
            'short payment' => ['LTO Fees - Short Payment', '123.45', true],
            'manual zero' => ['LTO Registration Fees', '0.00', true],
            'positive fee without marker' => ['LTO Registration Fees', '75.00', false],
        ];
    }

    public function test_legacy_preset_export_has_no_request_fee_and_reimport_keeps_its_total(): void
    {
        $this->actingAs($this->staff());
        $source = $this->source('LTO Registration Fees', '0.00', false);
        $source->update(['rate_snapshot' => ['convenience_fee' => 75], 'total_amount' => 1075]);
        $source->items()->sole()->update(['amount' => 1075]);
        $draft = $this->parseExport($source->fresh());

        $this->assertArrayNotHasKey('convenience_fee', $draft);
        $this->assertArrayNotHasKey('convenience_fee_mode', $draft['rate_snapshot']);
        $this->assertSame(75, $draft['rate_snapshot']['convenience_fee']);
        $this->post(route('rfp.import.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();
        $imported = PaymentRequest::latest('id')->first();
        $this->assertSame('1075.00', $imported->total_amount);
        $this->assertSame('0.00', $imported->convenience_fee);
        $this->assertArrayNotHasKey('convenience_fee_mode', $imported->rate_snapshot);
    }

    public function test_import_fee_is_hidden_disabled_and_excluded_for_other_payees(): void
    {
        $this->actingAs($this->staff());
        $source = $this->source('LTO Registration Fees', '123.45', true);
        $source->update(['check_pay_to' => RfpRates::forArea('NCR')['payee']]);
        $preview = $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('request.pdf', app(RfpPdf::class)->render($source)),
        ])->assertOk();
        $xpath = $this->xpath($preview->getContent());
        $this->assertSame(1, $xpath->query('//input[@name="convenience_fee" and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="importConvenienceFeeField" and @hidden]')->length);
        $this->post(route('rfp.import.store'), $preview->viewData('draft'))->assertSessionHasNoErrors()->assertRedirect();
        $imported = PaymentRequest::latest('id')->first();
        $this->assertSame('0.00', $imported->convenience_fee);
        $this->assertSame('1000.00', $imported->total_amount);
    }

    private function source(string $type, string $fee, bool $marker): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'ROUNDTRIP-'.Str::uuid(), 'request_type' => $type, 'brand' => 'HONDA',
            'from_region' => 'NCR', 'requested_date' => '2026-10-21', 'payment_mode' => 'Check',
            'request_series_code' => 'Hon NCR 10 001 26', 'check_pay_to' => 'REHISTRO PH',
            'requested_by' => auth()->id(), 'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'convenience_fee' => $fee, 'total_amount' => 1000 + (float) $fee,
            'rate_snapshot' => $marker ? ['convenience_fee_mode' => 'request'] : [],
        ]);
        $rfp->items()->create(['account_number' => 'LTO-01', 'item_description' => 'Registration fees', 'amount' => 1000]);

        return $rfp;
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
    }

    private function parseExport(PaymentRequest $rfp): array
    {
        $path = tempnam(sys_get_temp_dir(), 'fee-roundtrip-');
        try {
            file_put_contents($path, app(RfpPdf::class)->render($rfp));

            return app(RfpPdf::class)->parse($path);
        } finally {
            unlink($path);
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }
}
