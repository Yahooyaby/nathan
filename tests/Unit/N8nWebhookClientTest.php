<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/N8nWebhookClient.php';

test('N8nWebhookClient rejects invalid webhook URLs before network access', function (): void {
    assert_throws(
        fn () => (new N8nWebhookClient())->post('not-a-url', []),
        RuntimeException::class,
        'Invalid n8n webhook URL'
    );
});

test('N8nWebhookClient normalizes invalid strings before JSON encoding', function (): void {
    $client = new N8nWebhookClient();
    $method = new ReflectionMethod(N8nWebhookClient::class, 'normalizeUtf8');
    $method->setAccessible(true);

    $normalized = $method->invoke($client, ["bad" => "\xFF"]);

    assert_true(is_array($normalized));
    assert_true(mb_check_encoding($normalized['bad'], 'UTF-8'));
});
