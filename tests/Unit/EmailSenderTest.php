<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/EmailSendException.php';
require_once __DIR__ . '/../../apiMethods/EmailSender.php';

test('EmailSender builds MIME message with encoded subject and base64 body', function (): void {
    $sender = new EmailSender();
    $method = new ReflectionMethod(EmailSender::class, 'buildMessage');
    $method->setAccessible(true);

    $message = $method->invoke($sender, 'from@example.com', 'to@example.com', 'Тема', "Line 1\r\nLine 2");

    assert_contains('From: from@example.com', $message);
    assert_contains('To: to@example.com', $message);
    assert_contains('Subject: =?UTF-8?B?', $message);
    assert_contains('Content-Transfer-Encoding: base64', $message);
    assert_contains(base64_encode("Line 1\nLine 2"), str_replace(["\r", "\n"], '', $message));
});

test('EmailSender reports connection failures with SMTP context', function (): void {
    $exception = assert_throws(
        fn () => (new EmailSender())->send([
            'host' => '127.0.0.1',
            'port' => 1,
            'user' => 'sender@example.com',
            'pass' => 'secret',
            'from' => 'sender@example.com',
        ], 'recipient@example.com', 'Subject', 'Text'),
        EmailSendException::class,
        'SMTP connection failed'
    );

    assert_same('connect', $exception->details()['stage']);
    assert_same('recipient@example.com', $exception->details()['recipient']);
    assert_same('sender@example.com', $exception->details()['smtp_from']);
});
