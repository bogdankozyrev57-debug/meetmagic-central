<?php

declare(strict_types=1);

namespace Sbor;

/** Афиша, CRUD мероприятий, атомарная запись, отзывы и статистика. */
final class EventsController
{
    private const COLS = 'id, organizer_id, title, description, category, starts_at, ends_at, venue_name,
                          address, lat, lng, capacity, price, cover_url, is_published, created_at';
    private const SORT = ['starts_at', 'title', 'price', 'created_at', 'capacity'];

    public static function list(array $q): never
    {
        $sql = 'SELECT ' . self::COLS . ' FROM events WHERE is_published = 1';
        $params = [];
        $search = is_string($q['q'] ?? null) ? mb_substr(trim($q['q']), 0, 100) : '';
        if ($search !== '') {
            $sql .= ' AND (title LIKE :s1 OR venue_name LIKE :s2 OR address LIKE :s3 OR description LIKE :s4)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params += ['s1' => $like, 's2' => $like, 's3' => $like, 's4' => $like];
        }
        if (isset($q['category']) && $q['category'] !== '') {
            $params['category'] = CoreSec::enum($q['category'], 'category', Validator::CATEGORIES);
            $sql .= ' AND category = :category';
        }
        $sort = CoreSec::sortCol($q['sort'] ?? null, self::SORT, 'starts_at');
        $dir = CoreSec::sortCol(is_string($q['dir'] ?? null) ? strtoupper($q['dir']) : null, ['ASC', 'DESC'], 'ASC');
        $limit = min(100, max(1, (int) ($q['limit'] ?? 100)));
        $page = min(1000000, max(1, (int) ($q['page'] ?? 1)));
        $sql .= " ORDER BY $sort $dir LIMIT :lim OFFSET :off";
        $params += ['lim' => $limit, 'off' => ($page - 1) * $limit];
        $rows = Database::select($sql, $params);
        CoreSec::json(['items' => array_map([Fmt::class, 'event'], $rows), 'page' => $page, 'limit' => $limit]);
    }

    public static function show(string $rawId): never
    {
        $id = CoreSec::uuid($rawId);
        $event = Database::selectOne('SELECT ' . self::COLS . ' FROM events WHERE id = :id', ['id' => $id]);
        if ($event === null) CoreSec::err('Мероприятие не найдено', 404);
        CoreSec::session();
        $u = !empty($_SESSION['user']['id']) ? CoreSec::auth() : null;
        if (!(bool) $event['is_published'] && ($u === null ||
            ($u['role'] !== 'admin' && (string) $event['organizer_id'] !== $u['id']))) {
            CoreSec::err('Мероприятие не найдено', 404);
        }
        $s = Database::selectOne(
            'SELECT (SELECT COUNT(*) FROM registrations WHERE event_id = :a AND status <> \'cancelled\') AS registered,
                    (SELECT ROUND(AVG(rating), 2) FROM reviews WHERE event_id = :b) AS avg_rating,
                    (SELECT COUNT(*) FROM reviews WHERE event_id = :c) AS reviews_count',
            ['a' => $id, 'b' => $id, 'c' => $id]
        );
        $event = Fmt::event($event);
        $event['free_seats'] = max(0, (int) $event['capacity'] - (int) $s['registered']);
        $event['rating'] = ['average' => $s['avg_rating'] !== null ? (float) $s['avg_rating'] : null,
            'total' => (int) $s['reviews_count']];
        CoreSec::json($event);
    }

    public static function create(array $b): never
    {
        $u = CoreSec::auth();
        $e = Validator::event($b);
        $e['id'] = CoreSec::newUuid();
        $e['organizer_id'] = $u['id'];
        Database::tx(static function () use ($e, $u): void {
            Database::execute(
                'INSERT INTO events (id, organizer_id, title, description, category, starts_at, ends_at, venue_name,
                                     address, lat, lng, capacity, price, cover_url, is_published)
                 VALUES (:id, :organizer_id, :title, :description, :category, :starts_at, :ends_at, :venue_name,
                         :address, :lat, :lng, :capacity, :price, :cover_url, :is_published)', $e);
            if (!in_array('organizer', array_column(Database::select(
                'SELECT role FROM user_roles WHERE user_id = :u', ['u' => $u['id']]), 'role'), true)) {
                Database::execute('INSERT IGNORE INTO user_roles (id, user_id, role) VALUES (:rid, :uid, \'organizer\')',
                    ['rid' => CoreSec::newUuid(), 'uid' => $u['id']]);
            }
        });
        CoreSec::json(['id' => $e['id']], 201);
    }

