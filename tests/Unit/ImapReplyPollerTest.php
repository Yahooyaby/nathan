<?php

declare(strict_types=1);

require_once __DIR__ . '/../../apiMethods/ImapReplyPoller.php';

test('ImapReplyPoller parses plain message headers and body', function (): void {
    $message = parse_message_fixture(
        "Subject: =?UTF-8?B?0J/RgNC40LLQtdGC?=\r\n"
        . "From: Sender <sender@example.com>\r\n"
        . "To: mailbox@example.com\r\n"
        . "Date: Wed, 20 May 2026 12:00:00 +0000\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "\r\n"
        . base64_encode('Привет')
    );

    assert_same('Привет', $message['subject']);
    assert_same('Sender <sender@example.com>', $message['from']);
    assert_same('mailbox@example.com', $message['to']);
    assert_same('Привет', $message['text']);
});

test('ImapReplyPoller unwraps delivery messages with only return-path header', function (): void {
    $message = parse_message_fixture(
        "Return-Path: <>\r\n"
        . "\r\n"
        . "From: Mail Delivery System <mailer-daemon@example.com>\r\n"
        . "To: sender@example.com\r\n"
        . "Subject: Mail delivery failed\r\n"
        . "X-Failed-Recipients: failed@example.com\r\n"
        . "\r\n"
        . "No such user"
    );

    assert_same('Mail delivery failed', $message['subject']);
    assert_same('Mail Delivery System <mailer-daemon@example.com>', $message['from']);
    assert_same('failed@example.com', $message['headers']['x-failed-recipients']);
    assert_contains('No such user', $message['text']);
});

test('ImapReplyPoller extracts text and html from multipart messages', function (): void {
    $message = parse_message_fixture(
        "Subject: Multipart\r\n"
        . "From: sender@example.com\r\n"
        . "Content-Type: multipart/alternative; boundary=\"b1\"\r\n"
        . "\r\n"
        . "--b1\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "\r\n"
        . "Plain text\r\n"
        . "--b1\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "\r\n"
        . "<b>HTML text</b>\r\n"
        . "--b1--\r\n"
    );

    assert_same('Plain text', $message['text']);
    assert_same('<b>HTML text</b>', $message['html']);
});

function parse_message_fixture(string $raw): array
{
    $poller = new ImapReplyPoller();
    $method = new ReflectionMethod(ImapReplyPoller::class, 'parseMessage');
    $method->setAccessible(true);

    return $method->invoke($poller, $raw, 10, 'mailbox@example.com');
}
