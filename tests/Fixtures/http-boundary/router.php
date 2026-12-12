<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || 'GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
switch ($path) {
    case '/huge':
    case '/gzip':
    case '/padded':
        $body = json_encode(['items' => [], 'license' => 'https://license.example/terms',
            'next' => 'https://publisher.example' . $path], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $body .= str_repeat(' ', ('/padded' === $path ? 2097152 : 2097153) - strlen($body));
        if ('/gzip' === $path) {
            header('Content-Encoding: gzip');
            echo gzencode($body);
        } else {
            echo $body;
        }
        break;
    case '/delay':
        usleep(500000);
        echo '{}';
        break;
    case '/redirect':
        header('Location: http://127.0.0.1/private', true, 302);
        break;
    default:
        http_response_code(404);
}
