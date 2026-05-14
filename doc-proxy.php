<?php

ini_set('display_errors', 1);
error_reporting(E_ALL);

$targetHost = 'http://127.0.0.1:8229';

// путь
$path = $_GET['path'] ?? '';

if (!$path) {
    http_response_code(400);
    echo 'No path';
    exit;
}

// ВАЖНО: не трогаем path вообще
$url = $targetHost . $path;

// добавляем ВСЮ строку запроса, кроме path
$queryString = $_SERVER['QUERY_STRING'] ?? '';

if ($queryString) {
    // удаляем только path=...
    $queryString = preg_replace('/(^|&)path=[^&]*/', '', $queryString);
    $queryString = ltrim($queryString, '&');

    if ($queryString) {
        $url .= '?' . $queryString;
    }
}

// CURL
$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CUSTOMREQUEST => $_SERVER['REQUEST_METHOD'],
    CURLOPT_POSTFIELDS => file_get_contents('php://input'),
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 30,
]);

// заголовки
$headers = [];
foreach ($_SERVER as $name => $value) {
    if (strpos($name, 'HTTP_') === 0) {
        $h = str_replace('_', '-', substr($name, 5));
        if (strtoupper($h) === 'HOST') continue;
        $headers[] = "$h: $value";
    }
}
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

// запрос
$response = curl_exec($ch);

if ($response === false) {
    http_response_code(502);
    echo 'Curl error: ' . curl_error($ch);
    exit;
}

$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

$responseHeaders = substr($response, 0, $headerSize);
$responseBody = substr($response, $headerSize);

// статус
http_response_code($status);

// заголовки
foreach (explode("\r\n", $responseHeaders) as $header) {
    if (!$header) continue;
    if (stripos($header, 'Transfer-Encoding') !== false) continue;
    if (stripos($header, 'Content-Length') !== false) continue;
    header($header, false);
}

// тело
echo $responseBody;