    public static function update(string $rawId, array $b): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['organizer', 'admin']);
        $id = CoreSec::uuid($rawId);
        self::ownerCheck($u, $id);
        self::save($id, Validator::event($b));
        CoreSec::json(['ok' => true]);
    }

    /** Частичное обновление для админ-панели: неизвестные поля игнорируются. */
    public static function patch(string $rawId, array $b): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['organizer', 'admin']);
        $id = CoreSec::uuid($rawId);
        self::ownerCheck($u, $id);
        $current = Database::selectOne('SELECT ' . self::COLS . ' FROM events WHERE id = :id', ['id' => $id]);
        if ($current === null) CoreSec::err('Мероприятие не найдено', 404);
        $allowed = ['title', 'description', 'category', 'starts_at', 'ends_at', 'venue_name', 'address',
            'lat', 'lng', 'capacity', 'price', 'cover_url', 'is_published'];
        $input = $current;
        foreach ($allowed as $field) if (array_key_exists($field, $b)) $input[$field] = $b[$field];
        self::save($id, Validator::event($input));
        CoreSec::json(['ok' => true]);
    }

    private static function save(string $id, array $e): void
    {
        $e['id'] = $id;
        Database::execute(
            'UPDATE events SET title=:title, description=:description, category=:category, starts_at=:starts_at,
                    ends_at=:ends_at, venue_name=:venue_name, address=:address, lat=:lat, lng=:lng,
                    capacity=:capacity, price=:price, cover_url=:cover_url, is_published=:is_published WHERE id=:id', $e);
    }

    public static function delete(string $rawId): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['organizer', 'admin']);
        $id = CoreSec::uuid($rawId);
        self::ownerCheck($u, $id);
        Database::execute('DELETE FROM events WHERE id = :id', ['id' => $id]);
        CoreSec::json(['ok' => true]);
    }

    public static function register(string $rawId): never
    {
        $u = CoreSec::auth();
        $id = CoreSec::uuid($rawId);
        $code = Database::tx(static function () use ($u, $id): string {
            $ev = Database::selectOne('SELECT capacity FROM events WHERE id=:id AND is_published=1 FOR UPDATE', ['id' => $id]);
            if ($ev === null) CoreSec::err('Мероприятие не найдено', 404);
            if (Database::selectOne('SELECT id FROM registrations WHERE event_id=:e AND user_id=:u',
                ['e' => $id, 'u' => $u['id']])) CoreSec::err('Вы уже записаны', 409);
            $taken = (int) Database::selectOne(
                'SELECT COUNT(*) c FROM registrations WHERE event_id=:e AND status<>\'cancelled\'', ['e' => $id])['c'];
            if ($taken >= (int) $ev['capacity']) CoreSec::err('Свободных мест нет', 409);
            $code = bin2hex(random_bytes(12));
            Database::execute('INSERT INTO registrations (id, event_id, user_id, ticket_code) VALUES (:id,:e,:u,:c)',
                ['id' => CoreSec::newUuid(), 'e' => $id, 'u' => $u['id'], 'c' => $code]);
            return $code;
        });
        CoreSec::json(['ticket_code' => $code], 201);
    }

    public static function reviews(string $rawId): never
    {
        $id = CoreSec::uuid($rawId);
        self::requirePublished($id);
        $rows = Database::select(
            'SELECT r.id, r.event_id, r.user_id, r.rating, r.comment, r.created_at,
                    COALESCE(p.full_name, :anon) AS author
               FROM reviews r LEFT JOIN profiles p ON p.id=r.user_id
              WHERE r.event_id=:id ORDER BY r.created_at DESC LIMIT 100', ['id' => $id, 'anon' => 'Участник']);
        foreach ($rows as &$r) {
            $r['rating'] = (int) $r['rating'];
            $r['created_at'] = Fmt::ts($r['created_at']);
        }
        CoreSec::json(['items' => $rows]);
    }

    public static function addReview(string $rawId, array $b): never
    {
        $u = CoreSec::auth();
        $id = CoreSec::uuid($rawId);
        self::requirePublished($id);
        $rating = CoreSec::intId($b['rating'] ?? null, 'rating');
        if ($rating > 5) CoreSec::err('Validation', 422, ['rating' => '1..5']);
        $comment = CoreSec::str($b['comment'] ?? null, 'comment', 3, 2000);
        if (!Database::selectOne('SELECT id FROM registrations WHERE event_id=:e AND user_id=:u',
            ['e' => $id, 'u' => $u['id']])) CoreSec::err('Отзыв могут оставить только участники', 403);
        Database::execute(
            'INSERT INTO reviews (id,event_id,user_id,rating,comment) VALUES (:id,:e,:u,:r,:c)
             ON DUPLICATE KEY UPDATE rating=VALUES(rating), comment=VALUES(comment)',
            ['id' => CoreSec::newUuid(), 'e' => $id, 'u' => $u['id'], 'r' => $rating, 'c' => $comment]);
        CoreSec::json(['ok' => true], 201);
    }

    public static function stats(string $rawId): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['organizer', 'admin']);
        $id = CoreSec::uuid($rawId);
        self::ownerCheck($u, $id);
        $row = Database::selectOne(
            'SELECT COUNT(*) AS registered, COUNT(checked_in_at) AS attended FROM registrations WHERE event_id=:id', ['id' => $id]);
        $reg = (int) $row['registered'];
        $att = (int) $row['attended'];
        CoreSec::json(['event_id' => $id, 'registered' => $reg, 'attended' => $att,
            'attendance_rate' => $reg > 0 ? round($att / $reg * 100, 1) : 0.0]);
    }

    private static function requirePublished(string $id): void
    {
        if (!Database::selectOne('SELECT id FROM events WHERE id=:id AND is_published=1', ['id' => $id])) {
            CoreSec::err('Мероприятие не найдено', 404);
        }
    }

    public static function ownerCheck(array $u, string $eventId): void
    {
        $ev = Database::selectOne('SELECT organizer_id FROM events WHERE id=:id', ['id' => $eventId]);
        if ($ev === null) CoreSec::err('Мероприятие не найдено', 404);
        CoreSec::ownerOrAdmin($u, $ev['organizer_id']);
    }
}
