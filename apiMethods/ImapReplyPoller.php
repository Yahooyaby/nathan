<?php

declare(strict_types=1);

final class ImapReplyPoller
{
    private $socket = null;
    private int $tagNumber = 1;

    public function fetchUnseen(array $account, array $options, int $lastUid): array
    {
        $host = (string) $account['host'];
        $port = (int) ($options['port'] ?? 993);
        $timeout = (int) ($options['timeout_seconds'] ?? 30);
        $remote = ($options['encryption'] ?? 'ssl') === 'ssl' ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";

        $this->connect($remote, $timeout);

        try {
            $this->command('LOGIN ' . $this->quote((string) $account['email']) . ' ' . $this->quote((string) $account['password']));
            $this->command('SELECT ' . $this->quote((string) ($options['mailbox'] ?? 'INBOX')));

            $criteria = $lastUid > 0 ? 'UID ' . ($lastUid + 1) . ':*' : 'UNSEEN';
            $uids = $this->search($criteria);
            sort($uids, SORT_NUMERIC);

            $limit = (int) ($options['limit_per_sender'] ?? 20);
            if ($limit > 0) {
                $uids = array_slice($uids, 0, $limit);
            }

            $messages = [];

            foreach ($uids as $uid) {
                if ($uid <= $lastUid) {
                    continue;
                }

                $raw = $this->fetchRaw($uid);
                if ($raw === '') {
                    continue;
                }

                $messages[] = $this->parseMessage($raw, $uid, (string) $account['email']);
            }

            $this->command('LOGOUT', false);

            return $messages;
        } finally {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    private function connect(string $remote, int $timeout): void
    {
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);

        $socket = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            throw new RuntimeException("IMAP connection failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, $timeout);
        $this->socket = $socket;
        $greeting = $this->readLine();

        if (!str_contains($greeting, '* OK')) {
            throw new RuntimeException('Unexpected IMAP greeting: ' . trim($greeting));
        }
    }

    private function search(string $criteria): array
    {
        $lines = $this->command("UID SEARCH {$criteria}");
        $uids = [];

        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(?:\s+(.*))?$/', trim($line), $matches)) {
                $parts = preg_split('/\s+/', trim($matches[1] ?? '')) ?: [];
                foreach ($parts as $part) {
                    if (ctype_digit($part)) {
                        $uids[] = (int) $part;
                    }
                }
            }
        }

        return array_values(array_unique($uids));
    }

    private function fetchRaw(int $uid): string
    {
        $lines = $this->command("UID FETCH {$uid} BODY.PEEK[]");
        $raw = implode("\n", $lines);

        if (preg_match('/\{(\d+)\}\r?\n(.*)\r?\n\)\r?\n/s', $raw, $matches)) {
            return substr($matches[2], 0, (int) $matches[1]);
        }

        return '';
    }

    private function command(string $command, bool $expectOk = true): array
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket is not connected.');
        }

        $tag = 'A' . str_pad((string) $this->tagNumber++, 4, '0', STR_PAD_LEFT);
        fwrite($this->socket, "{$tag} {$command}\r\n");

        $lines = [];

        while (true) {
            $line = $this->readLine();
            $lines[] = $line;

            if (preg_match('/^' . preg_quote($tag, '/') . '\s+(OK|NO|BAD)\b/i', $line, $matches)) {
                if ($expectOk && strtoupper($matches[1]) !== 'OK') {
                    throw new RuntimeException('IMAP command failed: ' . trim($line));
                }

                return $lines;
            }
        }
    }

    private function readLine(): string
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket is not connected.');
        }

        $line = fgets($this->socket, 8192);

        if ($line === false) {
            throw new RuntimeException('IMAP server closed connection unexpectedly.');
        }

        return $line;
    }

    private function quote(string $value): string
    {
        return '"' . addcslashes($value, "\\\"\r\n") . '"';
    }

    private function parseMessage(string $raw, int $uid, string $mailbox): array
    {
        [$rawHeaders, $body] = $this->splitHeadersBody($raw);
        $headers = $this->headers($rawHeaders);

        if ($this->looksLikeWrappedMessage($headers, $body)) {
            [$rawHeaders, $body] = $this->splitHeadersBody($body);
            $innerHeaders = $this->headers($rawHeaders);

            if ($innerHeaders !== []) {
                $headers = $innerHeaders + $headers;
            }
        }

        $contentType = strtolower($headers['content-type'] ?? '');
        $text = $this->decodeBody($body, $headers['content-transfer-encoding'] ?? '');
        $html = '';

        if (str_contains($contentType, 'multipart/')) {
            [$text, $html] = $this->multipartBodies($body, $contentType);
        } elseif (str_contains($contentType, 'text/html')) {
            $html = $text;
            $text = trim(strip_tags($html));
        }

        return [
            'uid' => $uid,
            'mailbox' => $mailbox,
            'subject' => $this->decodeHeader($headers['subject'] ?? ''),
            'from' => $this->decodeHeader($headers['from'] ?? ''),
            'to' => $this->decodeHeader($headers['to'] ?? ''),
            'date' => $headers['date'] ?? '',
            'text' => $text,
            'html' => $html,
            'headers' => $headers,
        ];
    }

    private function looksLikeWrappedMessage(array $headers, string $body): bool
    {
        if (array_diff(array_keys($headers), ['return-path']) !== []) {
            return false;
        }

        return preg_match('/\A(?:Envelope-to|Delivery-date|Received|From|To|Subject|Content-Type):/i', ltrim($body)) === 1;
    }

    private function splitHeadersBody(string $raw): array
    {
        $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    private function headers(string $rawHeaders): array
    {
        $headers = [];
        $current = '';

        foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $line) {
            if (preg_match('/^\s+/', $line) && $current !== '') {
                $headers[$current] .= ' ' . trim($line);
                continue;
            }

            if (!str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $current = strtolower(trim($name));
            $headers[$current] = trim($value);
        }

        return $headers;
    }

    private function multipartBodies(string $body, string $contentType): array
    {
        if (!preg_match('/boundary="?([^";]+)"?/i', $contentType, $matches)) {
            return [$body, ''];
        }

        $text = '';
        $html = '';
        $boundary = preg_quote($matches[1], '/');
        $parts = preg_split('/\r?\n--' . $boundary . '(?:--)?\r?\n/', "\n" . $body) ?: [];

        foreach ($parts as $part) {
            [$partHeadersRaw, $partBody] = $this->splitHeadersBody(trim($part));
            $partHeaders = $this->headers($partHeadersRaw);
            $partType = strtolower($partHeaders['content-type'] ?? '');
            $decoded = $this->decodeBody($partBody, $partHeaders['content-transfer-encoding'] ?? '');

            if ($text === '' && str_contains($partType, 'text/plain')) {
                $text = trim($decoded);
            }

            if ($html === '' && str_contains($partType, 'text/html')) {
                $html = trim($decoded);
            }
        }

        if ($text === '' && $html !== '') {
            $text = trim(strip_tags($html));
        }

        return [$text, $html];
    }

    private function decodeBody(string $body, string $encoding): string
    {
        $encoding = strtolower(trim($encoding));

        if ($encoding === 'base64') {
            return (string) base64_decode(preg_replace('/\s+/', '', $body) ?? '', true);
        }

        if ($encoding === 'quoted-printable') {
            return quoted_printable_decode($body);
        }

        return trim($body);
    }

    private function decodeHeader(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return mb_decode_mimeheader($value);
    }
}
