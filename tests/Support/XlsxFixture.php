<?php

declare(strict_types=1);

final class XlsxFixture
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public static function create(string $path, array $headers, array $rows): void
    {
        $strings = [];
        $stringMap = [];
        $sheetRows = [];

        $sheetRows[] = self::rowXml(1, self::cellsForValues(1, $headers, $strings, $stringMap));
        $rowNumber = 2;

        foreach ($rows as $row) {
            $values = [];

            foreach ($headers as $header) {
                $values[] = is_array($row) ? ($row[$header] ?? '') : '';
            }

            $sheetRows[] = self::rowXml($rowNumber, self::cellsForValues($rowNumber, $values, $strings, $stringMap));
            $rowNumber++;
        }

        self::writePackage($path, implode('', $sheetRows), $strings, count($headers), max(1, $rowNumber - 1));
    }

    public static function readRows(string $path): array
    {
        [$sheet, $sharedStrings] = self::loadPackage($path);
        $rows = $sheet->getElementsByTagNameNS(self::NS, 'row');
        $headers = [];
        $result = [];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->getAttribute('r');
            $values = self::rowValues($row, $sharedStrings);

            if ($rowNumber === 1) {
                $headers = $values;
                continue;
            }

            $mapped = [];

            foreach ($headers as $column => $header) {
                if ($header === '') {
                    continue;
                }

                $mapped[$header] = $values[$column] ?? '';
            }

            $result[] = $mapped;
        }

        return $result;
    }

    public static function readColumnRows(string $path): array
    {
        [$sheet, $sharedStrings] = self::loadPackage($path);
        $result = [];

        foreach ($sheet->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $result[(int) $row->getAttribute('r')] = self::rowValues($row, $sharedStrings);
        }

        return $result;
    }

    private static function cellsForValues(int $rowNumber, array $values, array &$strings, array &$stringMap): string
    {
        $cells = '';

        foreach (array_values($values) as $index => $value) {
            if ($value === '' || $value === null) {
                continue;
            }

            $column = self::columnName($index + 1);
            $text = (string) $value;

            if (!array_key_exists($text, $stringMap)) {
                $stringMap[$text] = count($strings);
                $strings[] = $text;
            }

            $cells .= '<c r="' . $column . $rowNumber . '" t="s"><v>' . $stringMap[$text] . '</v></c>';
        }

        return $cells;
    }

    private static function rowXml(int $rowNumber, string $cells): string
    {
        return '<row r="' . $rowNumber . '">' . $cells . '</row>';
    }

    private static function writePackage(string $path, string $sheetRows, array $strings, int $columns, int $rows): void
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create XLSX fixture: {$path}");
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::relsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', self::sheetXml($sheetRows, $columns, $rows));
        $zip->addFromString('xl/sharedStrings.xml', self::sharedStringsXml($strings));

        if (!$zip->close()) {
            throw new RuntimeException("Cannot close XLSX fixture: {$path}");
        }
    }

    private static function loadPackage(string $path): array
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open XLSX fixture: {$path}");
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();

        if ($sheetXml === false || $sharedStringsXml === false) {
            throw new RuntimeException('Fixture XLSX has unsupported structure.');
        }

        $sheet = new DOMDocument('1.0', 'UTF-8');
        $sharedStrings = new DOMDocument('1.0', 'UTF-8');
        $sheet->loadXML($sheetXml);
        $sharedStrings->loadXML($sharedStringsXml);

        return [$sheet, $sharedStrings];
    }

    private static function rowValues(DOMElement $row, DOMDocument $sharedStrings): array
    {
        $values = [];

        foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
            $column = self::cellColumn($cell);
            $valueNode = $cell->getElementsByTagNameNS(self::NS, 'v')->item(0);
            $value = '';

            if ($valueNode instanceof DOMElement) {
                if ($cell->getAttribute('t') === 's') {
                    $item = $sharedStrings->getElementsByTagNameNS(self::NS, 'si')->item((int) $valueNode->textContent);
                    $value = $item instanceof DOMElement ? $item->textContent : '';
                } else {
                    $value = $valueNode->textContent;
                }
            }

            $values[$column] = $value;
        }

        return $values;
    }

    private static function cellColumn(DOMElement $cell): string
    {
        return preg_replace('/\d+/', '', $cell->getAttribute('r')) ?? '';
    }

    private static function columnName(int $number): string
    {
        $name = '';

        while ($number > 0) {
            $number--;
            $name = chr($number % 26 + 65) . $name;
            $number = intdiv($number, 26);
        }

        return $name;
    }

    private static function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '</Types>';
    }

    private static function relsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="' . self::NS . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private static function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '</Relationships>';
    }

    private static function sheetXml(string $sheetRows, int $columns, int $rows): string
    {
        $lastCell = self::columnName(max(1, $columns)) . max(1, $rows);

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="' . self::NS . '">'
            . '<dimension ref="A1:' . $lastCell . '"/>'
            . '<sheetData>' . $sheetRows . '</sheetData>'
            . '</worksheet>';
    }

    private static function sharedStringsXml(array $strings): string
    {
        $items = '';

        foreach ($strings as $string) {
            $space = $string !== trim($string) ? ' xml:space="preserve"' : '';
            $items .= '<si><t' . $space . '>' . htmlspecialchars($string, ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</t></si>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<sst xmlns="' . self::NS . '" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">'
            . $items
            . '</sst>';
    }
}
