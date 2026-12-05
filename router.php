<?php
declare(strict_types=1);

/**
 * PHP built-in server router.
 * Usage: php -S 0.0.0.0:8080 router.php
 *
 * Supports APP_BASE_PATH=/wifi for https://inviteescard.com/wifi
 */

require_once __DIR__ . '/config/env.php';
dimaria_load_env();

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$uri = app_strip_base($uri);

if (str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    return true;
}

$dist = __DIR__ . '/app/dist';

$distAsset = $dist . $uri;
if ($uri !== '/' && is_file($distAsset)) {
    $ext = strtolower(pathinfo($distAsset, PATHINFO_EXTENSION));
    $types = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'html' => 'text/html; charset=UTF-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];
    if (isset($types[$ext])) {
        header('Content-Type: ' . $types[$ext]);
    }
    readfile($distAsset);
    return true;
}

$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    // Built-in server resolves return false against REQUEST_URI (still includes /wifi),
    // so we must stream the stripped filesystem path ourselves.
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'html' => 'text/html; charset=UTF-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'txt' => 'text/plain; charset=UTF-8',
    ];
    if (isset($types[$ext])) {
        header('Content-Type: ' . $types[$ext]);
    }
    readfile($file);
    return true;
}

$marketingRoutes = ['/', '/pricing', '/become-wakala', '/about', '/contact', '/login'];
$norm = rtrim($uri, '/') ?: '/';

if (in_array($norm, $marketingRoutes, true) || $uri === '') {
    $html = $dist . '/index.html';
    if ($norm !== '/') {
        $routeHtml = $dist . $norm . '/index.html';
        if (is_file($routeHtml)) {
            $html = $routeHtml;
        }
    }
    if (is_file($html)) {
        header('Content-Type: text/html; charset=UTF-8');
        readfile($html);
        return true;
    }
}

if (is_dir($file) && is_file($file . '/index.html')) {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($file . '/index.html');
    return true;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo 'Not found';
return true;
