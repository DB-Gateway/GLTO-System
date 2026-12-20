@php
    $vehicles = $transmittal->formVehicles();
    $date = $transmittal->created_at?->timezone('Asia/Manila')->format('M d, Y') ?: now('Asia/Manila')->format('M d, Y');
    $logoPath = public_path('images/no-bg-gateway-logo-black.png');
    $isDocumentPdf = $transmittal->isDocumentScoped();
    $isFollowUpPdf = $transmittal->isPhysicalPlate() || $transmittal->isOriginalCr() || $transmittal->isOrCr();
    $pdfTypeLabel = $transmittal->typeLabel();
    $pdfSubtitle = match ($transmittal->type) {
        'financing' => 'Financing transmittal to CNC · Original CR Copy only',
        \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE => 'Follow-up Physical Plate transmittal · Initial OR/CR transmittal completed',
        default => 'Cash transmittal to Dealer · Registration documents and physical plate availability',
    };
    if ($isDocumentPdf) {
        $pdfTypeLabel = $transmittal->isCncDestination() ? 'CNC' : 'Dealer';
        $pdfSubtitle = 'Upload Step '.$transmittal->stepNumber();
    }
    $pdfDocumentColumns = [
        'or' => ['key' => 'received_or', 'label' => 'OR'],
        'cr_copy' => ['key' => 'received_cr_photocopy', 'label' => 'CR Copy'],
        'original_cr' => ['key' => 'received_cr', 'label' => 'CR Original'],
        'physical_plate' => ['key' => 'received_plate', 'label' => 'Physical Plate'],
    ];
    $pdfVisibleDocuments = match (true) {
        $transmittal->isPhysicalPlate() => ['physical_plate'],
        $transmittal->isOriginalCr(), $transmittal->isFinancing() => ['original_cr'],
        $transmittal->isOrCr() => ['or', 'cr_copy'],
        $transmittal->isTransferred() => collect($vehicles)
            ->flatMap(fn ($vehicle) => $vehicle['transmitted_documents'] ?? [])
            ->unique()->values()->all(),
        $isDocumentPdf => collect($vehicles)
            ->flatMap(fn ($vehicle) => $vehicle['transmitted_documents'] ?? [])
            ->unique()->values()->all(),
        default => ['or', 'cr_copy', 'original_cr', 'physical_plate'],
    };
    $pdfDocumentColumnWidth = count($pdfVisibleDocuments) > 0 ? 34 / count($pdfVisibleDocuments) : 0;
    $transmittalLabel = auth()->user()->transmittalLabel();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $transmittal->reference() }} · {{ $transmittal->header() }}</title>
