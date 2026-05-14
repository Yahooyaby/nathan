<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

echo json_encode([
    'success' => true,
    'endpoints' => [
        '/api.php?action=sendMail',
        '/api.php?action=saveMailResults',
        '/api.php?action=updateSendersStatus',
        '/api.php?action=updateMailFinalResults',
    ],
], JSON_UNESCAPED_UNICODE);
