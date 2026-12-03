<?php

declare(strict_types=1);

namespace Sbor;

/** Личный кабинет: профиль, аватар, билеты, свои мероприятия, отмена регистрации. */
final class MeController
{
    private const AVATAR_DIR = __DIR__ . '/../uploads/avatars';
    private const AVATAR_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public static function profile(): never
    {
        $u = CoreSec::auth();
        $p = Database::selectOne('SELECT full_name, avatar_url FROM profiles WHERE id = :id', ['id' => $u['id']]);
        $tickets = Database::selectOne('SELECT COUNT(*) c FROM registrations WHERE user_id = :id', ['id' => $u['id']]);
        $events = Database::selectOne('SELECT COUNT(*) c FROM events WHERE organizer_id = :id', ['id' => $u['id']]);
        CoreSec::json([
            'full_name' => (string) ($p['full_name'] ?? ''),
            'has_avatar' => !empty($p['avatar_url']),
            'avatar_version' => (string) ($p['avatar_url'] ?? ''),
            'tickets' => (int) $tickets['c'],
            'events' => (int) $events['c'],
        ]);
    }

    public static function updateProfile(array $b): never
    {
        $u = CoreSec::auth();
        $name = CoreSec::str($b['full_name'] ?? null, 'full_name', 1, 100);
        Database::execute('UPDATE profiles SET full_name = :n WHERE id = :id', ['n' => $name, 'id' => $u['id']]);
        CoreSec::json(['ok' => true]);
    }