<style>
{!! file_get_contents(public_path('css/rfp-watermark.css')) !!}
.transmittal-watermark { position: fixed; top: -12mm; left: -12mm; width: 297mm; height: 210mm; z-index: -1000; }
@page { size: A4 landscape; margin: 12mm; }
body { font-family: "DejaVu Sans", Arial, sans-serif; color: #182b40; font-size: 9.5px; margin: 0; }
.letterhead { width: 100%; border-collapse: collapse; border-bottom: 2px solid #ca1834; margin-bottom: 12px; }
.letterhead td { padding-bottom: 10px; vertical-align: middle; }
.brand-logo { display: block; width: 200px; height: auto; }
.brand-sub { font-size: 9px; color: #64748b; margin-top: 2px; }
.ref-box { text-align: right; font-size: 9.5px; line-height: 1.5; }
h1 { text-align: center; font-size: 15px; color: #102b46; margin: 10px 0 3px; }
.subtitle { text-align: center; font-size: 9.5px; color: #64748b; margin: 0 0 12px; }
.vehicles { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 8.5px; }
.vehicles [hidden] { display: none !important; }
.vehicles th { background: #eaf0f6; color: #163a60; text-align: left; }
.vehicles th, .vehicles td { border: 1px solid #bdcbd9; padding: 5px 6px; vertical-align: top; word-wrap: break-word; }
.vehicles .availability { text-align: center; font-weight: 700; }
.extra-row td { background: #f8fafc; font-size: 8px; color: #334155; }
.extra-item { display: inline-block; width: 24%; vertical-align: top; margin-bottom: 3px; }
.extra-item span { color: #64748b; display: block; font-size: 7px; text-transform: uppercase; }
.signatures { width: 100%; border-collapse: collapse; margin-top: 28px; page-break-inside: avoid; }
.signatures td { width: 42%; vertical-align: top; padding: 0; }
.signatures td.spacer { width: 16%; }
.sig-line { min-height: 20px; border-bottom: 1px solid #182b40; text-align: center; font-weight: 700; padding: 6px 0 4px; font-size: 9.5px; }
.sig-caption { font-size: 8px; color: #64748b; margin-top: 4px; }
.rfp-document-system-notice { margin-top: 24px; padding-top: 10px; border-top: 1px solid #dce3eb; color: #c41721; font-size: 10.5px; font-style: italic; letter-spacing: .15px; text-align: right; page-break-inside: avoid; }
</style>
</head>
<body>
    @include('rfp._watermark', [
        'watermarkSource' => public_path(config('registration-documents.watermark', 'images/no-bg-gateway-logo-black.png')),
        'watermarkClass' => 'transmittal-watermark',
    ])
    <table class="letterhead">
        <tr>
            <td style="width:65%">
                @if(file_exists($logoPath))
                    <img src="{{ $logoPath }}" alt="GATEWAY" class="brand-logo">
                @endif
                <div class="brand-sub">New Vehicle Registration System · {{ $transmittalLabel }}</div>
            </td>
            <td class="ref-box">
                <strong>{{ $transmittal->reference() }}</strong><br>
                Date: {{ $date }}<br>
                Vehicles: {{ count($vehicles) }} · {{ $pdfTypeLabel }}
            </td>
        </tr>
    </table>

    <h1>{{ $transmittal->header() }}</h1>
    <p class="subtitle">{{ $pdfSubtitle }}</p>

    <table class="vehicles">
        <thead>
                <tr>
                    <th style="width:4%">#</th>
                    <th style="width:22%">Customer Name</th>
                    <th style="width:22%">Vehicle / CS No.</th>
                    <th style="width:18%">Plate / MV File No.</th>
                    @foreach($pdfDocumentColumns as $document => $column)
                        <th @if(!in_array($document, $pdfVisibleDocuments, true)) hidden @endif style="width:{{ $pdfDocumentColumnWidth }}%">{{ $column['label'] }}</th>
                    @endforeach
                </tr>
        </thead>
        <tbody>
            @foreach($vehicles as $vehicle)
                @php
                    $items = \App\Models\CustomerTransmittal::formChecklist($vehicle, $transmittal->type);
                @endphp
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td><strong>{{ $vehicle['customer'] ?? '-' }}</strong></td>
                    <td><strong>{{ $vehicle['brand'] ?? '' }} {{ $vehicle['model'] ?? '-' }}</strong><br>CS: {{ $vehicle['cs_no'] ?? '-' }}</td>
                    <td>{{ $vehicle['plate_assignment'] ?? '-' }}<br>MV: {{ $vehicle['mv_file_no'] ?? '-' }}</td>
                    @foreach($pdfDocumentColumns as $document => $column)
                        <td class="availability" @if(!in_array($document, $pdfVisibleDocuments, true)) hidden @endif>{{ $transmittal->isTransferred() && $column['key'] === 'received_cr' && !empty($vehicle['original_cr_for_cnc'])
                            ? 'Yes (for CNC)' : ($items[$column['key']] ? 'Yes' : 'No') }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div>Prepared By:</div>
                <div class="sig-line">{{ $transmittal->prepared_by_name }}</div>
                <div class="sig-caption">Signature over printed name · LTO Staff</div>
            </td>
            <td class="spacer"></td>
            <td>
                <div>Received By:</div>
                <div class="sig-line">{{ $transmittal->received_by }}</div>
                <div class="sig-caption">Signature over printed name / Date received</div>
            </td>
        </tr>
    </table>
    <div class="rfp-document-system-notice"></div>
</body>
</html>
