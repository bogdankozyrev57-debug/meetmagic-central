<?php

declare(strict_types=1);

namespace Sbor;

/** Геокодирование, счётчики прав и приватные MySQL-копии на PHP-сервере. */
final class ToolsController
{
    private const BACKUP_DIR = __DIR__ . '/../storage/backups';

    public static function geocode(array $q): never
    {
        CoreSec::auth();
        $address = CoreSec::str($q['address'] ?? null, 'address', 3, 255);
        $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=' . rawurlencode($address);
        $ctx = stream_context_create(['http' => ['timeout' => 10,
            'header' => "User-Agent: sbor-events-app/1.0 (geocoding)\r\nAccept-Language: ru\r\n"]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) CoreSec::err('Сервис карт недоступен', 502);
        $rows = json_decode($raw, true);
        $first = is_array($rows) ? ($rows[0] ?? null) : null;
        if (!is_array($first)) CoreSec::json(['result' => null]);
        if (!isset($first['lat'], $first['lon']) || !is_numeric($first['lat']) || !is_numeric($first['lon'])) {
            CoreSec::err('Сервис карт вернул некорректный ответ', 502);
        }
        CoreSec::json(['result' => ['lat' => (float) $first['lat'], 'lng' => (float) $first['lon'],
            'displayName' => (string) ($first['display_name'] ?? '')]]);
    }

    public static function counts(): never
    {
        CoreSec::session();
        $u = !empty($_SESSION['user']['id']) ? CoreSec::auth() : null;
        $admin = $u !== null && $u['role'] === 'admin';
        $c = static fn(string $sql, array $p = []) => (int) Database::selectOne($sql, $p)['c'];
        $events = $admin ? $c('SELECT COUNT(*) c FROM events')
            : ($u ? $c('SELECT COUNT(*) c FROM events WHERE is_published=1 OR organizer_id=:u', ['u' => $u['id']])
                  : $c('SELECT COUNT(*) c FROM events WHERE is_published=1'));
        $regs = $u === null ? null : ($admin ? $c('SELECT COUNT(*) c FROM registrations')
            : $c('SELECT COUNT(*) c FROM registrations r JOIN events e ON e.id=r.event_id
                   WHERE r.user_id=:a OR e.organizer_id=:b', ['a' => $u['id'], 'b' => $u['id']]));
        $reviews = $c('SELECT COUNT(*) c FROM reviews');
        $roles = $u === null ? null : ($admin ? $c('SELECT COUNT(*) c FROM user_roles')
            : $c('SELECT COUNT(*) c FROM user_roles WHERE user_id=:u', ['u' => $u['id']]));
        CoreSec::json(['events' => $events, 'registrations' => $regs, 'reviews' => $reviews, 'roles' => $roles]);
    }

    public static function backups(): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        self::ensureBackupDir();
        $items = [];
        foreach (glob(self::BACKUP_DIR . '/*.sql') ?: [] as $path) {
            $items[] = ['name' => basename($path), 'created_at' => gmdate('Y-m-d\TH:i:s\Z', filemtime($path)),
                'size' => filesize($path)];
        }
        usort($items, static fn($a, $b) => strcmp($b['name'], $a['name']));
        CoreSec::json(['items' => $items]);
    }

    public static function createBackup(): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        self::ensureBackupDir();
        $name = 'sbor-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
        $sql = self::dumpSql();
        if (file_put_contents(self::BACKUP_DIR . '/' . $name, $sql, LOCK_EX) === false) {
            throw new \RuntimeException('Backup write failed');
        }
        CoreSec::json(['item' => ['name' => $name, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'size' => strlen($sql)]], 201);
    }

    public static function backupFile(string $name): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $path = self::backupPath($name);
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    public static function deleteBackup(string $name): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $path = self::backupPath($name);
        if (!unlink($path)) throw new \RuntimeException('Backup delete failed');
        CoreSec::json(['ok' => true]);
    }

    private static function ensureBackupDir(): void
    {
        if (!is_dir(self::BACKUP_DIR) && !mkdir(self::BACKUP_DIR, 0770, true) && !is_dir(self::BACKUP_DIR)) {
            throw new \RuntimeException('Backup directory unavailable');
        }
    }

    private static function backupPath(string $name): string
    {
        if (!preg_match('/^sbor-\d{8}-\d{6}-[0-9a-f]{6}\.sql$/', $name)) CoreSec::err('Not found', 404);
        $path = self::BACKUP_DIR . '/' . $name;
        if (!is_file($path)) CoreSec::err('Not found', 404);
        return $path;
    }

    private static function dumpSql(): string
    {
        $tables = [
            'profiles' => ['id', 'full_name', 'avatar_url', 'created_at'],
            'user_roles' => ['id', 'user_id', 'role', 'created_at'],
            'events' => ['id', 'organizer_id', 'title', 'description', 'category', 'starts_at', 'ends_at', 'venue_name',
                'address', 'lat', 'lng', 'capacity', 'price', 'cover_url', 'is_published', 'created_at', 'updated_at'],
            'registrations' => ['id', 'event_id', 'user_id', 'ticket_code', 'status', 'checked_in_at', 'created_at'],
            'reviews' => ['id', 'event_id', 'user_id', 'rating', 'comment', 'created_at'],
            'error_logs' => ['id', 'created_at', 'user_id', 'source', 'message', 'stack', 'url', 'user_agent'],
        ];
        $pdo = Database::connection();
        $out = "-- Копия «Сбор» от " . gmdate('Y-m-d H:i:s') . " UTC; пароли не включены\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($tables as $table => $cols) {
            $out .= "\n-- $table\nDELETE FROM `$table`;\n";
            foreach (Database::select('SELECT `' . implode('`,`', $cols) . "` FROM `$table`") as $row) {
                $vals = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                $out .= "INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ");\n";
            }
        }
        return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
    }
}
