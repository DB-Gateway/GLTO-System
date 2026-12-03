<?php

namespace App\Services;

use App\Models\CustomerTransmittal;
use Dompdf\Dompdf;
use Dompdf\Options;

class CustomerTransmittalPdf
{
    public function render(CustomerTransmittal $transmittal): string
    {
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot(public_path());

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml(view('customer-transmittals.pdf', [
            'transmittal' => $transmittal,
        ])->render(), 'UTF-8');
        $pdf->render();

        $canvas = $pdf->getCanvas();
        $canvas->add_info('Title', $transmittal->reference().' - '.$transmittal->header());
        $canvas->add_info('Author', 'Gateway Group');

        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(30, 565, $transmittal->reference().' · GATEWAY New Vehicle Registration System', $font, 7, [0.4, 0.4, 0.4]);
        $canvas->page_text(740, 565, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.4, 0.4, 0.4]);

        return $pdf->output();
    }
}
