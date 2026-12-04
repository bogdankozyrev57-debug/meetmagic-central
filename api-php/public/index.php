<?php

declare(strict_types=1);

/** PHP REST API «Сбор»: MySQL, cookie-сессии, CSRF и безопасные JSON-ошибки. */
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Sbor\\')) {
        $file = dirname(__DIR__) . '/src/' . substr($class, 5) . '.php';
        if (is_readable($file)) require_once $file;
    }
});

use Sbor\AdminController as Admin;
use Sbor\AuthController as Auth;
use Sbor\CheckinController as Checkin;
use Sbor\CoreSec;
use Sbor\Env;
use Sbor\EventsController as Events;
use Sbor\LogsController as Logs;
use Sbor\MeController as Me;
use Sbor\ToolsController as Tools;

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
CoreSec::headers((string) Env::get('FRONTEND_ORIGIN', 'http://localhost:8080'));
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$base = str_ends_with($scriptName, '/index.php') ? rtrim(dirname($scriptName), '/') : '';
if ($base !== '' && str_starts_with($path, $base . '/')) $path = substr($path, strlen($base));
$path = '/' . trim(preg_replace('#^/index\.php#', '', $path), '/');

$body = [];
try {
    CoreSec::checkCsrf();
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $raw = file_get_contents('php://input') ?: '';
        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        if ($raw !== '' && str_starts_with(strtolower($contentType), 'application/json')) {
            $body = json_decode($raw, true);
            if (!is_array($body) || !str_starts_with(ltrim($raw), '{')) CoreSec::err('Invalid JSON', 400);
        }
    }
} catch (Throwable $e) {
    error_log('[sbor-api] ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    CoreSec::err('Внутренняя ошибка сервиса', 500);
}

const U = '([0-9a-fA-F-]{36})';
const BACKUP = '(sbor-[0-9]{8}-[0-9]{6}-[0-9a-f]{6}\.sql)';
$routes = [
    ['GET', '#^/(api/)?health$#', fn() => CoreSec::json(['status' => 'ok'])],
    ['GET', '#^/(api/)?csrf$#', fn() => CoreSec::json(['csrfToken' => CoreSec::csrfToken()])],
    ['POST', '#^/api/auth/register$#', fn() => Auth::register($body)],
    ['POST', '#^/api/auth/login$#', fn() => Auth::login($body)],
    ['POST', '#^/api/auth/logout$#', fn() => Auth::logout()],
    ['GET', '#^/api/auth/session$#', fn() => Auth::session()],
    ['GET', '#^/api/auth/me$#', fn() => Auth::me()],

    ['GET', '#^/api/events$#', fn() => Events::list($_GET)],
    ['POST', '#^/api/events$#', fn() => Events::create($body)],
    ['GET', '#^/api/events/' . U . '$#', fn($id) => Events::show($id)],
    ['PUT', '#^/api/events/' . U . '$#', fn($id) => Events::update($id, $body)],
    ['PATCH', '#^/api/events/' . U . '$#', fn($id) => Events::patch($id, $body)],
    ['DELETE', '#^/api/events/' . U . '$#', fn($id) => Events::delete($id)],
    ['POST', '#^/api/events/' . U . '/register$#', fn($id) => Events::register($id)],
    ['GET', '#^/api/events/' . U . '/reviews$#', fn($id) => Events::reviews($id)],
    ['POST', '#^/api/events/' . U . '/reviews$#', fn($id) => Events::addReview($id, $body)],
    ['GET', '#^/api/events/' . U . '/stats$#', fn($id) => Events::stats($id)],

    ['GET', '#^/api/me/profile$#', fn() => Me::profile()],
    ['PATCH', '#^/api/me/profile$#', fn() => Me::updateProfile($body)],
    ['GET', '#^/api/me/avatar$#', fn() => Me::avatar()],
    ['POST', '#^/api/me/avatar$#', fn() => Me::uploadAvatar()],
    ['DELETE', '#^/api/me/avatar$#', fn() => Me::deleteAvatar()],
    ['GET', '#^/api/me/tickets$#', fn() => Me::tickets()],
    ['GET', '#^/api/me/events$#', fn() => Me::events()],
    ['GET', '#^/api/me/events/' . U . '$#', fn($id) => Me::manage($id)],
    ['GET', '#^/api/me/registrations/' . U . '$#', fn($eventId) => Me::registration($eventId)],
    ['DELETE', '#^/api/registrations/' . U . '$#', fn($id) => Me::cancelRegistration($id)],

    ['POST', '#^/api/checkin$#', fn() => Checkin::checkin($body)],
    ['GET', '#^/api/report/attendance\.csv$#', fn() => Checkin::attendanceReport()],
    ['GET', '#^/api/geocode$#', fn() => Tools::geocode($_GET)],
    ['GET', '#^/api/access/counts$#', fn() => Tools::counts()],

    ['GET', '#^/api/admin/events$#', fn() => Admin::events($_GET)],
    ['GET', '#^/api/admin/users$#', fn() => Admin::users($_GET)],
    ['PATCH', '#^/api/admin/users/' . U . '/role$#', fn($id) => Admin::setRole($id, $body)],
    ['POST', '#^/api/admin/sync$#', fn() => Admin::sync()],
    ['POST', '#^/api/logs$#', fn() => Logs::add($body)],
    ['GET', '#^/api/admin/logs$#', fn() => Logs::list($_GET)],
    ['DELETE', '#^/api/admin/logs/' . U . '$#', fn($id) => Logs::delete($id)],
    ['GET', '#^/api/admin/backups$#', fn() => Tools::backups()],
    ['POST', '#^/api/admin/backups$#', fn() => Tools::createBackup()],
    ['GET', '#^/api/admin/backups/' . BACKUP . '$#', fn($name) => Tools::backupFile($name)],
    ['DELETE', '#^/api/admin/backups/' . BACKUP . '$#', fn($name) => Tools::deleteBackup($name)],
];

try {
    foreach ($routes as [$m, $re, $handler]) {
        if ($m === $method && preg_match($re, $path, $matches)) {
            $args = array_values(array_filter(array_slice($matches, 1), static fn($a) => $a !== '' && $a !== 'api/'));
            $handler(...$args);
        }
    }
    CoreSec::err('Not found', 404);
} catch (Throwable $e) {
    error_log('[sbor-api] ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    CoreSec::err('Внутренняя ошибка сервиса', 500);
}
