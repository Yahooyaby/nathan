<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/MailResultsWriter.php';

test('MailResultsWriter appends send result rows and derives short domain', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/sendResults.xlsx';

        XlsxFixture::create($file, ['email', 'Название компании', 'ФИО владельца ящика', 'Телефон', 'Результат рассылки', 'Дата и время отправки', 'Почтовый ящик отправителя', 'Домен', 'В blacklist'], []);

        $added = (new MailResultsWriter())->append($file, [
            [
                'email' => 'lead@intrider-dev.ru',
                'company' => 'Company',
                'name' => 'Owner',
                'phone' => '+7000',
                'sent_at' => '2026-05-20T10:00:00.000Z',
                'smtp' => ['from' => 'sender@example.com'],
            ],
            'not-an-array',
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $added);
        assert_same('lead@intrider-dev.ru', $rows[0]['email']);
        assert_same('Company', $rows[0]['Название компании']);
        assert_same('Owner', $rows[0]['ФИО владельца ящика']);
        assert_same('+7000', $rows[0]['Телефон']);
        assert_same('2026-05-20T10:00:00.000Z', $rows[0]['Дата и время отправки']);
        assert_same('sender@example.com', $rows[0]['Почтовый ящик отправителя']);
        assert_same('intrider-dev', $rows[0]['Домен']);
    } finally {
        remove_tree($dir);
    }
});
