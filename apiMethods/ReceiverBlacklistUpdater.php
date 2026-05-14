<?php

declare(strict_types=1);

final class ReceiverBlacklistUpdater
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private ?string $logPath = null;

    public function blacklist(string $filePath, array $items, ?string $logPath = null): int
    {
        $this->logPath = $logPath;
        $this->log('request started', [
            'file' => $filePath,
            'items_count' => count($items),
            'raw_items' => $items,
        ]);

        if (!is_file($filePath)) {
            $this->log('xlsx file not found');
            throw new RuntimeException("XLSX file not found: {$filePath}");
        }

        $emails = $this->emails($items);
        $this->log('emails extracted from request', [
            'emails' => array_keys($emails),
        ]);

        if ($emails === []) {
            $this->log('no valid emails in request');
            return 0;
        }

        $zip = new ZipArchive();

        if ($zip->open($filePath) !== true) {
            $this->log('cannot open xlsx archive');
            throw new RuntimeException("Cannot open XLSX file: {$filePath}");
        }

        try {
            $sheetXml = $zip->getFromName(self::SHEET_PATH);
            $sharedStringsXml = $zip->getFromName(self::SHARED_STRINGS_PATH);

            if ($sheetXml === false || $sharedStringsXml === false) {
                $this->log('unsupported xlsx structure', [
                    'sheet_xml_found' => $sheetXml !== false,
                    'shared_strings_found' => $sharedStringsXml !== false,
                ]);
                throw new RuntimeException('XLSX file has unsupported structure.');
            }

            $sheet = $this->loadXml($sheetXml);
            $sharedStrings = $this->loadXml($sharedStringsXml);
            $sheetData = $this->firstElementByName($sheet, 'sheetData');
            $headers = $this->headers($sheetData, $sharedStrings);
            $this->log('headers found', [
                'headers' => $headers,
            ]);

            foreach (['email', 'is_blacklisted'] as $header) {
                if (!isset($headers[$header])) {
                    $this->log('required column not found', [
                        'missing_header' => $header,
                    ]);
                    throw new RuntimeException("Column {$header} not found in receivers table.");
                }
            }

            $updated = $this->updateRows(
                $sheet,
                $sheetData,
                $sharedStrings,
                $headers['email'],
                $headers['is_blacklisted'],
                $emails
            );

            if ($updated > 0) {
                $zip->addFromString(self::SHEET_PATH, $sheet->saveXML());
            }

            $this->log('request finished', [
                'updated' => $updated,
            ]);

            return $updated;
        } finally {
            $zip->close();
        }
    }

    private function emails(array $items): array
    {
        $emails = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $emailValue = $item['email'] ?? null;

            if ($emailValue === null && isset($item['json']) && is_array($item['json'])) {
                $emailValue = $item['json']['email'] ?? null;
            }

            if ($emailValue === null || $emailValue === '') {
                continue;
            }

            $email = strtolower(trim((string) $emailValue));

            if ($email !== '') {
                $emails[$email] = true;
            }
        }

        return $emails;
    }

    private function updateRows(
        DOMDocument $sheet,
        DOMElement $sheetData,
        DOMDocument $sharedStrings,
        string $emailColumn,
        string $blacklistColumn,
        array $emails
    ): int {
        $updated = 0;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $rowNumber = (int) $row->getAttribute('r');

            if ($rowNumber <= 1) {
                continue;
            }

            $email = strtolower(trim($this->cellValue($row, $emailColumn, $sharedStrings)));
            $this->log('receiver row checked', [
                'row' => $rowNumber,
                'email' => $email,
                'matched' => isset($emails[$email]),
            ]);

            if (!isset($emails[$email])) {
                continue;
            }

            $cell = $this->cell($row, $blacklistColumn);

            if ($cell === null) {
                $cell = $this->createCell($sheet, $blacklistColumn, $rowNumber);
                $row->appendChild($cell);
            }

            $this->setBooleanCell($sheet, $cell, true);
            $this->log('receiver blacklisted', [
                'row' => $rowNumber,
                'email' => $email,
                'cell' => "{$blacklistColumn}{$rowNumber}",
            ]);
            $updated++;
            unset($emails[$email]);

            if ($emails === []) {
                break;
            }
        }

        return $updated;
    }

    private function log(string $message, array $context = []): void
    {
        if ($this->logPath === null) {
            return;
        }

        $line = '[' . date('Y-m-d H:i:s') . '] ' . $message;

        if ($context !== []) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        file_put_contents($this->logPath, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private function createCell(DOMDocument $sheet, string $column, int $rowNumber): DOMElement
    {
        $cell = $sheet->createElementNS(self::SPREADSHEET_NS, 'c');
        $cell->setAttribute('r', "{$column}{$rowNumber}");

        return $cell;
    }

    private function setBooleanCell(DOMDocument $sheet, DOMElement $cell, bool $value): void
    {
        while ($cell->firstChild !== null) {
            $cell->removeChild($cell->firstChild);
        }

        $cell->setAttribute('s', '1');
        $cell->setAttribute('t', 'b');

        $valueElement = $sheet->createElementNS(self::SPREADSHEET_NS, 'v');
        $valueElement->appendChild($sheet->createTextNode($value ? '1' : '0'));
        $cell->appendChild($valueElement);
    }

    private function headers(DOMElement $sheetData, DOMDocument $sharedStrings): array
    {
        $headers = [];

        foreach ($this->headerRow($sheetData)->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            $headers[$this->headerKey($this->cellText($cell, $sharedStrings))] = $this->cellColumn($cell);
        }

        return $headers;
    }

    private function headerKey(string $value): string
    {
        return strtolower(trim($value));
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

    private function firstElementByName(DOMDocument|DOMElement $node, string $name): DOMElement
    {
        $element = $node->getElementsByTagNameNS(self::SPREADSHEET_NS, $name)->item(0);

        if (!$element instanceof DOMElement) {
            throw new RuntimeException("XLSX XML element not found: {$name}");
        }

        return $element;
    }
}
