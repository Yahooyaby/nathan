<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/RecieverStatusUpdater.php';

test('RecieverStatusUpdater marks sent receivers and reports missing emails', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';
        $log = $dir . '/status.log';

        XlsxFixture::create($file, ['Email', 'status'], [
            ['Email' => 'first@example.com', 'status' => 'new'],
            ['Email' => 'second@example.com', 'status' => 'new'],
        ]);

        $updater = new RecieverStatusUpdater();
        $updated = $updater->markSent($file, [
            ['json' => ['email' => 'FIRST@example.com', 'status' => 'sent']],
            ['email' => 'missing@example.com', 'status' => 'sent'],
            ['email' => 'second@example.com', 'status' => 'not sent'],
        ], $log);

        $rows = XlsxFixture::readRows($file);
        $report = $updater->report();

        assert_same(1, $updated);
        assert_same('sent', $rows[0]['status']);
        assert_same('new', $rows[1]['status']);
        assert_same(['first@example.com'], $report['matched']);
        assert_same(['missing@example.com'], $report['missing']);
        assert_contains('request finished', (string) file_get_contents($log));
    } finally {
        remove_tree($dir);
    }
});

test('RecieverStatusUpdater appends status column when absent', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';

        XlsxFixture::create($file, ['Email', 'company'], [
            ['Email' => 'user@example.com', 'company' => 'Example'],
        ]);

        $updated = (new RecieverStatusUpdater())->markSent($file, [
            ['email' => 'user@example.com', 'status' => 'sent'],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('sent', $rows[0]['status']);
    } finally {
        remove_tree($dir);
    }
});
