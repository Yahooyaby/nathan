<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/MailFinalResultsUpdater.php';

test('MailFinalResultsUpdater updates latest matching result row only', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/sendResults.xlsx';

        XlsxFixture::create($file, ['email', 'Результат рассылки', 'В blacklist', 'Дата и время отправки'], [
            ['email' => 'user@example.com', 'Результат рассылки' => 'отклик', 'В blacklist' => '0', 'Дата и время отправки' => 'old'],
            ['email' => 'other@example.com', 'Результат рассылки' => '', 'В blacklist' => '', 'Дата и время отправки' => 'other'],
            ['email' => 'user@example.com', 'Результат рассылки' => '', 'В blacklist' => '', 'Дата и время отправки' => 'new'],
        ]);

        $updated = (new MailFinalResultsUpdater())->update($file, [
            ['email' => 'USER@example.com', 'finalResult' => 'недоставка не существует адрес', 'blacklist' => true],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('отклик', $rows[0]['Результат рассылки']);
        assert_same('0', $rows[0]['В blacklist']);
        assert_same('недоставка не существует адрес', $rows[2]['Результат рассылки']);
        assert_same('1', $rows[2]['В blacklist']);
    } finally {
        remove_tree($dir);
    }
});

test('MailFinalResultsUpdater stores non-boolean blacklist values as strings', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/sendResults.xlsx';

        XlsxFixture::create($file, ['email', 'Результат рассылки', 'В blacklist'], [
            ['email' => 'user@example.com', 'Результат рассылки' => '', 'В blacklist' => ''],
        ]);

        $updated = (new MailFinalResultsUpdater())->update($file, [
            ['email' => 'user@example.com', 'finalResult' => 'нет данных', 'blacklist' => 'manual'],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $updated);
        assert_same('manual', $rows[0]['В blacklist']);
    } finally {
        remove_tree($dir);
    }
});
