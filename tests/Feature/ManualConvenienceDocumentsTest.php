<?php

namespace Tests\Feature;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Services\RfpPdf;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ManualConvenienceDocumentsTest extends TestCase
{
    #[DataProvider('requestTypesAndFees')]
    public function test_print_voucher_and_schedule_show_total_on_page_1_and_per_vehicle_convenience_on_registration(string $type, float $fee): void
    {
        $rfp = $this->paymentRequest($type, $fee);
        $xpath = $this->xpath(view('rfp.print', ['rfp' => $rfp])->render());

        $account = '//table[contains(@class,"account-table")]';
        $this->assertSame(['Total', 'P '.number_format((float) $rfp->total_amount, 2)],
            $this->texts($xpath, $account.'/tfoot/tr/td[position() > 1]'));

        if ($type === 'LTO Fees - Short Payment') {
            $this->assertSame(['Subtotal', '1,000.00', 'Convenience Fee', number_format($fee, 2), 'Request Total', number_format(1000 + $fee, 2)],
                $this->texts($xpath, '//table[contains(@class,"vehicle-table")]/tfoot/tr/td'));
        } else {
            $this->assertSame(['LTO', 'SERVICE FEE', 'CONVENIENCE', 'TOTAL'],
                array_slice($this->texts($xpath, '//table[contains(@class,"vehicle-table")]/thead/tr/th'), 7));
            $this->assertSame(['800.00', '200.00', number_format($fee, 2), number_format(1000 + $fee, 2)],
                $this->texts($xpath, '//table[contains(@class,"vehicle-table")]/tbody/tr[1]/td[position() >= 8]'));
            $this->assertSame(['800.00', '200.00', number_format($fee, 2), number_format(1000 + $fee, 2)],
                $this->texts($xpath, '//table[contains(@class,"vehicle-table")]/tfoot/tr[1]/td[position() > 1]'));
            $this->assertSame(0, $xpath->query('//table[contains(@class,"vehicle-table")]/tfoot/tr[starts-with(@class,"request-")]')->length);
            $this->assertSame(0, $xpath->query('//table[contains(@class,"schedule-summary")]')->length);
        }
    }

    public static function requestTypesAndFees(): array
    {
        return [
            'registration' => ['LTO Registration Fees', 123.45],
            'zero registration' => ['LTO Registration Fees', 0.0],
            'short payment' => ['LTO Fees - Short Payment', 123.45],
            'zero short payment' => ['LTO Fees - Short Payment', 0.0],
        ];
    }

    public function test_registration_per_vehicle_convenience_column_spans_schedule_pages_without_footer_summary(): void
    {
        $rfp = $this->paymentRequest('LTO Registration Fees', 123.45, 23);
        $xpath = $this->xpath(view('rfp.print', ['rfp' => $rfp])->render());
        $schedules = $xpath->query('//table[contains(@class,"vehicle-table")]');

        $this->assertCount(2, $schedules);
        $this->assertSame(0, $xpath->query('//table[contains(@class,"vehicle-table")]/tfoot/tr[@class="request-convenience-row"]')->length);
        $this->assertSame(0, $xpath->query('//table[contains(@class,"schedule-summary")]')->length);
        $this->assertSame([number_format(22 * 1123.45, 2), number_format(1123.45, 2)],
            $this->texts($xpath, '//table[contains(@class,"vehicle-table")]/tfoot/tr[1]/td[last()]'));

        $pages = (new Parser)->parseContent(app(RfpPdf::class)->render($rfp))->getPages();
        $this->assertCount(3, $pages);
        $this->assertStringContainsString('CONVENIENCE', $pages[1]->getText());
        $this->assertStringContainsString('CONVENIENCE', $pages[2]->getText());
        $this->assertStringContainsString('HON NCR 10 001 26', $pages[0]->getText());
        $this->assertStringContainsString('HON NCR 10 001 26', $pages[1]->getText());
    }

    public function test_exported_pdf_keeps_the_per_vehicle_fee_and_series_code_on_form_and_schedule(): void
    {
        $rfp = $this->paymentRequest('LTO Registration Fees', 123.45);
        $pages = (new Parser)->parseContent(app(RfpPdf::class)->render($rfp))->getPages();

        $this->assertCount(2, $pages);
        $this->assertStringContainsString('1,123.45', $pages[0]->getText());
        $this->assertStringContainsString('HON NCR 10 001 26', $pages[0]->getText());
        $this->assertStringNotContainsString('Subtotal', $pages[0]->getText());
        $this->assertStringContainsString('CONVENIENCE', $pages[1]->getText());
        $this->assertStringContainsString('123.45', $pages[1]->getText());
        $this->assertStringContainsString('1,123.45', $pages[1]->getText());
        $this->assertStringContainsString('HON NCR 10 001 26', $pages[1]->getText());
    }

    private function paymentRequest(string $type, float $fee, int $units = 1): PaymentRequest
    {
        $isRegistration = $type === 'LTO Registration Fees';
        $unitAmount = $isRegistration ? 1000 + $fee : 1000;
        $rfp = (new PaymentRequest)->forceFill([
            'request_type' => $type, 'requested_date' => '2026-10-21', 'brand' => 'HONDA',
            'from_region' => 'NCR', 'request_series_code' => 'HON NCR 10 001 26',
            'check_pay_to' => 'REHISTRO PH', 'liaison_officer' => 'Rehistro PH',
            'total_amount' => $isRegistration ? $units * $unitAmount : $units * 1000 + $fee,
            'convenience_fee' => $isRegistration ? 0 : $fee,
            'rate_snapshot' => [
                'convenience_fee_mode' => $isRegistration ? 'vehicle' : 'request',
                'processing_channel' => 'Rehistro PH',
                'service_fee' => 200,
                'convenience_fee' => $fee,
            ],
        ]);
        $rfp->setRelation('requestedBy', null);
        $rfp->setRelation('items', new Collection(array_map(fn ($number) => (new PaymentRequestItem([
            'amount' => $unitAmount, 'account_number' => 'LTO-01', 'item_description' => 'Registration fees',
            'short_type' => 'Fees & Penalties',
            'unit_snapshot' => [
                'branch' => 'HONDA MAKATI', 'customer' => 'Customer '.$number, 'model' => 'CITY',
                'cs_no' => 'FEE-'.$number, 'lto_fee' => 800, 'pnp_fee' => 0, 'misc_fee' => 0,
                'service_fee' => 200, 'convenience_fee' => $isRegistration ? $fee : 0,
            ],
        ]))->setRelation('record', null), range(1, $units))));

        return $rfp;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function texts(DOMXPath $xpath, string $query): array
    {
        return array_map(fn ($node) => trim($node->textContent), iterator_to_array($xpath->query($query)));
    }
}
