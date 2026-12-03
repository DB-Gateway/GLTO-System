<?php

namespace App\Services;

use App\Support\VehicleBranches;
use App\Support\VehicleFields;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class VehicleTemplate
{
    public const COLUMN_WIDTHS = ['A' => 18, 'B' => 24, 'C' => 20, 'D' => 48, 'E' => 32, 'F' => 20, 'G' => 24, 'H' => 28, 'I' => 32, 'J' => 42, 'K' => 40, 'L' => 24];

    public function create(): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Gateway')->setTitle('YANA Released Report');
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('YANA Released Report');
        $sheet->fromArray(VehicleFields::headers(), null, 'A1');
        (new ExcelTheme)->apply($sheet, 26, self::COLUMN_WIDTHS, 'Vehicle Information');
        // Format future entries too, so Excel retains leading zeros in identifiers.
        $sheet->getStyle('F2:H10000')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('C2:C10000')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->getStyle('L2:L10000')->getNumberFormat()->setFormatCode('#,##0.00');
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** Reference sheets are separate from the entry sheet read by the importer. */
    public function addBrandGuides(Spreadsheet $book): void
    {
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        for ($index = $book->getSheetCount() - 1; $index >= 0; $index--) {
            $title = $book->getSheet($index)->getTitle();
            if (in_array($title, ['Branch - Guide', 'Vehicle - Guide'], true) || str_starts_with($title, 'Guide - ')) {
                $book->removeSheetByIndex($index);
            }
        }

        $this->addBranchGuide($book);
    }

    private function addBranchGuide(Spreadsheet $book): void
    {
        $entries = VehicleBranches::entries();
        $sheet = $this->guideSheet(
            $book,
            'Branch - Guide',
            ['BRAND', 'BRANCH', 'AREA'],
            ['A' => 24, 'B' => 58, 'C' => 28],
            count($entries).' branches grouped by brand. Area values follow the GLS service assignments.',
            '0F766E',
        );
        $row = 5;
        foreach (VehicleBranches::brands() as $index => $brand) {
            $start = $row;
            foreach ($entries as $entry) {
                if ($entry['brand'] !== $brand) {
                    continue;
                }
                $sheet->setCellValueExplicit("A{$row}", VehicleBranches::brandLabel($brand), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("B{$row}", $entry['label'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("C{$row}", $entry['region'], DataType::TYPE_STRING);
                $sheet->getRowDimension($row)->setRowHeight(32);
                $row++;
            }
            $this->styleBrandGroup($sheet, $start, $row - 1, $index, 'C');
        }
        $this->finishGuide($sheet, 'C', $row - 1, 'B5');
    }

    private function guideSheet(Spreadsheet $book, string $title, array $headers, array $widths, string $subtitle, string $tabColor): Worksheet
    {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        $sheet->setShowGridlines(false);
        $sheet->getTabColor()->setRGB($tabColor);
        $lastColumn = array_key_last($widths);
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '172033']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(36);
        $sheet->mergeCells("A2:{$lastColumn}2");
        $sheet->setCellValueExplicit('A2', $subtitle, DataType::TYPE_STRING);
        $sheet->getStyle("A2:{$lastColumn}2")->applyFromArray([
            'font' => ['size' => 10, 'color' => ['rgb' => '475569']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(32);
        $sheet->getRowDimension(3)->setRowHeight(10);
        $sheet->fromArray($headers, null, 'A4');
        $sheet->getStyle("A4:{$lastColumn}4")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '172033']],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $tabColor]]],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(30);

        return $sheet;
    }

    private function styleBrandGroup(Worksheet $sheet, int $start, int $end, int $index, string $lastColumn): void
    {
        if ($end < $start) {
            return;
        }
        $sheet->getStyle("A{$start}:{$lastColumn}{$end}")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $index % 2 === 0 ? 'F8FAFC' : 'FFFFFF']],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
            'borders' => ['horizontal' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'E2E8F0']]],
        ]);
        $sheet->getStyle("A{$start}:A{$end}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '172033']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $index % 2 === 0 ? 'DBEAFE' : 'E0E7FF']],
        ]);
        $sheet->getStyle("A{$start}:{$lastColumn}{$start}")->getBorders()->getTop()
            ->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('94A3B8');
    }

    private function finishGuide(Worksheet $sheet, string $lastColumn, int $lastRow, string $freezePane): void
    {
        $lastRow = max(4, $lastRow);
        $sheet->freezePane($freezePane);
        $sheet->setSelectedCell('A1');
        $sheet->setAutoFilter("A4:{$lastColumn}{$lastRow}");
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(4, 4);
        $sheet->getPageSetup()->setPrintArea("A1:{$lastColumn}{$lastRow}");
        $sheet->getPageMargins()->setLeft(0.3)->setRight(0.3)->setTop(0.5)->setBottom(0.5);
        $sheet->getHeaderFooter()->setOddFooter('&LGLS | '.$sheet->getTitle().'&RPage &P of &N');
    }
}
