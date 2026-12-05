<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
dimaria_load_env();

// Production hosts (Render / reverse proxies): prefer platform public HTTPS URL
$renderUrl = getenv('RENDER_EXTERNAL_URL') ?: ($_ENV['RENDER_EXTERNAL_URL'] ?? '');
if (is_string($renderUrl) && $renderUrl !== '') {
    $public = rtrim($renderUrl, '/');
    if (!getenv('APP_URL') && empty($_ENV['APP_URL'])) {
        $_ENV['APP_URL'] = $public;
        putenv('APP_URL=' . $public);
    }
    $existingWebhook = getenv('SNIPPE_WEBHOOK_URL') ?: ($_ENV['SNIPPE_WEBHOOK_URL'] ?? '');
    if ($existingWebhook === '' || preg_match('#^https?://(localhost|127\.0\.0\.1|webhook\.site)#i', (string) $existingWebhook)) {
        $_ENV['SNIPPE_WEBHOOK_URL'] = $public . '/api/webhooks/snippe';
        putenv('SNIPPE_WEBHOOK_URL=' . $public . '/api/webhooks/snippe');
    }
}

date_default_timezone_set('Africa/Dar_es_Salaam');

$storage = dirname(__DIR__) . '/storage';
foreach ([$storage, $storage . '/logs', $storage . '/cache'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'DiMaria\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . '/app/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name((string) env('SESSION_NAME', 'invitees_sess'));
    $cookiePath = app_base_path() !== '' ? app_base_path() : '/';
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // Share session across www + apex for inviteescard.com (stops instant logout after host bounce).
    $cookieDomain = '';
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?: $host;
    if ($host !== '' && preg_match('/(^|\.)inviteescard\.com$/', $host)) {
        $cookieDomain = '.inviteescard.com';
    }
    $configuredDomain = trim((string) env('SESSION_DOMAIN', ''));
    if ($configuredDomain !== '') {
        $cookieDomain = $configuredDomain;
    }
    $params = [
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    if ($cookieDomain !== '') {
        $params['domain'] = $cookieDomain;
    }
    session_set_cookie_params($params);
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => $secure,
        'use_strict_mode' => true,
    ]);
}

// Default public URL for path install under inviteescard.com/wifi
if (!getenv('APP_URL') && empty($_ENV['APP_URL'])) {
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/inviteescard\.com$/i', $host)) {
        $_ENV['APP_URL'] = 'https://inviteescard.com/wifi';
        putenv('APP_URL=https://inviteescard.com/wifi');
        if (!getenv('APP_BASE_PATH') && empty($_ENV['APP_BASE_PATH'])) {
            $_ENV['APP_BASE_PATH'] = '/wifi';
            putenv('APP_BASE_PATH=/wifi');
        }
    }
}

// Ensure INVITEES NETWORK billing tables exist (idempotent)
try {
    \DiMaria\Services\SchemaMigrator::run();
} catch (\Throwable $e) {
    // DB may not be ready on first boot; setup.php will create schema
}
