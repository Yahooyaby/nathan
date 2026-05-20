<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/SenderStatusUpdater.php';

test('SenderStatusUpdater marks SMTP senders used by sent messages', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/senders.xlsx';

        XlsxFixture::create($file, ['email', 'status'], [
            ['email' => 'sender@example.com', 'status' => 'new'],
            ['email' => 'other@example.com', 'status' => 'new'],
        ]);

        $updated = (new SenderStatusUpdater())->markSent($file, [
            ['status' => 'sent', 'smtp' => ['from' => 'Sender@Example.com']],
            ['status' => 'not sent', 'smtp' => ['from' => 'other@example.com']],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('sent', $rows[0]['status']);
        assert_same('new', $rows[1]['status']);
    } finally {
        remove_tree($dir);
    }
});

test('SenderStatusUpdater appends status column when absent', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/senders.xlsx';

        XlsxFixture::create($file, ['email', 'host'], [
            ['email' => 'sender@example.com', 'host' => 'smtp.example.com'],
        ]);

        $updated = (new SenderStatusUpdater())->markSent($file, [
            ['status' => 'sent', 'smtp' => ['from' => 'sender@example.com']],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('sent', $rows[0]['status']);
    } finally {
        remove_tree($dir);
    }
});
