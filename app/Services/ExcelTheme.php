<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooter;
use PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooterDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ExcelTheme
{
    public function apply(Worksheet $sheet, int $lastRow, array $widths, string $footer): void
    {
        $book = $sheet->getParent();
        $book->getProperties()->setCreator('Gateway');
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $lastColumn = Coordinate::stringFromColumnIndex(count($widths));
        $lastRow = max(1, $lastRow);
        $sheet->setShowGridlines(false);
        $sheet->freezePane('C2');
        $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");
        $sheet->getRowDimension(1)->setRowHeight(36);
        $sheet->getDefaultRowDimension()->setRowHeight(25);
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '172033']],
            'alignment' => ['vertical' => 'center', 'wrapText' => true],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => 'DC2626']]],
        ]);
        if ($lastRow > 1) {
            $sheet->getStyle("A2:{$lastColumn}{$lastRow}")->applyFromArray([
                'font' => ['color' => ['rgb' => '172033']],
                'alignment' => ['vertical' => 'center'],
                'borders' => [
                    'horizontal' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CBD5E1']],
                    'bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CBD5E1']],
                ],
            ]);
        }
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 1);

        $watermarkPath = public_path(config('registration-documents.watermark', 'images/no-bg-gateway-logo-black.png'));
        if (file_exists($watermarkPath)) {
            $drawing = new HeaderFooterDrawing;
            $drawing->setName('Watermark');
            $drawing->setPath($watermarkPath);
            $drawing->setWidth(420);
            $sheet->getHeaderFooter()->addImage($drawing, HeaderFooter::IMAGE_HEADER_CENTER);
            $sheet->getHeaderFooter()->setOddHeader('&C&G');
        }

        $notice = config('registration-documents.footer_notice', 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.');
        $sheet->getHeaderFooter()->setOddFooter('&L'.$notice.'&RPage &P of &N');
    }
}
