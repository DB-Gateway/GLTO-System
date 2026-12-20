<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $receiptNumber }} - Gateway Registration Receipt</title>
    <style>
        @page { size: A4 portrait; margin: 8mm 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 12px; color: #182b40; background: #e9edf2; font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 7.5pt; line-height: 1.15; }
        .receipt-paper { position: relative; isolation: isolate; overflow: hidden; max-width: 780px; margin: 0 auto; padding: 18px 22px; background: #fff; border-top: 4px solid #102b46; }
        {!! file_get_contents(public_path('css/rfp-watermark.css')) !!}
        .receipt-paper > .rfp-security-watermark { z-index: 0; }
        .receipt-content { position: relative; z-index: 1; }
        .pdf .receipt-paper > .rfp-security-watermark { position: fixed; top: -8mm; left: -10mm; width: 210mm; height: 297mm; z-index: -1000; }
        .pdf .receipt-content { position: static; z-index: auto; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { vertical-align: top; overflow-wrap: anywhere; word-wrap: break-word; }
        .brand-header { padding-bottom: 10px; border-bottom: 2px solid #ca1834; }
        .brand-logo-cell { width: 75px; vertical-align: middle; }
        .brand-logo { width: 56px; height: 56px; border: 3px solid #ca1834; border-radius: 50%; padding: 2px; }
        .brand-copy { vertical-align: middle; }
        .brand-name { margin: 0 0 2px; font-size: 18pt; font-weight: bold; letter-spacing: 1px; color: #102b46; }
        /* Offset the transparent space to the left of the wordmark. */
        .brand-name-img { display: block; width: 225px; height: auto; margin: 0 0 3px -40px; }
        .brand-system { margin: 0; color: #64748b; font-size: 10pt; }
        .receipt-reference { width: 44%; text-align: right; vertical-align: middle; }
        .small-label { color: #64748b; font-size: 6.8pt; letter-spacing: .8px; text-transform: uppercase; }
        .reference-number { margin: 3px 0 4px; color: #102b46; font-size: 9.5pt; font-weight: bold; }
        .status-badge { color: #166534; background: #dcfce7; border: 1px solid #22c55e; display: inline-block; padding: 2px 7px; font-size: 7pt; font-weight: bold; letter-spacing: .5px; border-radius: 3px; }
        h1 { margin: 10px 0 2px; font-size: 17pt; line-height: 1.2; letter-spacing: -.5px; color: #102b46; }
        .section-label { margin: 10px 0 6px; color: #102b46; font-size: 7.8pt; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
        .customer-table { border-bottom: 1px solid #dce3eb; }
        .customer-table td { padding: 0 0 8px; }
        .customer-table .date-cell { padding-left: 12px; text-align: right; }
        .customer-name { margin-top: 2px; font-weight: bold; font-size: 10pt; }
        .customer-address { margin-top: 2px; color: #536477; font-size: 7.5pt; }
        .field-value { display: block; margin-top: 2px; color: #182b40; font-size: 8pt; font-weight: bold; }
        .vehicle-table { background: #f8fafc; border: 1px solid #e2e8f0; }
        .vehicle-table td { width: 50%; padding: 3px 10px; font-size: 7.5pt; }
        .vehicle-table tr + tr td { border-top: 1px solid #e2e8f0; }
        .received-items { margin-top: 8px; page-break-inside: avoid; }
        .received-items td { padding: 6px 0; vertical-align: middle; font-size: 8pt; }
        .received-items .received-item-name { width: 43%; }
        .received-items .received-item-check { width: 7%; text-align: center; }
        .paper-checkbox { display: inline-block; width: 13pt; height: 13pt; line-height: 11pt; border: 1px solid #182b40; background: #fff; font-size: 9pt; font-weight: bold; }
        .receipt-remarks { margin-top: 8px; font-size: 9pt; line-height: 12pt; }
        .receipt-remarks-label { margin: 0 0 2pt; color: #536477; font-weight: bold; page-break-after: avoid; }
        .receipt-remarks-text {
            min-height: 12pt;
            white-space: pre-wrap;
            word-wrap: break-word;
            overflow-wrap: anywhere;
        }
        body:not(.pdf) .receipt-remarks-text { position: relative; }
        .receipt-remarks-rule { position: absolute; left: 0; right: 0; border-top: .5pt solid #536477; pointer-events: none; }
        .pdf .receipt-remarks-text:empty { border-bottom: .5pt solid #536477; }
        .received-by { width: 48%; margin-top: 25px; page-break-inside: avoid; }
        .signature-line { height: 36px; border-bottom: 1px solid #182b40; }
        .receiver-name { margin: 5px 0 2px; font-size: 8pt; font-weight: bold; text-align: center; overflow-wrap: anywhere; }
        .signature-caption { margin: 0; font-size: 7pt; color: #536477; text-align: center; }

        .request-table { margin-top: 8px; }
        .request-table td { font-size: 7.5pt; }
        .receipt-footer { margin-top: 10px; padding-top: 6px; border-top: 1px solid #dce3eb; page-break-inside: avoid; }
        .receipt-footer p { margin: 0 0 3px; font-size: 6.5pt; color: #64748b; }
        .receipt-footer .footer-brand { color: #102b46; font-size: 6.8pt; font-weight: bold; letter-spacing: .8px; }

        .pdf { padding: 0; background: #fff; }
        .pdf .receipt-paper { padding: 0; max-width: none; border-top: 0; background: transparent; overflow: visible; }
        /* Match browser line spacing after Dompdf's font height adjustment. */
        .pdf .receipt-remarks { line-height: 1.05; }
        @media print {
            body { padding: 0; background: #fff; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            .receipt-paper { max-width: none; margin: 0; padding: 0; border-top: 0; background: transparent; overflow: visible; }
            /* Repeat the watermark across each sheet, beyond the receipt content. */
            .receipt-paper > .rfp-security-watermark { position: fixed; top: -8mm; left: -10mm; width: 210mm; height: 297mm; }
        }
        @media screen and (max-width: 600px) {
            body { padding: 8px; }
            .receipt-paper { padding: 16px 12px; }
            .brand-logo-cell { width: 56px; }
            .brand-logo { width: 46px; height: 46px; }
            .brand-name { font-size: 14pt; }
            .brand-name-img { width: 180px; margin-left: -32px; }
            .brand-system { font-size: 8pt; }
            .reference-number { font-size: 7.5pt; }
            h1 { font-size: 15pt; }
        }
    </style>
</head>
<body @class(['pdf' => $isPdf ?? false])>
    <main class="receipt-paper" data-vehicle-receipt>
        @if($watermark !== '')
            @include('rfp._watermark', ['watermarkSource' => $watermark])
        @endif
        <div class="receipt-content">
            <div class="brand-header">
                <table>
                    <tr>
                        <td class="brand-copy">
                            @if(!empty($brandLogo))
                                <img class="brand-name-img"  src="{{ $brandLogo }}" alt="GATEWAY">
                            @else
                                <p class="brand-name">GATEWAY</p>
                            @endif
                            <p class="brand-system" >New Vehicle Registration System</p>
                        </td>
                        <td class="receipt-reference">
                            <h1>Registration receipt</h1>
                            <p class="receipt-stage-label">Transmitting {{ $receiptStageLabel }}</p>
                            <p class="receipt-request-reference">Request reference: {{ $requestReference }}</p>
                            @if($record->wasImportedClosed())
                                <p class="receipt-import-status">Imported as Registered</p>
                            @endif
                        </td>
                    </tr>
                </table>
            </div>

            
            <table class="customer-table">
                <tr>
                    <td style="width: 58%;">
                        <div class="small-label" style="padding-top: 5px;">Customer</div>
                        <div class="customer-name">{{ $customer['name'] ?: '-' }}</div>
                        @if(filled($customer['address']))<div class="customer-address">{{ $customer['address'] }}</div>@endif
                    </td>
                    <td class="date-cell" style="width: 42%;">
                        <span class="field-value">{{ $receiptDate?->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A') ?: ($receiptDate?->copy()->timezone('Asia/Manila')->format('M d, Y') ?: now('Asia/Manila')->format('M d, Y')) }}</span>
                    </td>
                </tr>
            </table>

            <h2 class="section-label">Vehicle registration details</h2>
            <table class="vehicle-table">
                <tr>
                    <td><span class="small-label">Brand / Model</span><span class="field-value">{{ trim(($vehicle['brand'] ?? '').' '.($vehicle['model'] ?? '')) ?: '-' }}</span></td>
                    <td><span class="small-label">CS number</span><span class="field-value">{{ $vehicle['cs_no'] ?: '-' }}</span></td>
                </tr>
                <tr>
                    <td><span class="small-label">Engine number</span><span class="field-value">{{ $vehicle['engine_no'] ?: '-' }}</span></td>
                    <td><span class="small-label">Chassis number</span><span class="field-value">{{ $vehicle['chassis_no'] ?: '-' }}</span></td>
                </tr>
                <tr>
                    <td><span class="small-label">Plate assignment</span><span class="field-value">{{ $vehicle['plate_assignment'] ?: '-' }}</span></td>
                    <td><span class="small-label">MV file number</span><span class="field-value">{{ $vehicle['mv_file_no'] ?: '-' }}</span></td>
                </tr>
            </table>

            

            <h2 class="section-label">Received the following:</h2>
            <table class="received-items" aria-label="Items received">
                @php($visibleReceiptItems = $receiptItems ?? ['received_or' => 'Official Receipt', 'received_cr_photocopy' => 'Certificate of Registration (Photocopy)', 'received_cr' => 'Certificate of Registration (Original)', 'received_plate' => 'Physical Plate'])
                @foreach($visibleReceiptItems as $field => $receivedItem)
                    <tr>
                        <td class="received-item-name">{{ $receivedItem }}</td>
                        <td class="received-item-check">
                            <span class="paper-checkbox" role="img" aria-label="{{ ($receiptChecklist[$field] ?? false) ? 'Checked' : 'Unchecked' }} box for {{ $receivedItem }}">{{ ($receiptChecklist[$field] ?? false) ? '✓' : '' }}</span>
                        </td>
                        <td>
                            @if(!($receiptChecklist[$field] ?? false) && (($field === 'received_cr' && !$record->has_original_cr) || ($field === 'received_plate' && !$receiptCanReceivePlate)))
                                <span style="font-size: 7pt; color: #9a3412;">Pending</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>
            <div class="receipt-remarks">
                <p class="receipt-remarks-label">Remarks</p>
                <div class="receipt-remarks-text" data-receipt-remarks>{{ $receiptRemarks }}</div>
            </div>

            <div class="received-by">
                <strong>Received by:</strong>
                <p class="receiver-type">{{ $receiptReceivedBy === 'representative' ? 'Authorized Representative' : 'Customer' }}</p>
                <div class="signature-line"></div>
                <p class="receiver-name">{{ $receiptReceivedBy === 'representative' ? 'Representative name: ____________________' : ($customer['name'] ?: '') }}</p>
                <p class="signature-caption">Name and signature</p>
            </div>

        </div>
    </main>
    @unless($isPdf ?? false)
        <script>
            (() => {
                const remarks = document.querySelector('[data-receipt-remarks]');
                const rules = [];
                let printing = false;

                function updateRules() {
                    const lineHeight = parseFloat(getComputedStyle(remarks).lineHeight);
                    const lineCount = Math.max(1, Math.round(remarks.getBoundingClientRect().height / lineHeight));

                    while (rules.length > lineCount) rules.pop().remove();
                    while (rules.length < lineCount) {
                        const rule = document.createElement('span');
                        rule.className = 'receipt-remarks-rule';
                        rule.setAttribute('aria-hidden', 'true');
                        rule.style.top = `${(rules.length + 1) * lineHeight - 1}px`;
                        remarks.append(rule);
                        rules.push(rule);
                    }
                }

                updateRules();
                new ResizeObserver(() => {
                    if (!printing) updateRules();
                }).observe(remarks);

                window.addEventListener('beforeprint', () => {
                    printing = true;
                    // Measure wrapping at the A4 width inside the 10 mm side margins.
                    remarks.style.width = '190mm';
                    updateRules();
                });
                window.addEventListener('afterprint', () => {
                    printing = false;
                    remarks.style.removeProperty('width');
                    updateRules();
                });
            })();
        </script>
    @endunless
</body>
</html>
