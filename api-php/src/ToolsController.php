<?php

declare(strict_types=1);

namespace Sbor;

/** Геокодирование (OpenStreetMap Nominatim), счётчики для страницы «Права», SQL-копия базы. */
final class ToolsController
{
    public static function geocode(array $q): never
    {
        CoreSec::auth();
        $address = CoreSec::str($q['address'] ?? null, 'address', 3, 255);
        $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=' . rawurlencode($address);
        $ctx = stream_context_create(['http' => [
            'timeout' => 10,
            'header' => "User-Agent: sbor-events-app/1.0 (geocoding)\r\nAccept-Language: ru\r\n",
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            CoreSec::err('Сервис карт недоступен', 502);
        }
        $rows = json_decode($raw, true);
        $first = is_array($rows) ? ($rows[0] ?? null) : null;
        if (!is_array($first)) {
            CoreSec::json(['result' => null]);
        }
        CoreSec::json(['result' => ['lat' => (float) $first['lat'], 'lng' => (float) $first['lon'],
            'displayName' => (string) ($first['display_name'] ?? '')]]);
    }

    /** Те же ограничения, что и раньше: гость видит опубликованные события и отзывы, остальное — по роли. */
    public static function counts(): never
    {
        CoreSec::session();
        $u = null;
        if (!empty($_SESSION['user']['id'])) {
            $u = CoreSec::auth();
        }
        $admin = $u !== null && $u['role'] === 'admin';
        $c = static fn(string $sql, array $p = []) => (int) Database::selectOne($sql, $p)['c'];
        $events = $admin ? $c('SELECT COUNT(*) c FROM events')
            : ($u ? $c('SELECT COUNT(*) c FROM events WHERE is_published = 1 OR organizer_id = :u', ['u' => $u['id']])
                  : $c('SELECT COUNT(*) c FROM events WHERE is_published = 1'));
        $regs = $u === null ? null : ($admin ? $c('SELECT COUNT(*) c FROM registrations')
            : $c('SELECT COUNT(*) c FROM registrations r JOIN events e ON e.id = r.event_id
                   WHERE r.user_id = :a OR e.organizer_id = :b', ['a' => $u['id'], 'b' => $u['id']]));
        $reviews = $c('SELECT COUNT(*) c FROM reviews');
        $roles = $u === null ? null : ($admin ? $c('SELECT COUNT(*) c FROM user_roles')
            : $c('SELECT COUNT(*) c FROM user_roles WHERE user_id = :u', ['u' => $u['id']]));
        CoreSec::json(['events' => $events, 'registrations' => $regs, 'reviews' => $reviews, 'roles' => $roles]);
    }

    /** SQL-копия данных (без паролей) для импорта в phpMyAdmin — только admin. */
    public static function backup(): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $tables = [
            'profiles' => ['id', 'full_name', 'avatar_url', 'created_at'],
            'user_roles' => ['id', 'user_id', 'role', 'created_at'],
            'events' => ['id', 'organizer_id', 'title', 'description', 'category', 'starts_at', 'ends_at', 'venue_name',
                'address', 'lat', 'lng', 'capacity', 'price', 'cover_url', 'is_published', 'created_at', 'updated_at'],
            'registrations' => ['id', 'event_id', 'user_id', 'ticket_code', 'status', 'checked_in_at', 'created_at'],
            'reviews' => ['id', 'event_id', 'user_id', 'rating', 'comment', 'created_at'],
        ];
        $pdo = Database::connection();
        $out = "-- Копия данных «Сбор» от " . gmdate('Y-m-d H:i:s') . " UTC (без паролей)\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($tables as $t => $cols) {
            $out .= "\n-- $t\nDELETE FROM `$t`;\n";
            foreach (Database::select('SELECT `' . implode('`,`', $cols) . "` FROM `$t`") as $row) {
                $vals = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                $out .= "INSERT INTO `$t` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ");\n";
            }
        }
        $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="sbor-' . gmdate('Ymd-His') . '.sql"');
        echo $out;
        exit;
    }
}
