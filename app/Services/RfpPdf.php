<?php

namespace App\Services;

use App\Models\PaymentRequest;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Smalot\PdfParser\Parser;

class RfpPdf
{
    private const PAYLOAD_MARKER = 'GATEWAY_RFP_V1:';

    /** Render the official form and supporting vehicle schedule as a real PDF. */
    public function render(PaymentRequest $rfp): string
    {
        $rfp = $rfp->withoutCarriedRegistrationFees();
        $rfp->loadMissing(['requestedBy', 'items.record']);

        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot(public_path());

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml(view('rfp.pdf', $this->viewData($rfp))->render(), 'UTF-8');
        $pdf->render();

        // Approval state, user IDs and linked vehicle IDs are never portable data.
        $payload = $this->exportPayload($rfp);
        $canvas = $pdf->getCanvas();
        $canvas->add_info('Title', 'Gateway Request for Payment - '.self::displayText($rfp->request_series_code));
        $canvas->add_info('Author', 'Gateway Group');
        $canvas->add_info('Subject', self::PAYLOAD_MARKER.base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)));
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(39, 808, self::displayText($rfp->request_series_code), $font, 7, [0.4, 0.4, 0.4]);
        $canvas->page_text(490, 808, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.4, 0.4, 0.4]);

        $notice = config('registration-documents.footer_notice', 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.');
        $noticeWidth = $pdf->getFontMetrics()->getTextWidth($notice, $font, 6.5);
        $noticeX = max(39.0, (595.28 - $noticeWidth) / 2);
        $canvas->page_text($noticeX, 820, $notice, $font, 6.5, [0.4, 0.4, 0.4]);

        return $pdf->output();
    }

    /** The browser print view uses the identical form and logo assets. */
    public function viewData(PaymentRequest $rfp): array
    {
        $rfp = $rfp->withoutCarriedRegistrationFees();
        $rfp->loadMissing(['requestedBy', 'items.record']);

        return [
            'rfp' => $rfp,
            'logo' => $this->imageData(config('registration-documents.logo', 'images/gateway-logo.png')),
            'headerWordmark' => $this->imageData(config('registration-documents.header_wordmark', 'images/no-bg-gateway-logo-black.png')),
            'watermark' => $this->imageData(config('registration-documents.watermark', 'images/no-bg-gateway-logo-black.png'), true),
            'footerNotice' => config('registration-documents.footer_notice', 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.'),
            'amountWords' => RfpRates::amountInWords((float) $rfp->total_amount),
            'clean' => fn ($value) => self::displayText($value),
        ];
    }

    /** Read an upload into an editable draft; validation and saving happen later. */
    public function parse(string $path): array
    {
        $document = (new Parser)->parseFile($path);

        foreach ($document->getDetails() as $key => $value) {
            if (strtolower((string) $key) !== 'subject') {
                continue;
            }
            $subject = is_array($value) ? implode('', $value) : (string) $value;
            if (! str_starts_with($subject, self::PAYLOAD_MARKER)) {
                continue;
            }
            if (strlen($subject) > 8_000_000) {
                throw new InvalidArgumentException('The PDF contains an oversized request payload.');
            }
            $decoded = base64_decode(substr($subject, strlen(self::PAYLOAD_MARKER)), true);
            $payload = $decoded === false ? null : json_decode($decoded, true, 64);
            if (! is_array($payload)) {
                throw new InvalidArgumentException('The PDF request data is damaged. Export the request again or import a text-based form.');
            }

            return $this->editablePayload($payload);
        }

        $text = trim($document->getText());
        if ($text === '') {
            return [
                'items' => [],
                'import_warning' => 'This PDF is a scanned image and has no selectable text. Its fields could not be read automatically. Review the original PDF and enter the request details and amounts below before saving.',
            ];
        }

        return $this->parseText($text);
    }

    public static function displayText(mixed $value): string
    {
        $text = preg_replace('/\bLTMS\b/i', '', (string) $value);

        return trim(preg_replace('/[\t ]+/', ' ', $text));
    }

    private function imageData(string $path, bool $forWatermark = false): string
    {
        $fullPath = public_path($path);
        if (! file_exists($fullPath)) {
            return '';
        }

        // If the transparent source logo is white and requested as watermark, tint its pixels
        // for white paper while retaining the exact supplied shape and alpha channel.
        if ($forWatermark && str_contains($path, 'no-bg-gateway-logo.png') && ! str_contains($path, 'black')) {
            $image = imagecreatefrompng($fullPath);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefilter($image, IMG_FILTER_BRIGHTNESS, -220);
            ob_start();
            imagepng($image);
            $bytes = ob_get_clean();
            imagedestroy($image);

            return 'data:image/png;base64,'.base64_encode($bytes);
        }

        return 'data:image/png;base64,'.base64_encode(file_get_contents($fullPath));
    }

    private function exportPayload(PaymentRequest $rfp): array
    {
        $hasRequestConvenienceFee = ($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request'
            || (float) ($rfp->convenience_fee ?? 0) > 0;

        return $this->editablePayload([
            'request_type' => $rfp->request_type,
            'from_region' => $rfp->from_region,
            'brand' => $rfp->brand,
            'requested_date' => $rfp->requested_date?->format('Y-m-d'),
            'payment_mode' => $rfp->payment_mode,
            'check_pay_to' => $rfp->check_pay_to,
            ...($hasRequestConvenienceFee ? ['convenience_fee' => $rfp->convenience_fee] : []),
            'purpose' => $rfp->purpose,
            'liaison_officer' => $rfp->liaison_officer,
            'payment_channel' => $rfp->payment_channel,
            'prepared_by' => $rfp->prepared_by ?: $rfp->requestedBy?->name,
            'checked_by' => $rfp->checked_by,
            'requesting_approver' => $rfp->requesting_approver,
            'finance_approver' => $rfp->finance_approver,
            'source_reference' => $rfp->request_series_code,
            'batch_no' => $rfp->batch_no,
            'rate_snapshot' => $rfp->rate_snapshot,
            'items' => $rfp->items->map(function ($item) {
                $snapshot = $item->record
                    ? array_replace($item->unit_snapshot ?? [], $item->record->only(['branch', 'customer', 'cs_no', 'engine_no', 'chassis_no', 'model', 'brand', 'plate_assignment', 'plate_ending_request', 'mv_file_no', 'address']))
                    : $item->unit_snapshot;
                if (is_array($snapshot)) {
                    unset($snapshot['plate_request_type'], $snapshot['plate_request_value']);
                    $plateRequests = app(RegistrationPlateRequest::class);
                    $plateRequest = $plateRequests->forVehicle(app(RegistrationDocumentContext::class)->forItem($item, $item->record));
                    if ($plateRequest !== null && $plateRequests->expected($plateRequest) !== '') {
                        $snapshot['plate_request_type'] = $plateRequest['type'];
                        $snapshot['plate_request_value'] = $plateRequests->expected($plateRequest);
                    } else {
                        // A stale ending copied onto a live snapshot must not become a
                        // fresh legacy request when this PDF is imported standalone.
                        unset($snapshot['plate_ending_request']);
                    }
                }

                return [
                    'account_number' => $item->account_number,
                    'item_description' => $item->item_description,
                    'amount' => $item->amount,
                    'unit_snapshot' => $snapshot,
                ];
            })->all(),
        ]);
    }

    /** Strict allow-list: imported metadata is untrusted input. */
    private function editablePayload(array $payload): array
    {
        $result = [];
        foreach ([
            'request_type', 'from_region', 'brand', 'requested_date', 'payment_mode',
            'check_pay_to', 'convenience_fee', 'purpose', 'liaison_officer', 'payment_channel',
            'prepared_by', 'checked_by', 'requesting_approver', 'finance_approver', 'source_reference', 'batch_no',
        ] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $result[$key] = self::displayText($payload[$key]);
            }
        }
        if (is_array($payload['rate_snapshot'] ?? null)) {
            $result['rate_snapshot'] = [];
            foreach (['area', 'from_department', 'average_sales', 'lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee', 'convenience_fee_mode', 'service_fee', 'total', 'payee', 'liaison', 'payment_channel', 'processing_channel', 'rehistro_charge', 'liaison_officer'] as $key) {
                if (isset($payload['rate_snapshot'][$key]) && is_scalar($payload['rate_snapshot'][$key])) {
                    $result['rate_snapshot'][$key] = is_numeric($payload['rate_snapshot'][$key]) ? $payload['rate_snapshot'][$key] : self::displayText($payload['rate_snapshot'][$key]);
                }
            }
            if (is_array($payload['rate_snapshot']['account_rows'] ?? null)) {
                $result['rate_snapshot']['account_rows'] = [];
                foreach (array_slice($payload['rate_snapshot']['account_rows'], 0, 50) as $row) {
                    if (is_array($row)) {
                        $result['rate_snapshot']['account_rows'][] = [
                            'account_no' => is_scalar($row['account_no'] ?? null) ? self::displayText($row['account_no']) : '',
                            'description' => is_scalar($row['description'] ?? null) ? self::displayText($row['description']) : '',
                            'amount' => is_scalar($row['amount'] ?? null) ? self::displayText($row['amount']) : '',
                        ];
                    }
                }
            }
        }
        $result['items'] = [];
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if (count($items) > 1000) {
            throw new InvalidArgumentException('The PDF contains more than the supported 1,000 request items. Split it into smaller requests.');
        }
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $editableItem = [
                'account_number' => is_scalar($item['account_number'] ?? null) ? self::displayText($item['account_number']) : '',
                'item_description' => is_scalar($item['item_description'] ?? null) ? self::displayText($item['item_description']) : '',
                'amount' => is_scalar($item['amount'] ?? null) ? (string) $item['amount'] : '',
            ];
            if (is_array($item['unit_snapshot'] ?? null)) {
                $editableItem['unit_snapshot'] = [];
                foreach (['branch', 'customer', 'cs_no', 'engine_no', 'chassis_no', 'model', 'brand', 'plate_assignment', 'plate_ending_request', 'plate_request_type', 'plate_request_value', 'mv_file_no', 'address', 'lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee', 'service_fee'] as $key) {
                    if (isset($item['unit_snapshot'][$key]) && is_scalar($item['unit_snapshot'][$key])) {
                        $editableItem['unit_snapshot'][$key] = is_numeric($item['unit_snapshot'][$key]) ? $item['unit_snapshot'][$key] : self::displayText($item['unit_snapshot'][$key]);
                    }
                }
            }
            $result['items'][] = $editableItem;
        }

        return $result;
    }

    private function parseText(string $text): array
    {
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        $data = [
            'items' => [],
            'import_warning' => 'This PDF uses an external layout. Recognized fields are filled below; verify the payee, date, area and every amount before saving. The new request will receive its own series code.',
        ];
        $labels = [
            'check_pay_to' => '(?:CHECK\s+PAY\s+TO|PAYEE)',
            'source_reference' => '(?:REQUEST\s+SERIES\s+CODE|SERIES\s+CODE)',
            'prepared_by' => 'PREPARED\s+BY',
            'checked_by' => 'CHECKED\s+BY',
            'liaison_officer' => 'LIAISON(?:\s+OFFICER)?',
            'payment_channel' => 'PAYMENT\s+CHANNEL',
        ];
        foreach ($labels as $field => $label) {
            if (preg_match('/(?:^|\n)\s*'.$label.'\s*:\s*([^\n]+)/i', $text, $match)) {
                $data[$field] = self::displayText($match[1]);
            }
        }

        if (preg_match('/(?:^|\n)\s*DATE\s*:\s*([^\n]+)/i', $text, $match)) {
            try {
                $data['requested_date'] = Carbon::parse(trim($match[1]))->format('Y-m-d');
            } catch (\Throwable) {
                // Ambiguous dates are left for the editable review form.
            }
        }
        if (preg_match('/(?:^|\n)\s*FROM\s*:\s*LTO\s+([^\n]+?)\s+DEPARTMENT/i', $text, $match)) {
            $data['from_region'] = RfpRates::canonicalArea($match[1]);
        }
        if (! empty($data['source_reference']) && preg_match('/^([A-Z][A-Z0-9]{1,9})\s+(.+?)\s+\d{2}\s+\d{3,}\s+\d{2}$/i', $data['source_reference'], $match)) {
            $brandCode = strtolower($match[1]);
            $data['brand'] = ['hon' => 'Honda', 'mit' => 'Mitsubishi', 'toy' => 'Toyota', 'for' => 'Ford', 'nis' => 'Nissan', 'suz' => 'Suzuki', 'isu' => 'Isuzu', 'hyu' => 'Hyundai', 'kia' => 'Kia', 'maz' => 'Mazda'][$brandCode] ?? ucfirst($brandCode);
            $data['from_region'] ??= RfpRates::canonicalArea($match[2]);
        }
        if (preg_match('/(?:^|\n)\s*(?:RE|PURPOSE(?:\s*\/\s*PARTICULARS)?)\s*:\s*(.*?)(?=\n\s*(?:PAYEE|AMOUNT|PRE-?APPROVAL|PREPARED\s+BY|CHECKED\s+BY|FROM|PAYMENT\s+MODE)\b|$)/is', $text, $match)) {
            $data['purpose'] = self::displayText(trim($match[1]));
        }
        $data['request_type'] = preg_match('/short\s+payment/i', $text) ? 'LTO Fees - Short Payment' : 'LTO Registration Fees';
        $data['payment_mode'] = preg_match('/(?:PAYMENT\s+MODE\s*:\s*PETTY\s+CASH|\[\s*X\s*\]\s*PETTY\s+CASH)/i', $text) ? 'Petty Cash' : 'Check';

        // Carry a printed total as an editable line when the account table is blank.
        if (preg_match_all('/(?:TOTAL(?:\s+AMOUNT(?:\s+REQUESTED)?)?|AMOUNT\s*(?:IN\s+FIGURES|IN\s+NUMBERS|\(PHP\))?)\s*[:\s]+(?:PHP|P|₱)?\s*([\d,]+\.\d{2})\b/i', $text, $matches) && $matches[1] !== []) {
            $amount = str_replace(',', '', end($matches[1]));
            $data['items'][] = ['account_number' => '', 'item_description' => Str::limit($data['purpose'] ?? 'Imported payment request - verify particulars', 500, ''), 'amount' => $amount];
        }

        return $data;
    }
}
