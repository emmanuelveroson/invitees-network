<?php
declare(strict_types=1);

/**
 * PHP built-in server router.
 * Usage: php -S 0.0.0.0:8080 router.php
 *
 * Marketing site: app/dist (INVITEES NETWORK)
 * SaaS consoles:  /pages/*
 * API:            /api/*
 */

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if (str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    return true;
}

$dist = __DIR__ . '/app/dist';

// Marketing static assets (must be served from app/dist, not project root)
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

// Existing project files under /pages, /assets, /storage, etc.
$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    return false;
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
