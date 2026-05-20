<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/StatisticsWriter.php';
require_once __DIR__ . '/../../apiMethods/MonthStatsWriter.php';

test('StatisticsWriter appends daily statistics from direct and n8n-json items', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/statistics.xlsx';

        XlsxFixture::create($file, ['date', 'period', 'total_sent', 'total_failed', 'total_replies', 'total_unsubscribes', 'total_senders'], []);

        $added = (new StatisticsWriter())->append($file, [
            ['date' => '2026-05-20', 'period' => '09:00-18:00', 'total_sent' => 10, 'total_failed' => 2, 'total_replies' => 3, 'total_unsubscribes' => 1, 'total_senders' => 4],
            ['json' => ['date' => '2026-05-21', 'period' => '09:00-18:00', 'total_sent' => 5]],
            'ignored',
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(2, $added);
        assert_same('09:00-18:00', $rows[0]['period']);
        assert_same('10', $rows[0]['total_sent']);
        assert_same('5', $rows[1]['total_sent']);
    } finally {
        remove_tree($dir);
    }
});

test('StatisticsWriter rejects invalid date values', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/statistics.xlsx';

        XlsxFixture::create($file, ['date', 'period', 'total_sent', 'total_failed', 'total_replies', 'total_unsubscribes', 'total_senders'], []);

        assert_throws(
            fn () => (new StatisticsWriter())->append($file, [['date' => '20.05.2026']]),
            RuntimeException::class,
            'Invalid statistics date'
        );
    } finally {
        remove_tree($dir);
    }
});

test('MonthStatsWriter appends monthly statistics', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/monthStats.xlsx';

        XlsxFixture::create($file, ['month', 'count_of_send_emails', 'count_of_not_send_emails', 'count_of_replies', 'count_of_rejects', 'count_of_senders'], []);

        $added = (new MonthStatsWriter())->append($file, [
            ['json' => ['month' => '2026-05', 'count_of_send_emails' => 100, 'count_of_not_send_emails' => 7, 'count_of_replies' => 8, 'count_of_rejects' => 2, 'count_of_senders' => 12]],
        ]);

        $rows = XlsxFixture::readRows($file);

        assert_same(1, $added);
        assert_same('2026-05', $rows[0]['month']);
        assert_same('100', $rows[0]['count_of_send_emails']);
        assert_same('7', $rows[0]['count_of_not_send_emails']);
    } finally {
        remove_tree($dir);
    }
});
