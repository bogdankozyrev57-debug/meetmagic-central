<?php

declare(strict_types=1);

namespace Sbor;

/**
 * Единое ядро безопасности: заголовки, JSON-ответы, сессии, CSRF, авторизация, валидация.
 */
final class CoreSec
{
    public static function headers(string $origin = ''): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        // CORS только для точного совпадения Origin (без «*», т.к. используются куки)
        if ($origin !== '' && ($_SERVER['HTTP_ORIGIN'] ?? '') === $origin) {
            header("Access-Control-Allow-Origin: $origin");
            header('Vary: Origin');
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Methods: GET,POST,PUT,PATCH,DELETE,OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type,X-CSRF-Token,Accept');
        }
    }

    public static function json(array $d, int $code = 200): never
    {
        http_response_code($code);
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function err(string $msg, int $code = 400, array $fields = []): never
    {
        self::json($fields ? ['error' => $msg, 'fields' => $fields] : ['error' => $msg], $code);
    }

    public static function session(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            ]);
            session_start();
        }
    }

    public static function csrfToken(): string
    {
        self::session();
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function checkCsrf(): void
    {
        self::session();
        $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($m, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $h = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            $s = $_SESSION['csrf'] ?? '';
            if (!is_string($h) || $s === '' || !hash_equals($s, $h)) {
                self::err('CSRF invalid', 403);
            }
        }
    }

    /** @return array{id:string,role:string,name:string} */
    public static function auth(): array
    {
        self::session();
        $u = $_SESSION['user'] ?? null;
        if (!is_array($u) || empty($u['id']) || empty($u['role'])) {
            self::err('Unauthorized', 401);
        }
        return $u;
    }

    public static function role(array $u, array $roles): void
    {
        if (!in_array((string) $u['role'], $roles, true)) {
            self::err('Forbidden', 403);
        }
    }

    public static function ownerOrAdmin(array $u, int|string|null $ownerId): void
    {
        if ((string) $u['role'] !== 'admin' && (string) $u['id'] !== (string) $ownerId) {
            self::err('Forbidden', 403);
        }
    }

    public static function intId(mixed $v, string $f = 'id'): int
    {
        if (filter_var($v, FILTER_VALIDATE_INT) === false || (int) $v <= 0) {
            self::err('Validation', 422, [$f => 'int > 0']);
        }
        return (int) $v;
    }

    /** Идентификаторы в sbor_mysql.sql — UUID (CHAR(36)). */
    public static function uuid(mixed $v, string $f = 'id'): string
    {
        if (!is_string($v) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v)) {
            self::err('Validation', 400, [$f => 'uuid']);
        }
        return strtolower($v);
    }

    public static function str(mixed $v, string $f, int $min = 1, int $max = 255): string
    {
        if (!is_string($v)) {
            self::err('Validation', 422, [$f => 'string']);
        }
        $t = trim($v);
        $l = mb_strlen($t);
        if ($l < $min || $l > $max) {
            self::err('Validation', 422, [$f => "$min..$max"]);
        }
        return $t;
    }

    public static function optStr(mixed $v, string $f, int $max = 2000): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return self::str($v, $f, 0, $max);
    }

    public static function email(mixed $v, string $f = 'email'): string
    {
        $t = self::str($v, $f, 3, 254);
        if (filter_var($t, FILTER_VALIDATE_EMAIL) === false) {
            self::err('Validation', 422, [$f => 'email']);
        }
        return mb_strtolower($t);
    }

    public static function num(mixed $v, string $f, float $min, float $max): float
    {
        if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
            self::err('Validation', 422, [$f => 'number']);
        }
        $n = (float) $v;
        if ($n < $min || $n > $max) {
            self::err('Validation', 422, [$f => "$min..$max"]);
        }
        return $n;
    }

    public static function dateTime(mixed $v, string $f): string
    {
        $t = self::str($v, $f, 10, 40);
        $ts = strtotime($t);
        if ($ts === false) {
            self::err('Validation', 422, [$f => 'datetime']);
        }
        return date('Y-m-d H:i:s', $ts);
    }

    public static function url(mixed $v, string $f): ?string
    {
        $t = self::optStr($v, $f, 2000);
        if ($t !== null && (filter_var($t, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $t))) {
            self::err('Validation', 422, [$f => 'http(s) url']);
        }
        return $t;
    }

    public static function enum(mixed $v, string $f, array $allowed): string
    {
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            self::err('Validation', 422, [$f => 'enum']);
        }
        return $v;
    }

    public static function sortCol(mixed $v, array $cols, string $def): string
    {
        return (is_string($v) && in_array($v, $cols, true)) ? $v : $def;
    }

    public static function newUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
