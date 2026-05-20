<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/ReceiverBlacklistUpdater.php';

test('ReceiverBlacklistUpdater marks matching receiver as boolean blacklisted', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';
        $log = $dir . '/blacklist.log';

        XlsxFixture::create($file, ['Email', 'company', 'is_blacklisted', 'status'], [
            ['Email' => 'Mixed@Example.com', 'company' => 'A', 'is_blacklisted' => '', 'status' => 'sent'],
            ['Email' => 'other@example.com', 'company' => 'B', 'is_blacklisted' => '', 'status' => 'new'],
        ]);

        $updated = (new ReceiverBlacklistUpdater())->blacklist($file, [
            ['json' => ['email' => ' mixed@example.com ']],
            ['email' => 'missing@example.com'],
        ], $log);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('1', $rows[0]['is_blacklisted']);
        assert_same('', $rows[1]['is_blacklisted']);
        assert_contains('receiver blacklisted', (string) file_get_contents($log));
    } finally {
        remove_tree($dir);
    }
});

test('ReceiverBlacklistUpdater ignores invalid payload items', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';

        XlsxFixture::create($file, ['Email', 'is_blacklisted'], [
            ['Email' => 'user@example.com', 'is_blacklisted' => ''],
        ]);

        $updated = (new ReceiverBlacklistUpdater())->blacklist($file, [
            null,
            ['json' => []],
            ['email' => ''],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(0, $updated);
        assert_same('', $rows[0]['is_blacklisted']);
    } finally {
        remove_tree($dir);
    }
});

test('ReceiverBlacklistUpdater fails when required columns are missing', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';

        XlsxFixture::create($file, ['Email', 'status'], [
            ['Email' => 'user@example.com', 'status' => 'new'],
        ]);

        assert_throws(
            fn () => (new ReceiverBlacklistUpdater())->blacklist($file, [['email' => 'user@example.com']]),
            RuntimeException::class,
            'Column is_blacklisted not found'
        );
    } finally {
        remove_tree($dir);
    }
});