    public static function uploadAvatar(): never
    {
        $u = CoreSec::auth();
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            CoreSec::err('Validation', 422, ['file' => 'required']);
        }
        if ((int) $f['size'] > 2 * 1024 * 1024) {
            CoreSec::err('Validation', 422, ['file' => 'max 2MB']);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $f['tmp_name']);
        if (!is_string($mime) || !isset(self::AVATAR_TYPES[$mime])) {
            CoreSec::err('Validation', 422, ['file' => 'image']);
        }
        if (!is_dir(self::AVATAR_DIR)) {
            mkdir(self::AVATAR_DIR, 0775, true);
        }
        self::removeFiles($u['id']);
        $name = $u['id'] . '.' . self::AVATAR_TYPES[$mime];
        if (!move_uploaded_file((string) $f['tmp_name'], self::AVATAR_DIR . '/' . $name)) {
            throw new \RuntimeException('avatar move failed');
        }
        $version = $name . '?v=' . time();
        Database::execute('UPDATE profiles SET avatar_url = :a WHERE id = :id', ['a' => $version, 'id' => $u['id']]);
        CoreSec::json(['ok' => true]);
    }

    public static function deleteAvatar(): never
    {
        $u = CoreSec::auth();
        self::removeFiles($u['id']);
        Database::execute('UPDATE profiles SET avatar_url = NULL WHERE id = :id', ['id' => $u['id']]);
        CoreSec::json(['ok' => true]);
    }

    /** Файл аватара отдаётся только владельцу (как в прежних правилах доступа). */
    public static function avatar(): never
    {
        $u = CoreSec::auth();
        foreach (self::AVATAR_TYPES as $mime => $ext) {
            $path = self::AVATAR_DIR . '/' . $u['id'] . '.' . $ext;
            if (is_file($path)) {
                header('Content-Type: ' . $mime);
                header('Cache-Control: private, max-age=600');
                readfile($path);
                exit;
            }
        }
        CoreSec::err('Not found', 404);
    }

    public static function tickets(): never
    {
        $u = CoreSec::auth();
        $rows = Database::select(
            'SELECT r.id, r.event_id, r.user_id, r.ticket_code, r.status, r.checked_in_at, r.created_at,
                    e.title, e.starts_at, e.venue_name, e.address, e.category, e.capacity, e.price, e.description,
                    e.organizer_id, e.ends_at, e.lat, e.lng, e.cover_url, e.is_published, e.created_at AS e_created
               FROM registrations r JOIN events e ON e.id = r.event_id
              WHERE r.user_id = :u ORDER BY r.created_at DESC',
            ['u' => $u['id']]
        );
        $items = array_map(static function (array $r): array {
            $reg = Fmt::reg(['id' => $r['id'], 'event_id' => $r['event_id'], 'user_id' => $r['user_id'],
                'ticket_code' => $r['ticket_code'], 'status' => $r['status'],
                'checked_in_at' => $r['checked_in_at'], 'created_at' => $r['created_at']]);
            $ev = Fmt::event(['id' => $r['event_id'], 'organizer_id' => $r['organizer_id'], 'title' => $r['title'],
                'description' => $r['description'], 'category' => $r['category'], 'starts_at' => $r['starts_at'],
                'ends_at' => $r['ends_at'], 'venue_name' => $r['venue_name'], 'address' => $r['address'],
                'lat' => $r['lat'], 'lng' => $r['lng'], 'capacity' => $r['capacity'], 'price' => $r['price'],
                'cover_url' => $r['cover_url'], 'is_published' => $r['is_published'], 'created_at' => $r['e_created']]);
            return ['registration' => $reg, 'event' => $ev];
        }, $rows);
        CoreSec::json(['items' => $items]);
    }

    /** Своя регистрация на мероприятие (или null). */
    public static function registration(string $rawId): never
    {
        $u = CoreSec::auth();
        $id = CoreSec::uuid($rawId);
        $r = Database::selectOne(
            'SELECT id, event_id, user_id, ticket_code, status, checked_in_at, created_at FROM registrations
              WHERE event_id = :e AND user_id = :u',
            ['e' => $id, 'u' => $u['id']]
        );
        CoreSec::json(['registration' => $r ? Fmt::reg($r) : null]);
    }

    public static function cancelRegistration(string $rawId): never
    {
        $u = CoreSec::auth();
        $id = CoreSec::uuid($rawId);
        $r = Database::selectOne('SELECT user_id FROM registrations WHERE id = :id', ['id' => $id]);
        if ($r === null) {
            CoreSec::err('Регистрация не найдена', 404);
        }
        if ((string) $r['user_id'] !== $u['id']) {
            CoreSec::err('Forbidden', 403);
        }
        Database::execute('DELETE FROM registrations WHERE id = :id', ['id' => $id]);
        CoreSec::json(['ok' => true]);
    }

    public static function events(): never
    {
        $u = CoreSec::auth();
        $rows = Database::select(
            'SELECT id, organizer_id, title, description, category, starts_at, ends_at, venue_name, address, lat, lng,
                    capacity, price, cover_url, is_published, created_at
               FROM events WHERE organizer_id = :u ORDER BY starts_at ASC',
            ['u' => $u['id']]
        );
        CoreSec::json(['items' => array_map([Fmt::class, 'event'], $rows)]);
    }

    /** Мероприятие с участниками и отзывами — организатор своего события или admin. */
    public static function manage(string $rawId): never
    {
        $u = CoreSec::auth();
        $id = CoreSec::uuid($rawId);
        EventsController::ownerCheck($u, $id);
        $event = Database::selectOne(
            'SELECT id, organizer_id, title, description, category, starts_at, ends_at, venue_name, address, lat, lng,
                    capacity, price, cover_url, is_published, created_at FROM events WHERE id = :id',
            ['id' => $id]
        );
        $regs = Database::select(
            'SELECT r.id, r.event_id, r.user_id, r.ticket_code, r.status, r.checked_in_at, r.created_at,
                    COALESCE(p.full_name, :anon) AS attendee
               FROM registrations r LEFT JOIN profiles p ON p.id = r.user_id
              WHERE r.event_id = :id ORDER BY r.created_at DESC',
            ['id' => $id, 'anon' => 'Участник']
        );
        $reviews = Database::select(
            'SELECT id, event_id, user_id, rating, comment, created_at FROM reviews WHERE event_id = :id',
            ['id' => $id]
        );
        CoreSec::json([
            'event' => Fmt::event($event ?? []),
            'registrations' => array_map(static fn($r) => Fmt::reg($r) + ['rating' => null], $regs),
            'reviews' => array_map(static function ($r) {
                $r['rating'] = (int) $r['rating'];
                $r['created_at'] = Fmt::ts($r['created_at']);
                return $r;
            }, $reviews),
        ]);
    }
}
