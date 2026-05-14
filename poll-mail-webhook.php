<?php

declare(strict_types=1);

require_once __DIR__ . '/apiMethods/SenderAccountsReader.php';
require_once __DIR__ . '/apiMethods/ImapReplyPoller.php';
require_once __DIR__ . '/apiMethods/N8nWebhookClient.php';

$config = require __DIR__ . '/config/mail-webhook.php';
$dryRun = in_array('--dry-run', $argv ?? [], true);

if ($dryRun) {
    $config['imap']['mark_seen'] = false;
}

ensureDirectory(dirname((string) $config['state_file']));
ensureDirectory(dirname((string) $config['log_file']));

$lockHandle = fopen((string) $config['lock_file'], 'c');
if ($lockHandle === false) {
    throw new RuntimeException('Cannot open lock file.');
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo json_encode([
        'skipped' => true,
        'reason' => 'previous run is still active',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit;
}

$state = readJsonFile((string) $config['state_file']);
$accounts = (new SenderAccountsReader())->read((string) $config['senders_xlsx']);
$poller = new ImapReplyPoller();
$client = new N8nWebhookClient();
$summary = [
    'accounts' => count($accounts),
    'messages' => 0,
    'sent_to_webhook' => 0,
    'errors' => 0,
];

foreach ($accounts as $account) {
    $email = (string) $account['email'];
    $lastUid = (int) ($state[$email]['last_uid'] ?? 0);

    try {
        $messages = $poller->fetchUnseen($account, (array) $config['imap'], $lastUid);
        $summary['messages'] += count($messages);

        foreach ($messages as $message) {
            if (!$dryRun) {
                $client->post(
                    (string) $config['n8n_webhook_url'],
                    $message,
                    (array) $config['n8n_headers'],
                    (bool) ($config['n8n_verify_ssl'] ?? true)
                );
                $summary['sent_to_webhook']++;
            }

            if (!$dryRun) {
                $state[$email] = [
                    'last_uid' => max((int) ($state[$email]['last_uid'] ?? 0), (int) $message['uid']),
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
            }
        }

        writeLog((string) $config['log_file'], 'account processed', [
            'email' => $email,
            'messages' => count($messages),
            'last_uid' => $state[$email]['last_uid'] ?? $lastUid,
            'dry_run' => $dryRun,
        ]);
    } catch (Throwable $exception) {
        $summary['errors']++;
        writeLog((string) $config['log_file'], 'account failed', [
            'email' => $email,
            'error' => $exception->getMessage(),
        ]);
    }
}

if (!$dryRun) {
    writeJsonFile((string) $config['state_file'], $state);
}

echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

function readJsonFile(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : [];
}

function writeJsonFile(string $path, array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    if ($json === false) {
        throw new RuntimeException('Cannot encode state file.');
    }

    file_put_contents($path, $json . PHP_EOL, LOCK_EX);
}

function writeLog(string $path, string $message, array $context = []): void
{
    file_put_contents(
        $path,
        json_encode([
            'time' => date('Y-m-d H:i:s'),
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function ensureDirectory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
        throw new RuntimeException("Cannot create directory: {$path}");
    }
}
