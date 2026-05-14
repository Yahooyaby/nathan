<?php

declare(strict_types=1);

final class RecieverStatusUpdater
{
    private const SHEET_PATH = 'xl/worksheets/sheet1.xml';
    private const SHARED_STRINGS_PATH = 'xl/sharedStrings.xml';
    private const SPREADSHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private ?string $logPath = null;
    private array $report = [];

    public function markSent(string $filePath, array $messages, ?string $logPath = null): int
    {
        $this->logPath = $logPath;
        $this->report = [
            'file' => $filePath,
            'requested' => 0,
            'matched' => [],
            'missing' => [],
            'headers' => [],
        ];
        $this->log('request started', [
            'file' => $filePath,
            'items_count' => count($messages),
        ]);

        if (!is_file($filePath)) {
            $this->log('xlsx file not found');
            throw new RuntimeException("XLSX file not found: {$filePath}");
        }

        $sentRecievers = $this->sentRecievers($messages);
        $this->report['requested'] = count($sentRecievers);
        $this->log('emails extracted from request', [
            'count' => count($sentRecievers),
            'emails_sample' => array_slice(array_keys($sentRecievers), 0, 50),
        ]);

        if ($sentRecievers === []) {
            $this->log('no sent receiver emails in request');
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
            $sharedStringMap = $this->buildSharedStringMap($sharedStrings);
            $sheetData = $this->firstElementByName($sheet, 'sheetData');
            $headers = $this->headers($sheetData, $sharedStrings);
            $this->report['headers'] = $headers;
            $this->log('headers found', [
                'headers' => $headers,
            ]);

            if (!isset($headers['email'])) {
                $this->log('email column not found');
                throw new RuntimeException('Column email not found in recievers table.');
            }

            $statusColumn = $headers['status'] ?? $this->appendStatusHeader(
                $sheet,
                $sharedStrings,
                $sharedStringMap,
                $sheetData
            );

            $sentIndex = $this->sharedStringIndex($sharedStrings, $sharedStringMap, 'sent');
            $updated = $this->updateRows(
                $sheet,
                $sheetData,
                $sharedStrings,
                $headers['email'],
                $statusColumn,
                $sentRecievers,
                $sentIndex
            );
            $this->report['missing'] = array_keys($sentRecievers);
            $this->log('request finished', [
                'updated' => $updated,
                'matched' => $this->report['matched'],
                'missing_sample' => array_slice($this->report['missing'], 0, 50),
            ]);

            if ($updated > 0) {
                $this->updateDimension($sheet, $statusColumn, $this->lastRowNumber($sheetData));
                $zip->addFromString(self::SHEET_PATH, $sheet->saveXML());
                $zip->addFromString(self::SHARED_STRINGS_PATH, $sharedStrings->saveXML());
            }

            return $updated;
        } finally {
            $zip->close();
        }
    }

    public function report(): array
    {
        return $this->report;
    }

    private function sentRecievers(array $messages): array
    {
        $recievers = [];

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }

            if (isset($message['json']) && is_array($message['json'])) {
                $message = $message['json'];
            }

            if (strtolower((string) ($message['status'] ?? '')) !== 'sent') {
                continue;
            }

            $email = strtolower(trim((string) ($message['email'] ?? '')));

            if ($email !== '') {
                $recievers[$email] = true;
            }
        }

        return $recievers;
    }

    private function updateRows(
        DOMDocument $sheet,
        DOMElement $sheetData,
        DOMDocument $sharedStrings,
        string $emailColumn,
        string $statusColumn,
        array &$sentRecievers,
        int $sentIndex
    ): int {
        $updated = 0;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $rowNumber = (int) $row->getAttribute('r');

            if ($rowNumber <= 1) {
                continue;
            }

            $email = strtolower(trim($this->cellValue($row, $emailColumn, $sharedStrings)));

            if (!isset($sentRecievers[$email])) {
                continue;
            }

            $cell = $this->cell($row, $statusColumn);

            if ($cell === null) {
                $cell = $this->createCell($sheet, $statusColumn, $rowNumber);
                $row->appendChild($cell);
            }

            $this->setSharedStringCellValue($sheet, $cell, $sentIndex);
            $this->report['matched'][] = $email;
            $updated++;
            unset($sentRecievers[$email]);
        }

        return $updated;
    }

    private function appendStatusHeader(
        DOMDocument $sheet,
        DOMDocument $sharedStrings,
        array &$sharedStringMap,
        DOMElement $sheetData
    ): string {
        $headerRow = $this->headerRow($sheetData);
        $lastColumn = 'A';

        foreach ($headerRow->getElementsByTagNameNS(self::SPREADSHEET_NS, 'c') as $cell) {
            $lastColumn = $this->cellColumn($cell);
        }

        $statusColumn = $this->nextColumn($lastColumn);
        $statusIndex = $this->sharedStringIndex($sharedStrings, $sharedStringMap, 'status');
        $cell = $this->createCell($sheet, $statusColumn, 1);
        $this->setSharedStringCellValue($sheet, $cell, $statusIndex);
        $headerRow->appendChild($cell);

        return $statusColumn;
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

        throw new RuntimeException('Header row not found in recievers table.');
    }

    private function createCell(DOMDocument $sheet, string $column, int $rowNumber): DOMElement
    {
        $cell = $sheet->createElementNS(self::SPREADSHEET_NS, 'c');
        $cell->setAttribute('r', "{$column}{$rowNumber}");
        $cell->setAttribute('s', '1');
        $cell->setAttribute('t', 's');

        return $cell;
    }

    private function setSharedStringCellValue(DOMDocument $sheet, DOMElement $cell, int $sharedStringIndex): void
    {
        $cell->setAttribute('s', '1');
        $cell->setAttribute('t', 's');

        while ($cell->firstChild !== null) {
            $cell->removeChild($cell->firstChild);
        }

        $valueElement = $sheet->createElementNS(self::SPREADSHEET_NS, 'v');
        $valueElement->appendChild($sheet->createTextNode((string) $sharedStringIndex));
        $cell->appendChild($valueElement);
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

    private function nextColumn(string $column): string
    {
        $number = 0;

        foreach (str_split($column) as $char) {
            $number = $number * 26 + (ord($char) - 64);
        }

        $number++;
        $next = '';

        while ($number > 0) {
            $number--;
            $next = chr($number % 26 + 65) . $next;
            $number = intdiv($number, 26);
        }

        return $next;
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

    private function lastRowNumber(DOMElement $sheetData): int
    {
        $max = 1;

        foreach ($sheetData->getElementsByTagNameNS(self::SPREADSHEET_NS, 'row') as $row) {
            $max = max($max, (int) $row->getAttribute('r'));
        }

        return $max;
    }

    private function updateDimension(DOMDocument $sheet, string $lastColumn, int $lastRowNumber): void
    {
        $dimension = $this->firstElementByName($sheet, 'dimension', false);

        if ($dimension === null) {
            return;
        }

        $dimension->setAttribute('ref', "A1:{$lastColumn}{$lastRowNumber}");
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
}
