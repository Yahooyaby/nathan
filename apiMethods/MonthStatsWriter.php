<?php

declare(strict_types=1);

final class MonthStatsWriter
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function append(string $filePath, array $items): int
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("XLSX file not found: {$filePath}");
        }

        $zip = new ZipArchive();

        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("Cannot open XLSX file: {$filePath}");
        }

        try {
            $sheetXml = $zip->getFromName(self::SHEET_PATH);
            $sharedStringsXml = $zip->getFromName(self::SHARED_STRINGS_PATH);

            if ($sheetXml === false || $sharedStringsXml === false) {
                throw new RuntimeException('XLSX file has unsupported structure.');
            }

            $sheet = $this->loadXml($sheetXml);
            $sharedStrings = $this->loadXml($sharedStringsXml);
            $sharedStringMap = $this->buildSharedStringMap($sharedStrings);
            $sheetData = $this->firstElementByName($sheet, 'sheetData');
            $nextRowNumber = $this->nextRowNumber($sheetData);
            $added = 0;

            foreach ($items as $item) {
                $stats = $this->statsItem($item);

                if ($stats === null) {
                    continue;
                }

                $sheetData->appendChild($this->createRow(
                    $sheet,
                    $sharedStrings,
                    $sharedStringMap,
                    $nextRowNumber,
                    $stats
                ));
                $nextRowNumber++;
                $added++;
            }

            if ($added > 0) {
                $this->updateDimension($sheet, $nextRowNumber - 1);
                $zip->addFromString(self::SHEET_PATH, $sheet->saveXML());
                $zip->addFromString(self::SHARED_STRINGS_PATH, $sharedStrings->saveXML());
            }

            return $added;
        } finally {
            $zip->close();
        }
    }

    private function statsItem(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }

        if (isset($item['json']) && is_array($item['json'])) {
            return $item['json'];
        }

        return $item;
    }

    private function createRow(
        DOMDocument $sheet,
        DOMDocument $sharedStrings,
        array &$sharedStringMap,
        int $rowNumber,
        array $item
    ): DOMElement {
        $row = $sheet->createElementNS(self::SPREADSHEET_NS, 'row');
        $row->setAttribute('r', (string) $rowNumber);

        $row->appendChild($this->createSharedStringCell(
            $sheet,
            $sharedStrings,
            $sharedStringMap,
            'A',
            $rowNumber,
            (string) ($item['month'] ?? ''),
            '3'
        ));
        $row->appendChild($this->createNumberCell($sheet, 'B', $rowNumber, (float) ($item['count_of_send_emails'] ?? 0)));
        $row->appendChild($this->createNumberCell($sheet, 'C', $rowNumber, (float) ($item['count_of_not_send_emails'] ?? 0)));
        $row->appendChild($this->createNumberCell($sheet, 'D', $rowNumber, (float) ($item['count_of_replies'] ?? 0)));
        $row->appendChild($this->createNumberCell($sheet, 'E', $rowNumber, (float) ($item['count_of_rejects'] ?? 0)));
        $row->appendChild($this->createNumberCell($sheet, 'F', $rowNumber, (float) ($item['count_of_senders'] ?? 0)));

        return $row;
    }

    private function createSharedStringCell(
        DOMDocument $sheet,
        DOMDocument $sharedStrings,
        array &$sharedStringMap,
        string $column,
        int $rowNumber,
        string $value,
        string $style = '1'
    ): DOMElement {
        $cell = $sheet->createElementNS(self::SPREADSHEET_NS, 'c');
        $cell->setAttribute('r', "{$column}{$rowNumber}");
        $cell->setAttribute('s', $style);
        $cell->setAttribute('t', 's');

        $valueElement = $sheet->createElementNS(self::SPREADSHEET_NS, 'v');
        $valueElement->appendChild($sheet->createTextNode((string) $this->sharedStringIndex(
            $sharedStrings,
            $sharedStringMap,
            $value
        )));
        $cell->appendChild($valueElement);

        return $cell;
    }

    private function createNumberCell(
        DOMDocument $sheet,
        string $column,
        int $rowNumber,
        float $value
    ): DOMElement {
        $cell = $sheet->createElementNS(self::SPREADSHEET_NS, 'c');
        $cell->setAttribute('r', "{$column}{$rowNumber}");
        $cell->setAttribute('s', '4');

        $valueElement = $sheet->createElementNS(self::SPREADSHEET_NS, 'v');
        $valueElement->appendChild($sheet->createTextNode((string) $value));
        $cell->appendChild($valueElement);

        return $cell;
    }

    private function sharedStringIndex(DOMDocument $sharedStrings, array &$sharedStringMap, string $value): int
    {
        $root = $sharedStrings->documentElement;
        $count = (int) ($root->getAttribute('count') ?: '0');
        $root->setAttribute('count', (string) ($count + 1));

        if (array_key_exists($value, $sharedStringMap)) {
            return $sharedStringMap[$value];
        }

        $index = $root->getElementsByTagNameNS(self::SPREADSHEET_NS, 'si')->length;
        $sharedStringMap[$value] = $index;

        $si = $sharedStrings->createElementNS(self::SPREADSHEET_NS, 'si');
        $text = $sharedStrings->createElementNS(self::SPREADSHEET_NS, 't');

        if ($value !== trim($value)) {
            $text->setAttribute('xml:space', 'preserve');
        }

        $text->appendChild($sharedStrings->createTextNode($value));
        $si->appendChild($text);
        $root->appendChild($si);
        $root->setAttribute('uniqueCount', (string) count($sharedStringMap));

        return $index;
    }

    private function buildSharedStringMap(DOMDocument $sharedStrings): array
    {
        $map = [];
        $items = $sharedStrings->getElementsByTagNameNS(self::SPREADSHEET_NS, 'si');

        foreach ($items as $index => $item) {
            $map[$item->textContent] = $index;
        }

        return $map;
    }

    private function nextRowNumber(DOMElement $sheetData): int
    {
        $max = 0;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $max = max($max, (int) $row->getAttribute('r'));
        }

        return $max + 1;
    }

    private function updateDimension(DOMDocument $sheet, int $lastRowNumber): void
    {
        $dimension = $this->firstElementByName($sheet, 'dimension', false);

        if ($dimension === null) {
            $dimension = $sheet->createElementNS(self::SPREADSHEET_NS, 'dimension');
            $worksheet = $sheet->documentElement;

            if ($worksheet->firstChild instanceof DOMNode) {
                $worksheet->insertBefore($dimension, $worksheet->firstChild);
            } else {
                $worksheet->appendChild($dimension);
            }
        }

        $dimension->setAttribute('ref', "A1:F{$lastRowNumber}");
    }

    private function loadXml(string $xml): DOMDocument
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = false;
        $document->formatOutput = false;

        if (!$document->loadXML($xml)) {
            throw new RuntimeException('Cannot parse XLSX XML.');
        }

        return $document;
    }

    private function firstElementByName(DOMDocument|DOMElement $node, string $name, bool $required = true): ?DOMElement
    {
        $elements = $node->getElementsByTagNameNS(self::SPREADSHEET_NS, $name);
        $element = $elements->item(0);

        if ($element instanceof DOMElement) {
            return $element;
        }

        if ($required) {
            throw new RuntimeException("XLSX XML element not found: {$name}");
        }

        return null;
    }
}
