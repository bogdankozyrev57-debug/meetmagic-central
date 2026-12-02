<?php

declare(strict_types=1);

/**
 * Точка входа PHP REST API «Сбор» (MySQL / XAMPP).
 * Порядок: заголовки + CORS (точный Origin) -> CSRF для изменяющих методов -> маршрут.
 * Ошибки БД и trace пишутся только в error_log, клиент получает общий текст.
 */

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Sbor\\')) {
        $file = dirname(__DIR__) . '/src/' . substr($class, 5) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
});

use Sbor\AdminController as Admin;
use Sbor\AuthController as Auth;
use Sbor\CheckinController as Checkin;
use Sbor\CoreSec;
use Sbor\Env;
use Sbor\EventsController as Events;

ini_set('display_errors', '0');
CoreSec::headers((string) Env::get('FRONTEND_ORIGIN', 'http://localhost:8080'));

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Путь относительно папки public (работает и в http://localhost/my-api/api-php/public)
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
// Встроенный PHP router для .csv может поставить SCRIPT_NAME равным URL отчёта.
$base = str_ends_with($scriptName, '/index.php') ? rtrim(dirname($scriptName), '/') : '';
if ($base !== '' && str_starts_with($path, $base . '/')) {
    $path = substr($path, strlen($base));
}
$path = '/' . trim(preg_replace('#^/index\.php#', '', $path), '/');

$body = [];
try {
    CoreSec::checkCsrf();
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw !== '') {
            $body = json_decode($raw, true);
            if (!is_array($body) || !str_starts_with(ltrim($raw), '{')) {
                CoreSec::err('Invalid JSON', 400);
            }
        }
    }
} catch (Throwable $e) {
    error_log('[sbor-api] ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    CoreSec::err('Внутренняя ошибка сервиса', 500);
}

const U = '([0-9a-fA-F-]{36})';
$routes = [
    ['GET', '#^/(api/)?health$#', fn() => CoreSec::json(['status' => 'ok'])],
    ['GET', '#^/(api/)?csrf$#', fn() => CoreSec::json(['csrfToken' => CoreSec::csrfToken()])],
    ['POST', '#^/api/auth/register$#', fn() => Auth::register($body)],
    ['POST', '#^/api/auth/login$#', fn() => Auth::login($body)],
    ['POST', '#^/api/auth/logout$#', fn() => Auth::logout()],
    ['GET', '#^/api/auth/me$#', fn() => Auth::me()],
    ['GET', '#^/api/events$#', fn() => Events::list($_GET)],
    ['POST', '#^/api/events$#', fn() => Events::create($body)],
    ['GET', '#^/api/events/' . U . '$#', fn($id) => Events::show($id)],
    ['PUT', '#^/api/events/' . U . '$#', fn($id) => Events::update($id, $body)],
    ['DELETE', '#^/api/events/' . U . '$#', fn($id) => Events::delete($id)],
    ['POST', '#^/api/events/' . U . '/register$#', fn($id) => Events::register($id)],
    ['GET', '#^/api/events/' . U . '/reviews$#', fn($id) => Events::reviews($id)],
    ['POST', '#^/api/events/' . U . '/reviews$#', fn($id) => Events::addReview($id, $body)],
    ['GET', '#^/api/events/' . U . '/stats$#', fn($id) => Events::stats($id)],
    ['POST', '#^/api/checkin$#', fn() => Checkin::checkin($body)],
    ['GET', '#^/api/report/attendance\.csv$#', fn() => Checkin::attendanceReport()],
    ['GET', '#^/api/admin/users$#', fn() => Admin::users($_GET)],
    ['PATCH', '#^/api/admin/users/' . U . '/role$#', fn($id) => Admin::setRole($id, $body)],
    ['POST', '#^/api/admin/sync$#', fn() => Admin::sync()],
];

try {
    foreach ($routes as [$m, $re, $handler]) {
        if ($m === $method && preg_match($re, $path, $mm)) {
            $args = array_values(array_filter(array_slice($mm, 1), static fn($a) => $a !== '' && $a !== 'api/'));
            $handler(...$args);
        }
    }
    CoreSec::err('Not found', 404);
} catch (Throwable $e) {
    error_log('[sbor-api] ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    CoreSec::err('Внутренняя ошибка сервиса', 500);
}
