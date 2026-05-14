<?php

declare(strict_types=1);

final class EmailSender
{
    public function send(array $smtp, string $to, string $subject, string $text): void
    {
        $host = (string) $smtp['host'];
        $port = (int) $smtp['port'];
        $user = (string) $smtp['user'];
        $pass = (string) $smtp['pass'];
        $from = (string) $smtp['from'];
        $remote = ($port === 465 ? 'ssl://' : '') . $host;
        $streamContext = $this->streamContext($port);
        $context = [
            'recipient' => $to,
            'smtp_from' => $from,
            'smtp_user' => $user,
            'smtp_host' => $host,
            'smtp_port' => $port,
            'tls_verify_disabled' => $port === 465,
        ];

        $socket = @stream_socket_client(
            "{$remote}:{$port}",
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT,
            $streamContext
        );

        if ($socket === false) {
            throw $this->exception(
                $context,
                'connect',
                "SMTP connection failed for {$to} via {$from} ({$host}:{$port}): {$this->connectionError($errstr, $errno)}."
            );
        }

        stream_set_timeout($socket, 20);

        try {
            $serverName = $_SERVER['SERVER_NAME'] ?? 'localhost';

            $this->smtpExpect($socket, [220], $context, 'connect_greeting');
            $this->smtpCommand($socket, "EHLO {$serverName}", [250], $context, 'ehlo');

            if ($port !== 465) {
                $this->smtpCommand($socket, 'STARTTLS', [220], $context, 'starttls');

                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw $this->exception($context, 'starttls_crypto', 'SMTP STARTTLS negotiation failed.');
                }

                $this->smtpCommand($socket, "EHLO {$serverName}", [250], $context, 'ehlo_after_starttls');
            }

            $this->smtpCommand($socket, 'AUTH LOGIN', [334], $context, 'auth_start');
            $this->smtpCommand($socket, base64_encode($user), [334], $context, 'auth_username');
            $this->smtpCommand($socket, base64_encode($pass), [235], $context, 'auth_password');
            $this->smtpCommand($socket, "MAIL FROM:<{$from}>", [250], $context, 'mail_from');
            $this->smtpCommand($socket, "RCPT TO:<{$to}>", [250, 251], $context, 'rcpt_to');
            $this->smtpCommand($socket, 'DATA', [354], $context, 'data_start');
            $this->smtpWrite($socket, $this->buildMessage($from, $to, $subject, $text) . "\r\n.", $context, 'data_body');
            $this->smtpExpect($socket, [250], $context, 'data_finish');
            $this->smtpCommand($socket, 'QUIT', [221], $context, 'quit');
        } finally {
            fclose($socket);
        }
    }

    private function buildMessage(string $from, string $to, string $subject, string $text): string
    {
        $headers = [
            'From: ' . $from,
            'To: ' . $to,
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Date: ' . date(DATE_RFC2822),
        ];

        $body = chunk_split(base64_encode($this->normalizeNewlines($text)), 76, "\r\n");

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private function normalizeNewlines(string $value): string
    {
        return str_replace(["\r\n", "\r"], "\n", $value);
    }

    private function streamContext(int $port)
    {
        if ($port !== 465) {
            return stream_context_create([]);
        }

        return stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);
    }

    private function connectionError(string $errstr, int $errno): string
    {
        if ($errstr !== '') {
            return "{$errstr} ({$errno})";
        }

        $lastError = error_get_last();

        if (is_array($lastError) && !empty($lastError['message'])) {
            return "{$lastError['message']} ({$errno})";
        }

        return "unknown connection error ({$errno})";
    }

    private function smtpCommand($socket, string $command, array $expectedCodes, array $context, string $stage): string
    {
        $this->smtpWrite($socket, $command, $context, $stage);

        return $this->smtpExpect($socket, $expectedCodes, $context, $stage);
    }

    private function smtpWrite($socket, string $line, array $context, string $stage): void
    {
        $written = fwrite($socket, $line . "\r\n");

        if ($written === false) {
            throw $this->exception($context, $stage, 'Failed to write to SMTP socket.');
        }
    }

    private function smtpExpect($socket, array $expectedCodes, array $context, string $stage): string
    {
        $response = '';

        do {
            $line = fgets($socket, 515);

            if ($line === false) {
                throw $this->exception(
                    $context,
                    $stage,
                    'SMTP server closed connection unexpectedly.',
                    $response
                );
            }

            $response .= $line;
            $isLastLine = strlen($line) >= 4 && $line[3] === ' ';
        } while (!$isLastLine);

        $code = (int) substr($response, 0, 3);

        if (!in_array($code, $expectedCodes, true)) {
            throw $this->exception(
                $context,
                $stage,
                'Unexpected SMTP response: ' . trim($response),
                $response
            );
        }

        return $response;
    }

    private function exception(array $context, string $stage, string $message, string $smtpResponse = ''): EmailSendException
    {
        $details = $context + [
            'stage' => $stage,
        ];

        if ($smtpResponse !== '') {
            $details['smtp_response'] = trim($smtpResponse);
        }

        return new EmailSendException($message, $details);
    }
}
