<?php

declare(strict_types=1);

final class ReceiverDomainDistributor
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function distribute(string $filePath): array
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
            $sheetData = $this->firstElementByName($sheet, 'sheetData');
            $headers = $this->headers($sheetData, $sharedStrings);

            if (!isset($headers['email'])) {
                return [
                    'saved' => false,
                    'skipped' => true,
                    'reason' => 'Column email not found in receivers table.',
                    'receivers' => 0,
                    'domains' => [],
                    'adjacent_same_domain_pairs' => 0,
                ];
            }

            $rows = $this->receiverRows($sheetData, $sharedStrings, $headers['email']);
            $orderedRows = $this->distributeRows($rows);

            if ($this->sameOrder($rows, $orderedRows)) {
                return $this->result($rows, false);
            }

            $this->replaceRows($sheetData, $orderedRows);
            $this->renumberRows($orderedRows, 2);
            $this->updateDimension($sheet, $sheetData);
            $zip->addFromString(self::SHEET_PATH, $sheet->saveXML());

            return $this->result($orderedRows, true);
        } finally {
            $zip->close();
        }
    }

    private function receiverRows(DOMElement $sheetData, DOMDocument $sharedStrings, string $emailColumn): array
    {
        $rows = [];

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $rowNumber = (int) $row->getAttribute('r');

            if ($rowNumber <= 1) {
                continue;
            }

            $email = strtolower(trim($this->cellValue($row, $emailColumn, $sharedStrings)));

            if ($email === '') {
                continue;
            }

            $rows[] = [
                'row' => $row,
                'email' => $email,
                'domain' => $this->domainFromEmail($email),
                'original_row' => $rowNumber,
            ];
        }

        return $rows;
    }

    private function distributeRows(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[$row['domain']][] = $row;
        }

        $ordered = [];
        $previousDomain = null;

        while ($groups !== []) {
            uasort($groups, static function (array $left, array $right): int {
                return count($right) <=> count($left);
            });

            $selectedDomain = null;

            foreach ($groups as $domain => $groupRows) {
                if ($domain !== $previousDomain || count($groups) === 1) {
                    $selectedDomain = $domain;
                    break;
                }
            }

            if ($selectedDomain === null) {
                $selectedDomain = array_key_first($groups);
            }

            $ordered[] = array_shift($groups[$selectedDomain]);
            $previousDomain = $selectedDomain;

            if ($groups[$selectedDomain] === []) {
                unset($groups[$selectedDomain]);
            }
        }

        return $ordered;
    }

    private function replaceRows(DOMElement $sheetData, array $orderedRows): void
    {
        $rows = iterator_to_array($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row'));

        foreach ($rows as $row) {
            if ((int) $row->getAttribute('r') > 1) {
                $sheetData->removeChild($row);
            }
        }

        foreach ($orderedRows as $row) {
            $sheetData->appendChild($row['row']);
        }
    }

    private function renumberRows(array $rows, int $firstRowNumber): void
    {
        $rowNumber = $firstRowNumber;

        foreach ($rows as $rowInfo) {
            /** @var DOMElement $row */
            $row = $rowInfo['row'];
            $row->setAttribute('r', (string) $rowNumber);

            foreach ($row->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
                $cell->setAttribute('r', $this->cellColumn($cell) . $rowNumber);
            }

            $rowNumber++;
        }
    }

    private function result(array $rows, bool $saved): array
    {
        $domains = [];
        $previousDomain = null;
        $adjacentSameDomainPairs = 0;

        foreach ($rows as $row) {
            $domains[$row['domain']] = ($domains[$row['domain']] ?? 0) + 1;

            if ($previousDomain === $row['domain']) {
                $adjacentSameDomainPairs++;
            }

            $previousDomain = $row['domain'];
        }

        arsort($domains);

        return [
            'saved' => $saved,
            'receivers' => count($rows),
            'domains' => $domains,
            'adjacent_same_domain_pairs' => $adjacentSameDomainPairs,
        ];
    }

    private function sameOrder(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $index => $row) {
            if ($row['original_row'] !== $right[$index]['original_row']) {
                return false;
            }
        }

        return true;
    }

    private function headers(DOMElement $sheetData, DOMDocument $sharedStrings): array
    {
        $headers = [];

        foreach ($this->headerRow($sheetData)->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            $headers[strtolower(trim($this->cellText($cell, $sharedStrings)))] = $this->cellColumn($cell);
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

        throw new RuntimeException('Header row not found in receivers table.');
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

    private function domainFromEmail(string $email): string
    {
        $atPosition = strrpos($email, '@');

        if ($atPosition === false) {
            return '';
        }

        return strtolower(trim(substr($email, $atPosition + 1)));
    }

    private function updateDimension(DOMDocument $sheet, DOMElement $sheetData): void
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

        $dimension->setAttribute('ref', 'A1:' . $this->lastCellReference($sheetData));
    }

    private function lastCellReference(DOMElement $sheetData): string
    {
        $lastColumn = 'A';
        $lastRowNumber = 1;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $lastRowNumber = max($lastRowNumber, (int) $row->getAttribute('r'));

            foreach ($row->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
                if ($this->columnNumber($this->cellColumn($cell)) > $this->columnNumber($lastColumn)) {
                    $lastColumn = $this->cellColumn($cell);
                }
            }
        }

        return "{$lastColumn}{$lastRowNumber}";
    }

    private function columnNumber(string $column): int
    {
        $number = 0;

        foreach (str_split($column) as $char) {
            $number = $number * 26 + (ord($char) - 64);
        }

        return $number;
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
