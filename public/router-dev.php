<?php
declare(strict_types=1);

/**
 * PHP built-in server router for local smoke tests.
 * Usage: php -S 127.0.0.1:8080 -t public public/router-dev.php
 */
$raw = $_SERVER['REQUEST_URI'] ?? '/';
$parts = parse_url($raw);
$uri = urldecode($parts['path'] ?? '/');
$query = isset($parts['query']) ? '?' . $parts['query'] : '';

// Strip /lynx_led prefix so local URLs match production paths.
if ($uri === '/lynx_led' || str_starts_with($uri, '/lynx_led/')) {
    $uri = substr($uri, strlen('/lynx_led')) ?: '/';
    $_SERVER['REQUEST_URI'] = $uri . $query;
}

if (str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    return true;
}

$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    return false; // serve static file
}

// SPA fallback
if (is_file(__DIR__ . '/index.html')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return true;
}

http_response_code(404);
echo "Not found (build the SPA with: cd web && npm run build)\n";
return true;
