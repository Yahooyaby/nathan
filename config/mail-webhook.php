<?php

declare(strict_types=1);

return [
    'senders_xlsx' => __DIR__ . '/../xlsx/senders.xlsx',
    'state_file' => __DIR__ . '/../var/mail-webhook-state.json',
    'log_file' => __DIR__ . '/../var/mail-webhook.log',
    'lock_file' => __DIR__ . '/../var/mail-webhook.lock',

    'n8n_webhook_url' => 'https://7213751-vs75242.twc1.net/webhook/incoming-mail-replies',
    'n8n_verify_ssl' => false,
    'n8n_headers' => [
        'Authorization: Basic ' . base64_encode('admin:admin'),
    ],

    'imap' => [
        'mailbox' => 'INBOX',
        'port' => 993,
        'encryption' => 'ssl',
        'timeout_seconds' => 30,
        'limit_per_sender' => 200,
        'mark_seen' => true,
    ],
];
