<?php
declare(strict_types=1);

namespace DiMaria\Http;

final class Request
{
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function json(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return $_POST ?: [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : ($_POST ?: []);
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        $data = array_merge($_GET, self::json());
        return $data[$key] ?? $default;
    }

    public static function requireMethod(string ...$methods): void
    {
        if (!in_array(self::method(), array_map('strtoupper', $methods), true)) {
            Response::error('Method not allowed', 405);
        }
    }
}
