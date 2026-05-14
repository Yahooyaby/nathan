<?php

declare(strict_types=1);

require_once __DIR__ . '/apiMethods/EmailSendException.php';
require_once __DIR__ . '/apiMethods/EmailSender.php';
require_once __DIR__ . '/apiMethods/MailFinalResultsUpdater.php';
require_once __DIR__ . '/apiMethods/MailResultsWriter.php';
require_once __DIR__ . '/apiMethods/MonthStatsWriter.php';
require_once __DIR__ . '/apiMethods/ReceiverBlacklistUpdater.php';
require_once __DIR__ . '/apiMethods/ReceiverDomainDistributor.php';
require_once __DIR__ . '/apiMethods/RecieverStatusUpdater.php';
require_once __DIR__ . '/apiMethods/StatisticsWriter.php';

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !($action === 'distributeReceivers' && $_SERVER['REQUEST_METHOD'] === 'GET')) {
    respond(405, [
        'success' => false,
        'error' => 'Only POST requests are allowed, except GET distributeReceivers.',
    ]);
}

$payload = $action === 'distributeReceivers' ? optionalRequestPayload() : requestPayload();

try {
    if ($action === 'distributeReceivers' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        distributeReceiversEndpoint($payload);
    }

    if ($action === 'sendMail') {
        sendMailEndpoint($payload);
    }

    if ($action === 'saveMailResults') {
        saveMailResultsEndpoint($payload);
    }

    if ($action === 'updateRecieversStatus' || $action === 'updateReceiversStatus' || $action === 'updateSendersStatus') {
        updateRecieversStatusEndpoint($payload);
    }

    if ($action === 'updateMailFinalResults') {
        updateMailFinalResultsEndpoint($payload);
    }

    if ($action === 'blacklistReceivers') {
        blacklistReceiversEndpoint($payload);
    }

    if ($action === 'distributeReceivers') {
        distributeReceiversEndpoint($payload);
    }

    if ($action === 'saveStatistics') {
        saveStatisticsEndpoint($payload);
    }

    if ($action === 'saveMonthStats') {
        saveMonthStatsEndpoint($payload);
    }
} catch (Throwable $exception) {
    respond(500, [
        'success' => false,
        'action' => $action,
        'error' => $exception->getMessage(),
        'exception' => get_class($exception),
        'file' => basename($exception->getFile()),
        'line' => $exception->getLine(),
    ]);
}

respond(404, [
    'success' => false,
    'error' => 'Unknown action.',
]);

function sendMailEndpoint(array $payload): never
{
    $results = [];
    $emailSender = new EmailSender();

    foreach ($payload as $message) {
        if (!is_array($message)) {
            $results[] = resultWithStatus([], 'not sent', 'Message item must be an object.');
            continue;
        }

        $validationError = validateMessage($message);
        if ($validationError !== null) {
            $results[] = resultWithStatus($message, 'not sent', $validationError);
            continue;
        }

        try {
            $emailSender->send(
                $message['smtp'],
                (string) $message['email'],
                (string) $message['subject'],
                (string) $message['text']
            );

            $results[] = resultWithStatus($message, 'sent');
        } catch (EmailSendException $exception) {
            $results[] = resultWithStatus($message, 'not sent', $exception->getMessage(), $exception->details());
        } catch (Throwable $exception) {
            $results[] = resultWithStatus($message, 'not sent', $exception->getMessage(), errorDetails($message));
        }
    }

    $sent = count(array_filter($results, static fn (array $result): bool => $result['status'] === 'sent'));
    $failed = count($results) - $sent;

    respond($failed === 0 ? 200 : ($sent > 0 ? 207 : 422), $results);
}

function saveMailResultsEndpoint(array $payload): never
{
    $writer = new MailResultsWriter();
    $added = $writer->append(__DIR__ . '/xlsx/sendResults.xlsx', $payload);

    respond(200, [
        'success' => true,
        'added' => $added,
    ]);
}

function updateRecieversStatusEndpoint(array $payload): never
{
    $updater = new RecieverStatusUpdater();
    $updated = $updater->markSent(
        __DIR__ . '/xlsx/recievers.xlsx',
        $payload,
        __DIR__ . '/update-recievers-status.log'
    );

    respond(200, [
        'success' => true,
        'updated' => $updated,
        'report' => $updater->report(),
        'body' => $payload,
    ]);
}

function updateMailFinalResultsEndpoint(array $payload): never
{
    $updater = new MailFinalResultsUpdater();
    $updated = $updater->update(__DIR__ . '/xlsx/sendResults.xlsx', $payload);

    respond(200, [
        'success' => true,
        'updated' => $updated,
    ]);
}

function blacklistReceiversEndpoint(array $payload): never
{
    $updater = new ReceiverBlacklistUpdater();
    $updated = $updater->blacklist(
        __DIR__ . '/xlsx/recievers.xlsx',
        $payload,
        __DIR__ . '/blacklist-receivers.log'
    );

    respond(200, [
        'success' => true,
        'updated' => $updated,
    ]);
}

function distributeReceiversEndpoint(array $payload): never
{
    $distributor = new ReceiverDomainDistributor();
    $result = $distributor->distribute(__DIR__ . '/xlsx/recievers.xlsx');

    respond(200, [
        'success' => true,
        'result' => $result,
    ]);
}

