<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

use Tidkula\Core\Tests\Support\DateFixtures;

require __DIR__ . '/../../Support/DateFixtures.php';

// Test/development only. Wire bytes and original HTTPS identities are never rewritten.
if ('cli-server' !== PHP_SAPI || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

header('Cache-Control: no-store');
if ('GET' !== $_SERVER['REQUEST_METHOD']) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$protocol = DateFixtures::ROOT;
$scenario = getenv('TIDKULA_FIXTURE_SCENARIO') ?: 'initial';
if (!in_array($scenario, ['initial', 'withdrawal', 'expiry', 'epoch'], true)) {
    http_response_code(500);
    exit('Unknown fixture scenario.');
}

$read = static function (string $file): array {
    $json = file_get_contents($file);
    if (false === $json) {
        throw new RuntimeException('Cannot read the local fixture.');
    }

    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
};
$requestKey = static function (string $uri): string {
    $parts = parse_url($uri);

    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
};

// Route allowlist only: never translate a requested path into a filesystem path.
$routes = [];
foreach ($read($protocol . '/examples/manifest.json')['cases'] as $case) {
    $mediaType = 'feedResponse' === $case['schema'] ? 'application/json' : 'application/ld+json';
    $routes['/fixtures/' . $case['file']] = [$protocol . '/' . $case['file'], 200, $mediaType];
}

$ccc = $protocol . '/examples/ccc-events';
$mapping = $read($ccc . '/scenarios.json');
$routes['/date/service'] = [$ccc . '/publisher-service.json', 200, 'application/ld+json'];
$pages = $mapping['initial']['pages'];
if (in_array($scenario, ['withdrawal', 'expiry'], true)) {
    $pages = array_merge($pages, $mapping['independentBranches'][$scenario]['pages']);
    if ('expiry' === $scenario) {
        $routes['/date/service'] = [$ccc . '/index-service.json', 200, 'application/ld+json'];
    }
}
foreach ($pages as $page) {
    $routes[$requestKey($page['requestUri'])] = [$ccc . '/' . $page['file'], 200, 'application/json'];
}

if ('epoch' === $scenario) {
    $epoch = $protocol . '/examples/epoch-recovery';
    $mapping = $read($epoch . '/scenarios.json');
    $routes = [
        '/date/service' => [$epoch . '/replacement-service.json', 200, 'application/ld+json'],
        $requestKey($mapping['obsoleteRequest']) => [$epoch . '/' . $mapping['obsoleteResponse'], 410, 'application/problem+json'],
    ];
    foreach ($mapping['pages'] as $page) {
        $routes[$requestKey($page['requestUri'])] = [$epoch . '/' . $page['file'], 200, 'application/json'];
    }
}

$request = $_SERVER['REQUEST_URI'];
if (isset($routes[$request])) {
    [$file, $status, $type] = $routes[$request];
    http_response_code($status);
    header('Content-Type: ' . $type);
    readfile($file);
    exit;
}

http_response_code(404);
header('Content-Type: application/problem+json');
echo '{"type":"about:blank","title":"Fixture route not found","status":404}';
