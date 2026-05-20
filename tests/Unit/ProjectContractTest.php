<?php

declare(strict_types=1);

test('All PHP source files pass syntax checks', function (): void {
    $files = array_merge(
        glob(__DIR__ . '/../../*.php') ?: [],
        glob(__DIR__ . '/../../apiMethods/*.php') ?: [],
        glob(__DIR__ . '/../../config/*.php') ?: []
    );

    foreach ($files as $file) {
        $command = 'php -l ' . escapeshellarg($file);
        exec($command, $output, $code);

        assert_same(0, $code, "Syntax check failed for {$file}.");
    }
});

test('API exposes documented actions and keeps blacklist logging wired', function (): void {
    $api = (string) file_get_contents(__DIR__ . '/../../api.php');

    foreach ([
        'sendMail',
        'saveMailResults',
        'updateRecieversStatus',
        'updateReceiversStatus',
        'updateMailFinalResults',
        'blacklistReceivers',
        'distributeReceivers',
        'saveStatistics',
        'saveMonthStats',
    ] as $action) {
        assert_contains($action, $api, "Missing API action {$action}.");
    }

    assert_contains('blacklist-receivers.log', $api);
    assert_contains('update-recievers-status.log', $api);
});

test('Local n8n workflow JSON files are parseable snapshots', function (): void {
    $files = glob(__DIR__ . '/../../n8n/*.json') ?: [];

    assert_true($files !== [], 'Expected local n8n workflow JSON snapshots.');

    foreach ($files as $file) {
        $data = json_decode((string) file_get_contents($file), true);

        assert_true(is_array($data), "Invalid JSON workflow snapshot: {$file}");
        assert_true(isset($data['nodes']) || array_is_list($data), "Workflow snapshot has no nodes: {$file}");
    }
});
