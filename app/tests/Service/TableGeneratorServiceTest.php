<?php

namespace App\Tests\Service;

use App\Service\Fiscal\Check;
use App\Service\Fiscal\CheckItem;
use App\Service\Table\TableGeneratorInterface;
use App\Service\TableService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\TestCase;

class TableGeneratorServiceTest extends TestCase
{
    private string $templatePath;

    protected function setUp(): void
    {
        $this->templatePath = dirname(__DIR__, 2) . '/documents/table_template.xlsx';
    }

    public function testImplementsInterface(): void
    {
        $service = new TableService($this->templatePath);
        self::assertInstanceOf(TableGeneratorInterface::class, $service);
    }

    public function testGeneratesRowsByItemCountAndPlacesFooterRightAfter(): void
    {
        $service = $this->createGenerator();
        $check = $this->makeCheck([
            new CheckItem('Салат', 35000, 2, 70000),
            new CheckItem('Суп', 25000, 1, 25000),
            new CheckItem('Чай', 10000, 3, 30000),
        ], 125000);

        $sheet = $this->generate($service, $check, 2);

        // 3 items + static "Чаевые" => data rows 3..6; footer starts at 7
        self::assertSame('Салат', $sheet->getCell('A3')->getValue());
        self::assertEqualsWithDelta(350.0, (float) $sheet->getCell('B3')->getValue(), 0.001);
        self::assertSame(2, $sheet->getCell('C3')->getValue());
        self::assertSame('Суп', $sheet->getCell('A4')->getValue());
        self::assertSame('Чай', $sheet->getCell('A5')->getValue());
        self::assertSame('Чаевые', $sheet->getCell('A6')->getValue());
        self::assertEquals(0, $sheet->getCell('B6')->getValue());
        self::assertEquals(0, $sheet->getCell('C6')->getValue());
        self::assertSame('=B6*C6', $sheet->getCell('D6')->getValue());

        // footer starts right after last item (row 7)
        self::assertSame('Итого', $sheet->getCell('A7')->getValue());
        self::assertSame('из чека', $sheet->getCell('C8')->getValue());
        self::assertSame('Кол-во чел.', $sheet->getCell('A9')->getValue());
        self::assertSame('Оплачено плательщику', $sheet->getCell('A10')->getValue());

        // footer values
        self::assertEqualsWithDelta(1250.0, (float) $sheet->getCell('D8')->getValue(), 0.001);
        self::assertSame(2, $sheet->getCell('B9')->getValue());

        // no stray rows far below
        self::assertNull($sheet->getCell('A11')->getValue());
        self::assertNull($sheet->getCell('A68')->getValue());
    }

    public function testGeneratesFormulasForSumsAndControlPerRow(): void
    {
        $service = $this->createGenerator();
        $check = $this->makeCheck([
            new CheckItem('Салат', 35000, 2, 70000),
            new CheckItem('Суп', 25000, 1, 25000),
        ], 95000);

        $sheet = $this->generate($service, $check, 2);

        self::assertSame('=B3*C3', $sheet->getCell('D3')->getValue());
        self::assertSame('=B4*C4', $sheet->getCell('D4')->getValue());

        // control = sum of person sum columns for row
        self::assertSame('=SUM(G3,I3)', $sheet->getCell('E3')->getValue());
        self::assertSame('=SUM(G4,I4)', $sheet->getCell('E4')->getValue());

        // person sum formula references own qty col and absolute price col
        self::assertSame('=F3*$B3', $sheet->getCell('G3')->getValue());
        self::assertSame('=H3*$B3', $sheet->getCell('I3')->getValue());
        self::assertSame('=F4*$B4', $sheet->getCell('G4')->getValue());
        self::assertSame('=H4*$B4', $sheet->getCell('I4')->getValue());
    }

    public function testGeneratesFooterTotalsFormulas(): void
    {
        $service = $this->createGenerator();
        $check = $this->makeCheck([
            new CheckItem('Салат', 35000, 2, 70000),
            new CheckItem('Суп', 25000, 1, 25000),
            new CheckItem('Чай', 10000, 3, 30000),
        ], 125000);

        $sheet = $this->generate($service, $check, 3);

        // footer at row 7 (3 items + "Чаевые" + header rows 1-2)
        self::assertSame('=SUM(D3:D6)', $sheet->getCell('D7')->getValue());
        self::assertSame('=SUM(G3:G6)', $sheet->getCell('G7')->getValue());
        self::assertSame('=SUM(I3:I6)', $sheet->getCell('I7')->getValue());
        self::assertSame('=SUM(K3:K6)', $sheet->getCell('K7')->getValue());
        self::assertSame('=SUM(G7,I7,K7)', $sheet->getCell('E7')->getValue());

        // person qty totals should not be filled
        self::assertNull($sheet->getCell('F7')->getValue());
        self::assertNull($sheet->getCell('H7')->getValue());
        self::assertNull($sheet->getCell('J7')->getValue());
    }

    public function testGeneratesPersonBlocksForEachPerson(): void
    {
        $service = $this->createGenerator();
        $check = $this->makeCheck([new CheckItem('Салат', 10000, 1, 10000)], 10000);

        $sheet = $this->generate($service, $check, 3);

        // headers for 3 persons: F/G, H/I, J/K
        self::assertSame('Кол-во', $sheet->getCell('F2')->getValue());
        self::assertSame('Сумма', $sheet->getCell('G2')->getValue());
        self::assertSame('Кол-во', $sheet->getCell('H2')->getValue());
        self::assertSame('Сумма', $sheet->getCell('I2')->getValue());
        self::assertSame('Кол-во', $sheet->getCell('J2')->getValue());
        self::assertSame('Сумма', $sheet->getCell('K2')->getValue());

        // row formulas point to own columns
        self::assertSame('=F3*$B3', $sheet->getCell('G3')->getValue());
        self::assertSame('=H3*$B3', $sheet->getCell('I3')->getValue());
        self::assertSame('=J3*$B3', $sheet->getCell('K3')->getValue());
        self::assertSame('=SUM(G3,I3,K3)', $sheet->getCell('E3')->getValue());
    }

    private function createGenerator(): TableGeneratorInterface
    {
        return new TableService($this->templatePath);
    }

    /**
     * @param CheckItem[] $items
     */
    private function makeCheck(array $items, int $totalSum): Check
    {
        $ref = new \ReflectionClass(Check::class);
        $check = $ref->newInstanceWithoutConstructor();

        $dateProp = $ref->getProperty('dateTime');
        $dateProp->setValue($check, new \DateTimeImmutable('2025-12-19T23:47:00'));

        $totalProp = $ref->getProperty('totalSum');
        $totalProp->setValue($check, $totalSum);

        $itemsProp = $ref->getProperty('items');
        $itemsProp->setValue($check, $items);

        return $check;
    }

    private function generate(TableGeneratorInterface $service, Check $check, int $persons): Worksheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'feast_');
        $path = $tmp . '.xlsx';
        @unlink($tmp);

        try {
            $service
                ->setTotal($check)
                ->setPersonCount($persons)
                ->setCheckItems($check->getItems())
                ->generate($path);

            $spreadsheet = IOFactory::load($path);
            return $spreadsheet->getActiveSheet();
        } finally {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
