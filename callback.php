<?php

declare(strict_types=1);

$data = json_decode(file_get_contents('php://input'), true);

// обязательный ответ ONLYOFFICE
$response = ['error' => 0];

logCallback('request', [
    'filename' => $_GET['filename'] ?? null,
    'base_mtime' => $_GET['base_mtime'] ?? null,
    'status' => is_array($data) ? ($data['status'] ?? null) : null,
    'has_url' => is_array($data) && !empty($data['url']),
]);

if (!$data) {
    logCallback('invalid_json');
    echo json_encode(['error' => 1]);
    exit;
}

// статус:
// 2 — сохранено
// 6 — force save
if (in_array($data['status'] ?? null, [2, 6], true)) {
    $fileName = basename($_GET['filename'] ?? '');

    if (!$fileName || !preg_match('/^[\p{L}\p{N}._ -]+$/u', $fileName)) {
        logCallback('invalid_filename', ['filename' => $_GET['filename'] ?? null]);
        echo json_encode(['error' => 1]);
        exit;
    }

    $fileUrl = $data['url'] ?? null;
    $filePath = __DIR__ . '/xlsx/' . $fileName;

    if (is_string($fileUrl) && $fileUrl !== '') {
        $baseMtime = isset($_GET['base_mtime']) && is_numeric($_GET['base_mtime']) ? (int) $_GET['base_mtime'] : null;
        $currentMtime = is_file($filePath) ? filemtime($filePath) : null;

        if ($baseMtime !== null && $currentMtime !== null && $currentMtime > $baseMtime) {
            logCallback('skip_stale_save_by_mtime', [
                'file' => $fileName,
                'base_mtime' => $baseMtime,
                'current_mtime' => $currentMtime,
            ]);
            header('Content-Type: application/json');
            echo json_encode($response);
            exit;
        }

        $file = file_get_contents($fileUrl);

        if ($file === false) {
            logCallback('download_failed', ['url' => $fileUrl]);
            echo json_encode(['error' => 1]);
            exit;
        }

        $currentRows = xlsxMaxRowFromFile($filePath);
        $incomingRows = xlsxMaxRowFromString($file);

        // Не даем старой открытой сессии OnlyOffice затереть файл,
        // который API уже успел дополнить новыми строками.
        if ($currentRows > 0 && $incomingRows > 0 && $incomingRows < $currentRows) {
            error_log(sprintf(
                'Skip stale ONLYOFFICE save for %s: incoming rows %d, current rows %d',
                $fileName,
                $incomingRows,
                $currentRows
            ));
            logCallback('skip_stale_save', [
                'file' => $fileName,
                'incoming_rows' => $incomingRows,
                'current_rows' => $currentRows,
            ]);
        } else {
            $bytes = file_put_contents($filePath, $file, LOCK_EX);
            logCallback('saved', [
                'file' => $fileName,
                'bytes' => $bytes,
                'incoming_rows' => $incomingRows,
                'current_rows_before_save' => $currentRows,
            ]);
        }
    }
}

header('Content-Type: application/json');
echo json_encode($response);

function logCallback(string $event, array $context = []): void
{
    $line = json_encode([
        'time' => date('c'),
        'event' => $event,
        'context' => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($line !== false) {
        file_put_contents(__DIR__ . '/onlyoffice-callback.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

function xlsxMaxRowFromFile(string $filePath): int
{
    if (!is_file($filePath)) {
        return 0;
    }

    return xlsxMaxRow($filePath);
}

function xlsxMaxRowFromString(string $contents): int
{
    $temporaryFile = tempnam(sys_get_temp_dir(), 'onlyoffice-xlsx-');

    if ($temporaryFile === false) {
        return 0;
    }

    try {
        file_put_contents($temporaryFile, $contents, LOCK_EX);

        return xlsxMaxRow($temporaryFile);
    } finally {
        @unlink($temporaryFile);
    }
}

function xlsxMaxRow(string $filePath): int
{
    $zip = new ZipArchive();

    if ($zip->open($filePath) !== true) {
        return 0;
    }

    try {
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');

        if ($sheetXml === false) {
            return 0;
        }

        preg_match_all('/<row\b[^>]*\br="(\d+)"/', $sheetXml, $matches);

        return $matches[1] === [] ? 0 : max(array_map('intval', $matches[1]));
    } finally {
        $zip->close();
    }
}