function saveStatisticsEndpoint(array $payload): never
{
    $writer = new StatisticsWriter();
    $writer->append(__DIR__ . '/xlsx/statistics.xlsx', $payload);

    respond(200, $payload);
}

function saveMonthStatsEndpoint(array $payload): never
{
    $filePath = __DIR__ . '/xlsx/monthStats.xlsx';
    $logPath = __DIR__ . '/month-stats.log';

    writeEndpointLog($logPath, 'saveMonthStats started', [
        'payload' => $payload,
        'file' => $filePath,
        'file_exists' => is_file($filePath),
        'file_size' => is_file($filePath) ? filesize($filePath) : null,
        'rows_before' => xlsxRowCount($filePath),
    ]);

    $writer = new MonthStatsWriter();

    try {
        $added = $writer->append($filePath, $payload);
    } catch (Throwable $exception) {
        writeEndpointLog($logPath, 'saveMonthStats failed', [
            'error' => $exception->getMessage(),
            'exception' => get_class($exception),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
        ]);

        throw $exception;
    }

    clearstatcache(true, $filePath);
    writeEndpointLog($logPath, 'saveMonthStats finished', [
        'added' => $added,
        'file_size' => is_file($filePath) ? filesize($filePath) : null,
        'rows_after' => xlsxRowCount($filePath),
    ]);

    respond(200, [
        'success' => true,
        'added' => $added,
        'body' => $payload,
    ]);
}

function requestPayload(): array
{
    $rawBody = file_get_contents('php://input');
    $payload = json_decode($rawBody === false ? '' : $rawBody, true);

    if (!is_array($payload) || array_is_list($payload) === false) {
        respond(400, [
            'success' => false,
            'error' => 'Request body must be a JSON array.',
        ]);
    }

    return $payload;
}

function optionalRequestPayload(): array
{
    $rawBody = file_get_contents('php://input');

    if ($rawBody === false || trim($rawBody) === '') {
        return [];
    }

    $payload = json_decode($rawBody, true);

    if (!is_array($payload) || array_is_list($payload) === false) {
        respond(400, [
            'success' => false,
            'error' => 'Request body must be an empty body or a JSON array.',
        ]);
    }

    return $payload;
}

function validateMessage(array $message): ?string
{
    foreach (['email', 'subject', 'text', 'smtp'] as $field) {
        if (!array_key_exists($field, $message)) {
            return "Missing required field: {$field}.";
        }
    }

    if (!filter_var($message['email'], FILTER_VALIDATE_EMAIL)) {
        return 'Invalid recipient email.';
    }

    if (!is_array($message['smtp'])) {
        return 'Field smtp must be an object.';
    }

    foreach (['host', 'port', 'user', 'pass', 'from'] as $field) {
        if (!array_key_exists($field, $message['smtp']) || $message['smtp'][$field] === '') {
            return "Missing required SMTP field: {$field}.";
        }
    }

    if (!filter_var($message['smtp']['from'], FILTER_VALIDATE_EMAIL)) {
        return 'Invalid SMTP from email.';
    }

    if (!is_numeric($message['smtp']['port'])) {
        return 'SMTP port must be numeric.';
    }

    return null;
}

function resultWithStatus(array $message, string $status, ?string $error = null, ?array $errorDetails = null): array
{
    $message['status'] = $status;

    if ($error !== null) {
        $message['error'] = $error;
    }

    if ($errorDetails !== null) {
        $message['errorDetails'] = $errorDetails;
    }

    return $message;
}

function errorDetails(array $message): array
{
    return [
        'recipient' => (string) ($message['email'] ?? ''),
        'smtp_from' => (string) ($message['smtp']['from'] ?? ''),
        'smtp_user' => (string) ($message['smtp']['user'] ?? ''),
        'smtp_host' => (string) ($message['smtp']['host'] ?? ''),
        'smtp_port' => (int) ($message['smtp']['port'] ?? 0),
    ];
}

function writeEndpointLog(string $path, string $message, array $context = []): void
{
    file_put_contents(
        $path,
        json_encode([
            'time' => date('Y-m-d H:i:s'),
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function xlsxRowCount(string $filePath): array
{
    if (!is_file($filePath)) {
        return [
            'ok' => false,
            'error' => 'file not found',
        ];
    }

    $zip = new ZipArchive();

    if ($zip->open($filePath) !== true) {
        return [
            'ok' => false,
            'error' => 'cannot open xlsx archive',
        ];
    }

    try {
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');

        if ($sheetXml === false) {
            return [
                'ok' => false,
                'error' => 'sheet1.xml not found',
            ];
        }

        $sheet = new DOMDocument();

        if (!$sheet->loadXML($sheetXml)) {
            return [
                'ok' => false,
                'error' => 'cannot parse sheet xml',
            ];
        }

        $rows = $sheet->getElementsByTagNameNS(
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            'row'
        );

        return [
            'ok' => true,
            'count' => $rows->length,
            'last_row' => $rows->length > 0 ? $rows->item($rows->length - 1)?->getAttribute('r') : null,
        ];
    } finally {
        $zip->close();
    }
}

function respond(int $statusCode, mixed $data): never
{
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
