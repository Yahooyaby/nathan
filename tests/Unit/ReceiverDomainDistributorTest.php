<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/ReceiverDomainDistributor.php';

test('ReceiverDomainDistributor separates domains when possible and preserves rows', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';

        XlsxFixture::create($file, ['Email', 'company'], [
            ['Email' => 'a@example.com', 'company' => 'A'],
            ['Email' => 'b@example.com', 'company' => 'B'],
            ['Email' => 'c@test.ru', 'company' => 'C'],
            ['Email' => 'd@other.ru', 'company' => 'D'],
        ]);

        $result = (new ReceiverDomainDistributor())->distribute($file);
        $rows = XlsxFixture::readRows($file);
        $domains = array_map(static fn (array $row): string => substr((string) strrchr($row['Email'], '@'), 1), $rows);

        assert_true($result['saved']);
        assert_same(4, $result['receivers']);
        assert_same(0, adjacent_same_pairs($domains));
    } finally {
        remove_tree($dir);
    }
});

test('ReceiverDomainDistributor reports skipped file when email header is absent', function (): void {
    $dir = test_temp_dir();

    try {
        $file = $dir . '/recievers.xlsx';

        XlsxFixture::create($file, ['company'], [
            ['company' => 'A'],
        ]);

        $result = (new ReceiverDomainDistributor())->distribute($file);

        assert_false($result['saved']);
        assert_true($result['skipped']);
        assert_contains('Column email not found', $result['reason']);
    } finally {
        remove_tree($dir);
    }
});

function adjacent_same_pairs(array $values): int
{
    $pairs = 0;
    $previous = null;

    foreach ($values as $value) {
        if ($previous === $value) {
            $pairs++;
        }

        $previous = $value;
    }

    return $pairs;
}
