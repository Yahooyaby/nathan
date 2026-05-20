<?php

declare(strict_types=1);

test('api.php handles HTTP method guard, unknown action and blacklist endpoint', function (): void {
    $dir = test_temp_dir();
    $process = null;

    try {
        mkdir($dir . '/apiMethods', 0775, true);
        mkdir($dir . '/xlsx', 0775, true);

        copy(__DIR__ . '/../../api.php', $dir . '/api.php');

        foreach (glob(__DIR__ . '/../../apiMethods/*.php') ?: [] as $file) {
            copy($file, $dir . '/apiMethods/' . basename($file));
        }

        XlsxFixture::create($dir . '/xlsx/recievers.xlsx', ['Email', 'is_blacklisted', 'status'], [
            ['Email' => 'api@example.com', 'is_blacklisted' => '', 'status' => 'new'],
        ]);
        XlsxFixture::create($dir . '/xlsx/sendResults.xlsx', ['email', 'Результат рассылки', 'В blacklist'], []);
        XlsxFixture::create($dir . '/xlsx/statistics.xlsx', ['date', 'period', 'total_sent', 'total_failed', 'total_replies', 'total_unsubscribes', 'total_senders'], []);
        XlsxFixture::create($dir . '/xlsx/monthStats.xlsx', ['month', 'count_of_send_emails', 'count_of_not_send_emails', 'count_of_replies', 'count_of_rejects', 'count_of_senders'], []);

        [$process, $port] = start_php_server($dir);

        $methodResponse = http_json("http://127.0.0.1:{$port}/api.php?action=sendMail", 'GET');
        assert_same(405, $methodResponse['status']);
        assert_same(false, $methodResponse['json']['success']);

        $unknownResponse = http_json("http://127.0.0.1:{$port}/api.php?action=unknown", 'POST', []);
        assert_same(404, $unknownResponse['status']);
        assert_same('Unknown action.', $unknownResponse['json']['error']);

        $blacklistResponse = http_json("http://127.0.0.1:{$port}/api.php?action=blacklistReceivers", 'POST', [
            ['email' => 'api@example.com'],
        ]);
        assert_same(200, $blacklistResponse['status']);
        assert_same(true, $blacklistResponse['json']['success']);
        assert_same(1, $blacklistResponse['json']['updated']);

        $rows = XlsxFixture::readRows($dir . '/xlsx/recievers.xlsx');
        assert_same('1', $rows[0]['is_blacklisted']);
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }

        remove_tree($dir);
    }
});

function start_php_server(string $documentRoot): array
{
    $port = random_int(18000, 26000);
    $descriptorSpec = [
        0 => ['pipe', 'r'],
        1 => ['file', $documentRoot . '/server.out', 'a'],
        2 => ['file', $documentRoot . '/server.err', 'a'],
    ];

    $process = proc_open(
        PHP_BINARY . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($documentRoot),
        $descriptorSpec,
        $pipes,
        $documentRoot
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start PHP built-in server.');
    }

    fclose($pipes[0]);

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

        if (is_resource($socket)) {
            fclose($socket);
            return [$process, $port];
        }

        usleep(100000);
    }

    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('PHP built-in server did not start.');
}

function http_json(string $url, string $method, ?array $payload = null): array
{
    $curl = curl_init($url);
    $body = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE);

    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $body,
    ]);

    $responseBody = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($responseBody === false) {
        throw new RuntimeException('HTTP request failed: ' . $error);
    }

    $json = json_decode((string) $responseBody, true);

    if (!is_array($json)) {
        throw new RuntimeException('Expected JSON response, got: ' . substr((string) $responseBody, 0, 200));
    }

    return [
        'status' => $status,
        'json' => $json,
    ];
}
