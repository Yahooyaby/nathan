<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/SenderAccountsReader.php';

test('SenderAccountsReader returns valid sender accounts and skips incomplete rows', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/senders.xlsx';

        XlsxFixture::create($file, ['email', 'password', 'host', 'port'], [
            ['email' => 'Sender@Example.com', 'password' => 'secret', 'host' => 'smtp.example.com', 'port' => '465'],
            ['email' => 'missing-host@example.com', 'password' => 'secret', 'host' => '', 'port' => '465'],
        ]);

        $accounts = (new SenderAccountsReader())->read($file);

        assert_same(1, count($accounts));
        assert_same('sender@example.com', $accounts[0]['email']);
        assert_same('secret', $accounts[0]['password']);
        assert_same('smtp.example.com', $accounts[0]['host']);
        assert_same(465, $accounts[0]['port']);
    } finally {
        remove_tree($dir);
    }
});

test('SenderAccountsReader requires email, password and host columns', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/senders.xlsx';

        XlsxFixture::create($file, ['email', 'password'], [
            ['email' => 'sender@example.com', 'password' => 'secret'],
        ]);

        assert_throws(
            fn () => (new SenderAccountsReader())->read($file),
            RuntimeException::class,
            'Column host not found'
        );
    } finally {
        remove_tree($dir);
    }
});
