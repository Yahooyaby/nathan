<?php

declare(strict_types=1);

final class N8nWebhookClient
{
    public function post(string $url, array $payload, array $headers = [], bool $verifySsl = true): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid n8n webhook URL.');
        }

        $curl = curl_init($url);
        $body = json_encode(
            $this->normalizeUtf8($payload),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($body === false) {
            throw new RuntimeException('Cannot encode webhook payload.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $responseBody = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($responseBody === false) {
            throw new RuntimeException('Webhook request failed: ' . $error);
        }

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Webhook returned HTTP {$status}: " . substr((string) $responseBody, 0, 500));
        }

        return [
            'status' => $status,
            'body' => (string) $responseBody,
        ];
    }

    private function normalizeUtf8(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeUtf8($item);
            }

            return $normalized;
        }

        if (!is_string($value)) {
            return $value;
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'UTF-8, Windows-1251, ISO-8859-1');
    }
}
