<?php

declare(strict_types=1);

final class SenderAccountsReader
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function read(string $filePath): array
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

            foreach (['email', 'password', 'host'] as $header) {
                if (!isset($headers[$header])) {
                    throw new RuntimeException("Column {$header} not found in senders table.");
                }
            }

            return $this->accounts($sheetData, $sharedStrings, $headers);
        } finally {
            $zip->close();
        }
    }

    private function accounts(DOMElement $sheetData, DOMDocument $sharedStrings, array $headers): array
    {
        $accounts = [];

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $rowNumber = (int) $row->getAttribute('r');

            if ($rowNumber <= 1) {
                continue;
            }

            $email = strtolower(trim($this->cellValue($row, $headers['email'], $sharedStrings)));
            $password = trim($this->cellValue($row, $headers['password'], $sharedStrings));
            $host = trim($this->cellValue($row, $headers['host'], $sharedStrings));
            $port = isset($headers['port']) ? (int) $this->cellValue($row, $headers['port'], $sharedStrings) : 0;

            if ($email === '' || $password === '' || $host === '') {
                continue;
            }

            $accounts[] = [
                'email' => $email,
                'password' => $password,
                'host' => $host,
                'port' => $port,
            ];
        }

        return $accounts;
    }

    private function headers(DOMElement $sheetData, DOMDocument $sharedStrings): array
    {
        $firstRow = null;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $firstRow = $row;
            break;
        }

        if (!$firstRow instanceof DOMElement) {
            throw new RuntimeException('Header row not found in senders table.');
        }

        $headers = [];

        foreach ($firstRow->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            $headers[trim($this->cellText($cell, $sharedStrings))] = $this->cellColumn($cell);
        }

        return $headers;
    }

    private function cellValue(DOMElement $row, string $column, DOMDocument $sharedStrings): string
    {
        foreach ($row->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            if ($this->cellColumn($cell) === $column) {
                return $this->cellText($cell, $sharedStrings);
            }
        }

        return '';
    }

    private function cellText(DOMElement $cell, DOMDocument $sharedStrings): string
    {
        $value = $cell->getElementsByTagNameNS(self::SPREADSHEET_NS, 'v')->item(0);

        if (!$value instanceof DOMElement) {
            return '';
        }

        if ($cell->getAttribute('t') === 's') {
            $item = $sharedStrings->getElementsByTagNameNS(self::SPREADSHEET_NS, 'si')->item((int) $value->textContent);
            return $item instanceof DOMElement ? $item->textContent : '';
        }

        return $value->textContent;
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
