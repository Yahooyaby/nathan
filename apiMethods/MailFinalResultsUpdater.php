<?php

declare(strict_types=1);

final class MailFinalResultsUpdater
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function update(string $filePath, array $updates): int
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("XLSX file not found: {$filePath}");
        }

        $updatesByEmail = $this->updatesByEmail($updates);

        if ($updatesByEmail === []) {
            return 0;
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
            $headers = $this->headers($sheetData, $sharedStrings);

            foreach (['email', 'Результат рассылки', 'В blacklist'] as $header) {
                if (!isset($headers[$header])) {
                    throw new RuntimeException("Column {$header} not found in mail results table.");
                }
            }

            $updated = $this->updateRows(
                $sheet,
                $sheetData,
                $sharedStrings,
                $sharedStringMap,
                $headers,
                $updatesByEmail
            );

            if ($updated > 0) {
                $zip->addFromString(self::SHEET_PATH, $sheet->saveXML());
                $zip->addFromString(self::SHARED_STRINGS_PATH, $sharedStrings->saveXML());
            }

            return $updated;
        } finally {
            $zip->close();
        }
    }

    private function updatesByEmail(array $updates): array
    {
        $byEmail = [];

        foreach ($updates as $update) {
            if (!is_array($update) || empty($update['email'])) {
                continue;
            }

            $byEmail[strtolower((string) $update['email'])] = $update;
        }

        return $byEmail;
    }

    private function updateRows(
        DOMDocument $sheet,
        DOMElement $sheetData,
        DOMDocument $sharedStrings,
        array &$sharedStringMap,
        array $headers,
        array $updatesByEmail
    ): int {
        $updated = 0;
        $rows = iterator_to_array($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row'));

        usort($rows, static function (DOMElement $left, DOMElement $right): int {
            return (int) $right->getAttribute('r') <=> (int) $left->getAttribute('r');
        });

        foreach ($rows as $row) {
            $rowNumber = (int) $row->getAttribute('r');

            if ($rowNumber <= 1) {
                continue;
            }

            $email = strtolower($this->cellValue($row, $headers['email'], $sharedStrings));

            if (!isset($updatesByEmail[$email])) {
                continue;
            }

            $update = $updatesByEmail[$email];

            $this->setTextCell(
                $sheet,
                $row,
                $headers['Результат рассылки'],
                $rowNumber,
                (string) ($update['finalResult'] ?? ''),
                $sharedStrings,
                $sharedStringMap
            );

            $this->setBlacklistCell(
                $sheet,
                $row,
                $headers['В blacklist'],
                $rowNumber,
                $update['blacklist'] ?? ''
            );

            $updated++;
            unset($updatesByEmail[$email]);

            if ($updatesByEmail === []) {
                break;
            }
        }

        return $updated;
    }

    private function setTextCell(
        DOMDocument $sheet,
        DOMElement $row,
        string $column,
        int $rowNumber,
        string $value,
        DOMDocument $sharedStrings,
        array &$sharedStringMap
    ): void {
        $cell = $this->cell($row, $column);

        if ($cell === null) {
            $cell = $this->createCell($sheet, $column, $rowNumber);
            $row->appendChild($cell);
        }

        $cell->setAttribute('s', '1');
        $cell->setAttribute('t', 's');
        $this->replaceCellValue($sheet, $cell, (string) $this->sharedStringIndex(
            $sharedStrings,
            $sharedStringMap,
            $value
        ));
    }

    private function setBlacklistCell(
        DOMDocument $sheet,
        DOMElement $row,
        string $column,
        int $rowNumber,
        mixed $value
    ): void {
        $cell = $this->cell($row, $column);

        if ($cell === null) {
            $cell = $this->createCell($sheet, $column, $rowNumber);
            $row->appendChild($cell);
        }

        if (is_bool($value)) {
            $cell->setAttribute('s', '2');
            $cell->setAttribute('t', 'b');
            $this->replaceCellValue($sheet, $cell, $value ? '1' : '0');
            return;
        }

        $cell->setAttribute('s', '1');
        $cell->setAttribute('t', 'str');
        $this->replaceCellValue($sheet, $cell, (string) $value);
    }

    private function createCell(DOMDocument $sheet, string $column, int $rowNumber): DOMElement
    {
        $cell = $sheet->createElementNS(self::SPREADSHEET_NS, 'c');
        $cell->setAttribute('r', "{$column}{$rowNumber}");

        return $cell;
    }

    private function replaceCellValue(DOMDocument $sheet, DOMElement $cell, string $value): void
    {
        while ($cell->firstChild !== null) {
            $cell->removeChild($cell->firstChild);
        }

        $valueElement = $sheet->createElementNS(self::SPREADSHEET_NS, 'v');
        $valueElement->appendChild($sheet->createTextNode($value));
        $cell->appendChild($valueElement);
    }

    private function headers(DOMElement $sheetData, DOMDocument $sharedStrings): array
    {
        $headers = [];

        foreach ($this->headerRow($sheetData)->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            $headers[trim($this->cellText($cell, $sharedStrings))] = $this->cellColumn($cell);
        }

        return $headers;
    }

    private function headerRow(DOMElement $sheetData): DOMElement
    {
        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            if ($row->getAttribute('r') === '1') {
                return $row;
            }
        }

        throw new RuntimeException('Header row not found in mail results table.');
    }

    private function cellValue(DOMElement $row, string $column, DOMDocument $sharedStrings): string
    {
        $cell = $this->cell($row, $column);

        return $cell === null ? '' : $this->cellText($cell, $sharedStrings);
    }

    private function cellText(DOMElement $cell, DOMDocument $sharedStrings): string
    {
        $value = $cell->getElementsByTagNameNS(self::SPREADSHEET_NS, 'v')->item(0);

        if (!$value instanceof DOMElement) {
            return '';
        }

        if ($cell->getAttribute('t') === 's') {
            $index = (int) $value->textContent;
            $item = $sharedStrings->getElementsByTagNameNS(self::SPREADSHEET_NS, 'si')->item($index);

            return $item instanceof DOMElement ? $item->textContent : '';
        }

        return $value->textContent;
    }

    private function cell(DOMElement $row, string $column): ?DOMElement
    {
        foreach ($row->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            if ($this->cellColumn($cell) === $column) {
                return $cell;
            }
        }

        return null;
    }

    private function cellColumn(DOMElement $cell): string
    {
        return preg_replace('/\d+/', '', $cell->getAttribute('r')) ?? '';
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
