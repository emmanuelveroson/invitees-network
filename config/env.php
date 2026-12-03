<?php
declare(strict_types=1);

/**
 * Minimal .env loader — no Composer required.
 */
function dimaria_load_env(?string $path = null): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $path = $path ?: dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }
        // Do not clobber platform-injected secrets (Render, cPanel, Docker -e)
        $existing = getenv($key);
        if ($existing !== false && $existing !== '') {
            $_ENV[$key] = $existing;
            continue;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}

function env(string $key, mixed $default = null): mixed
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        return $default;
    }
    return match (strtolower((string) $value)) {
        'true', '(true)' => true,
        'false', '(false)' => false,
        'null', '(null)' => null,
        default => $value,
    };
}

/** URL path prefix when hosted under a subfolder, e.g. /wifi for https://inviteescard.com/wifi */
function app_base_path(): string
{
    $configured = trim((string) env('APP_BASE_PATH', ''), '/');
    if ($configured !== '') {
        return '/' . $configured;
    }
    $url = (string) env('APP_URL', '');
    if ($url !== '') {
        $path = trim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');
        if ($path !== '') {
            return '/' . $path;
        }
    }
    // Auto-detect when Apache aliases /wifi → this docroot
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#^(/[^/]+)/(?:api|index\.php|router\.php)#', $script, $m)) {
        return $m[1];
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (preg_match('#^(/wifi)(?:/|$)#', $uri, $m)) {
        return $m[1];
    }
    return '';
}

function app_url(string $path = ''): string
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    if ($base === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $base = ($https ? 'https://' : 'http://') . $host . app_base_path();
    }
    if ($path === '' || $path === '/') {
        return $base;
    }
    return $base . '/' . ltrim($path, '/');
}

/** Strip APP_BASE_PATH from a request path (always starts with /). */
function app_strip_base(string $path): string
{
    $base = app_base_path();
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
    }
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . ltrim($path, '/');
    }
    return $path;
}
