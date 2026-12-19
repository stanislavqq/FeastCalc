<?php

namespace App\Service;

use App\Service\Fiscal\Check;
use App\Service\Table\TableGeneratorInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class TableService implements TableGeneratorInterface
{
    private const HEADER_ROW_1 = 1;
    private const HEADER_ROW_2 = 2;
    private const DATA_START_ROW = 3;
    private const FIRST_PERSON_COL = 6; // F

    private Spreadsheet $spreadsheet;
    private Worksheet $worksheet;
    /** @var \App\Service\Fiscal\CheckItem[] */
    private array $items = [];
    private int $personCount = 1;
    private float $total = 0.0;

    public function __construct(
        #[Autowire(env: "TABLE_TEMPLATE")]
        string $tableTemplate,
    )
    {
        if (!file_exists($tableTemplate)) {
            throw new \InvalidArgumentException("Table template does not exist");
        }

        $this->spreadsheet = IOFactory::load($tableTemplate);
        $this->worksheet = $this->spreadsheet->getActiveSheet();
    }

    public function generate(string $savePath): void
    {
        $this->build();

        $writer = IOFactory::createWriter($this->spreadsheet, 'Xlsx');
        $writer->save($savePath);
    }

    public function setPersonCount(int $count): self
    {
        $this->personCount = max(1, $count);
        return $this;
    }

    public function setTotal(Check $check): self
    {
        $this->total = $check->getTotalSum() / 100;
        return $this;
    }

    /**
     * @param \App\Service\Fiscal\CheckItem[] $items
     * @return $this
     */
    public function setCheckItems(array $items): self
    {
        $this->items = array_values($items);
        return $this;
    }

    private function build(): void
    {
        $sheet = $this->worksheet;
        $dataRows = $this->buildDataRowsData();
        $itemCount = count($dataRows);
        $footerStart = self::DATA_START_ROW + $itemCount; // footer directly after data (or row 3 if none)

        $highestRow = max($sheet->getHighestRow(), $footerStart + 10);
        $templateHighestCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $highestCol = max($templateHighestCol, $this->lastPersonSumCol());

        // Remove merges in generated area and stale person-header merges in row 1
        foreach ($sheet->getMergeCells() as $merge) {
            [$start, $end] = explode(':', $merge);
            $startRow = (int) preg_replace('/\D+/', '', $start);
            $startCol = preg_replace('/\d+/', '', $start);
            $endCol = preg_replace('/\d+/', '', $end);
            if ($startRow >= self::DATA_START_ROW) {
                $sheet->unmergeCells($merge);
                continue;
            }
            // drop person header merges (row 1, columns >= F) so we can rebuild
            if ($startRow === self::HEADER_ROW_1 && Coordinate::columnIndexFromString($startCol) >= self::FIRST_PERSON_COL) {
                $sheet->unmergeCells($merge);
            }
        }

        // Clear generated area (data + old footer/template leftovers)
        for ($row = self::DATA_START_ROW; $row <= $highestRow; $row++) {
            for ($col = 1; $col <= $highestCol; $col++) {
                $coord = Coordinate::stringFromColumnIndex($col) . $row;
                $sheet->setCellValue($coord, null);
            }
        }
        // Remove leftover rows below generated footer (keep sheet compact)
        $footerEnd = $footerStart + 3;
        if ($highestRow > $footerEnd) {
            $sheet->removeRow($footerEnd + 1, $highestRow - $footerEnd);
        }

        // Clear header/data/footer columns beyond used range (leftover template person columns)
        for ($row = self::HEADER_ROW_1; $row <= $footerEnd; $row++) {
            for ($col = $this->lastPersonSumCol() + 1; $col <= $highestCol; $col++) {
                $coord = Coordinate::stringFromColumnIndex($col) . $row;
                $sheet->setCellValue($coord, null);
                $sheet->getStyle($coord)->applyFromArray($this->emptyBorderStyle());
            }
        }

        $this->buildHeaders($sheet);
        $this->buildDataRows($sheet, $dataRows);
        $this->buildFooter($sheet, $footerStart, $itemCount);

        $footerEnd = $footerStart + 3;
        $this->applyOutlineBorders($sheet, $footerStart, $footerEnd);
    }

    private function buildHeaders(Worksheet $sheet): void
    {
        $sheet->setCellValue('A1', ' ');
        $sheet->setCellValue('B1', 'Цена');
        $sheet->setCellValue('C1', 'Всего');
        $sheet->setCellValue('C2', 'Кол-во');
        $sheet->setCellValue('D2', 'Сумма');
        $sheet->setCellValue('E2', 'Контроль');

        $sheet->mergeCells('C1:D1');

        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $sheet->setCellValue($qtyCol . '1', null);
            $sheet->setCellValue($qtyCol . '2', 'Кол-во');
            $sheet->setCellValue($sumCol . '2', 'Сумма');
            $sheet->mergeCells($qtyCol . '1:' . $sumCol . '1');
        }

        $this->applyHeaderStyles($sheet);
    }

    /**
     * @return array<int, array{name:string,price:float,quantity:int}>
     */
    private function buildDataRowsData(): array
    {
        $rows = [];
        foreach ($this->items as $item) {
            $rows[] = [
                'name' => $item->getName(),
                'price' => $item->price / 100,
                'quantity' => $item->quantity,
            ];
        }

        // Static manual row at the end
        $rows[] = [
            'name' => 'Чаевые',
            'price' => 0,
            'quantity' => 0,
        ];

        return $rows;
    }

    /**
     * @param array<int, array{name:string,price:float,quantity:int}> $dataRows
     */
    private function buildDataRows(Worksheet $sheet, array $dataRows): void
    {
        foreach ($dataRows as $i => $data) {
            $row = self::DATA_START_ROW + $i;

            $sheet->setCellValue('A' . $row, $data['name']);
            $sheet->setCellValue('B' . $row, $data['price']);
            $sheet->setCellValue('C' . $row, $data['quantity']);
            $sheet->setCellValue('D' . $row, '=B' . $row . '*C' . $row);
            $sheet->setCellValue('E' . $row, '=SUM(' . $this->personSumRefs($row) . ')');

            for ($p = 0; $p < $this->personCount; $p++) {
                $qtyCol = $this->personQtyCol($p);
                $sumCol = $this->personSumCol($p);
                // qty left empty for user to fill
                $sheet->setCellValue($sumCol . $row, '=' . $qtyCol . $row . '*$B' . $row);
            }

            $this->applyDataRowStyles($sheet, $row);
        }
    }

    private function buildFooter(Worksheet $sheet, int $footerStart, int $itemCount): void
    {
        $totalsRow = $footerStart;
        $receiptRow = $footerStart + 1;
        $peopleRow = $footerStart + 2;
        $paidRow = $footerStart + 3;

        $dataStart = self::DATA_START_ROW;
        $dataEnd = self::DATA_START_ROW + max($itemCount, 1) - 1;
        $dataRange = $dataStart . ':' . $dataEnd;
        $sumRangeD = 'D' . $dataStart . ':D' . $dataEnd;

        // Totals row
        $sheet->setCellValue('A' . $totalsRow, 'Итого');
        $sheet->setCellValue('D' . $totalsRow, $itemCount > 0 ? '=SUM(' . $sumRangeD . ')' : 0);
        $sheet->setCellValue('E' . $totalsRow, '=SUM(' . $this->personSumRefs($totalsRow) . ')');
        for ($p = 0; $p < $this->personCount; $p++) {
            $sumCol = $this->personSumCol($p);
            // person qty total (F/H/J/...) intentionally left empty
            $sheet->setCellValue($sumCol . $totalsRow, $itemCount > 0 ? '=SUM(' . $sumCol . $dataStart . ':' . $sumCol . $dataEnd . ')' : 0);
        }

        // Receipt row
        $sheet->setCellValue('C' . $receiptRow, 'из чека');
        $sheet->setCellValue('D' . $receiptRow, $this->total);
        $sheet->setCellValue('E' . $receiptRow, '=SUM(' . $this->personSumRefs($receiptRow) . ')');
        // per-person receipt-sum row in template had empty G69 etc; keep empty (user/formula-free)

        // People count row
        $sheet->setCellValue('A' . $peopleRow, 'Кол-во чел.');
        $sheet->setCellValue('B' . $peopleRow, $this->personCount);

        // Paid row
        $sheet->setCellValue('A' . $paidRow, 'Оплачено плательщику');
        $sheet->setCellValue('B' . $paidRow, '=SUM(' . $this->personSumRefs($totalsRow) . ')');

        $this->applyFooterStyles($sheet, $totalsRow, $receiptRow, $peopleRow, $paidRow);
        $sheet->setCellValue('B' . $peopleRow, $this->personCount);
    }

    private function personQtyCol(int $personIndex): string
    {
        return Coordinate::stringFromColumnIndex(self::FIRST_PERSON_COL + $personIndex * 2);
    }

    private function personSumCol(int $personIndex): string
    {
        return Coordinate::stringFromColumnIndex(self::FIRST_PERSON_COL + $personIndex * 2 + 1);
    }

    private function lastPersonSumCol(): int
    {
        return self::FIRST_PERSON_COL + ($this->personCount - 1) * 2 + 1;
    }

    private function personSumRefs(int $row): string
    {
        $refs = [];
        for ($p = 0; $p < $this->personCount; $p++) {
            $refs[] = $this->personSumCol($p) . $row;
        }
        return implode(',', $refs);
    }

    private function applyHeaderStyles(Worksheet $sheet): void
    {
        // copy base styles from template header rows where possible
        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $sheet->duplicateStyle($sheet->getStyle('F1'), $qtyCol . '1:' . $sumCol . '1');
            $sheet->duplicateStyle($sheet->getStyle('F2'), $qtyCol . '2');
            $sheet->duplicateStyle($sheet->getStyle('G2'), $sumCol . '2');
            $sheet->getColumnDimension($qtyCol)->setWidth($sheet->getColumnDimension('F')->getWidth());
            $sheet->getColumnDimension($sumCol)->setWidth($sheet->getColumnDimension('G')->getWidth());
        }
    }

    private function applyDataRowStyles(Worksheet $sheet, int $row): void
    {
        $sheet->duplicateStyle($sheet->getStyle('A3'), 'A' . $row);
        $sheet->duplicateStyle($sheet->getStyle('B3'), 'B' . $row);
        $sheet->duplicateStyle($sheet->getStyle('C3'), 'C' . $row);
        $sheet->duplicateStyle($sheet->getStyle('D3'), 'D' . $row);
        $sheet->duplicateStyle($sheet->getStyle('E3'), 'E' . $row);
        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $sheet->duplicateStyle($sheet->getStyle('F3'), $qtyCol . $row);
            $sheet->duplicateStyle($sheet->getStyle('G3'), $sumCol . $row);
        }
    }

    private function applyFooterStyles(Worksheet $sheet, int $totalsRow, int $receiptRow, int $peopleRow, int $paidRow): void
    {
        // totals row (template row 68)
        $sheet->duplicateStyle($sheet->getStyle('A68'), 'A' . $totalsRow);
        $sheet->duplicateStyle($sheet->getStyle('C68'), 'C' . $totalsRow);
        $sheet->duplicateStyle($sheet->getStyle('D68'), 'D' . $totalsRow);
        $sheet->duplicateStyle($sheet->getStyle('E68'), 'E' . $totalsRow);
        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $sheet->duplicateStyle($sheet->getStyle('F68'), $qtyCol . $totalsRow);
            $sheet->duplicateStyle($sheet->getStyle('G68'), $sumCol . $totalsRow);
        }

        // receipt row (template row 69)
        $sheet->duplicateStyle($sheet->getStyle('A69'), 'A' . $receiptRow);
        $sheet->duplicateStyle($sheet->getStyle('B69'), 'B' . $receiptRow);
        $sheet->duplicateStyle($sheet->getStyle('C69'), 'C' . $receiptRow);
        $sheet->duplicateStyle($sheet->getStyle('D69'), 'D' . $receiptRow);
        $sheet->duplicateStyle($sheet->getStyle('E69'), 'E' . $receiptRow);
        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $sheet->duplicateStyle($sheet->getStyle('F69'), $qtyCol . $receiptRow);
            $sheet->duplicateStyle($sheet->getStyle('G69'), $sumCol . $receiptRow);
        }

        // people row (template row 70)
        $sheet->duplicateStyle($sheet->getStyle('A70'), 'A' . $peopleRow);
        $sheet->duplicateStyle($sheet->getStyle('B70'), 'B' . $peopleRow);

        // paid row (template row 71)
        $sheet->duplicateStyle($sheet->getStyle('A71'), 'A' . $paidRow);
        $sheet->duplicateStyle($sheet->getStyle('B71'), 'B' . $paidRow);

        $sheet->getRowDimension($totalsRow)->setRowHeight($sheet->getRowDimension(68)->getRowHeight());
        $sheet->getRowDimension($receiptRow)->setRowHeight($sheet->getRowDimension(69)->getRowHeight());
        $sheet->getRowDimension($peopleRow)->setRowHeight($sheet->getRowDimension(70)->getRowHeight());
        $sheet->getRowDimension($paidRow)->setRowHeight($sheet->getRowDimension(71)->getRowHeight());
    }

    private function applyOutlineBorders(Worksheet $sheet, int $footerStart, int $footerEnd): void
    {
        $lastDataRow = $footerStart; // includes "Чаевые" row
        $minLast = self::DATA_START_ROW; // at least row 3
        $outlineEnd = max($lastDataRow, $minLast);

        // Fixed blocks
        $ranges = [
            'A' . self::DATA_START_ROW . ':A' . $outlineEnd,
            'B1:B' . $outlineEnd,
            'C1:D' . $outlineEnd,
            'E1:E' . $outlineEnd,
        ];

        // Dynamic person blocks (each person: qty+sum, header from row 2)
        for ($p = 0; $p < $this->personCount; $p++) {
            $qtyCol = $this->personQtyCol($p);
            $sumCol = $this->personSumCol($p);
            $ranges[] = $qtyCol . '2:' . $sumCol . $outlineEnd;
        }

        foreach ($ranges as $range) {
            $sheet->getStyle($range)->applyFromArray($this->outlineBorderStyle());
        }
    }

    private function outlineBorderStyle(): array
    {
        return [
            'borders' => [
                'outline' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ];
    }

    private function emptyBorderStyle(): array
    {
        return [
            'borders' => [
                'outline' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_NONE,
                ],
                'inside' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_NONE,
                ],
            ],
        ];
    }
}
