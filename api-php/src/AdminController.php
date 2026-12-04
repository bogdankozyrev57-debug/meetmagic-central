<?php

declare(strict_types=1);

namespace Sbor;

/** Администрирование: все мероприятия, пользователи и роли. */
final class AdminController
{
    public static function events(array $q): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $where = 'WHERE 1=1';
        $params = [];
        $search = is_string($q['q'] ?? null) ? mb_substr(trim($q['q']), 0, 100) : '';
        if ($search !== '') {
            $where .= ' AND (title LIKE :s1 OR venue_name LIKE :s2 OR address LIKE :s3)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params += ['s1' => $like, 's2' => $like, 's3' => $like];
        }
        if (($q['category'] ?? 'all') !== 'all') {
            $params['cat'] = CoreSec::enum($q['category'] ?? null, 'category', Validator::CATEGORIES);
            $where .= ' AND category=:cat';
        }
        $status = CoreSec::sortCol($q['status'] ?? null, ['all', 'published', 'hidden'], 'all');
        if ($status !== 'all') {
            $params['published'] = $status === 'published' ? 1 : 0;
            $where .= ' AND is_published=:published';
        }
        $sort = CoreSec::sortCol($q['sort'] ?? null, ['starts_at', 'title', 'price', 'created_at', 'capacity'], 'starts_at');
        $dir = CoreSec::sortCol(is_string($q['dir'] ?? null) ? strtoupper($q['dir']) : null, ['ASC', 'DESC'], 'DESC');
        $limit = min(100, max(1, (int) ($q['limit'] ?? 10)));
        $page = min(1000000, max(1, (int) ($q['page'] ?? 1)));
        $params['lim'] = $limit;
        $params['off'] = ($page - 1) * $limit;
        $rows = Database::select('SELECT id,organizer_id,title,description,category,starts_at,ends_at,venue_name,address,
            lat,lng,capacity,price,cover_url,is_published,created_at FROM events ' . $where .
            " ORDER BY $sort $dir LIMIT :lim OFFSET :off", $params);
        unset($params['lim'], $params['off']);
        $total = (int) Database::selectOne('SELECT COUNT(*) c FROM events ' . $where, $params)['c'];
        CoreSec::json(['items' => array_map([Fmt::class, 'event'], $rows), 'total' => $total]);
    }

    public static function users(array $q): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $where = 'WHERE 1=1';
        $params = [];
        $search = is_string($q['q'] ?? null) ? mb_substr(trim($q['q']), 0, 100) : '';
        if ($search !== '') {
            $where .= ' AND (p.full_name LIKE :s1 OR a.email LIKE :s2)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params += ['s1' => $like, 's2' => $like];
        }
        $sortCol = CoreSec::sortCol($q['sort'] ?? null, ['created_at', 'full_name', 'email'], 'created_at');
        $sort = ['created_at' => 'p.created_at', 'full_name' => 'p.full_name', 'email' => 'a.email'][$sortCol];
        $dir = CoreSec::sortCol(is_string($q['dir'] ?? null) ? strtoupper($q['dir']) : null, ['ASC', 'DESC'], 'DESC');
        $limit = min(100, max(1, (int) ($q['limit'] ?? 10)));
        $page = min(1000000, max(1, (int) ($q['page'] ?? 1)));
        $listParams = $params + ['lim' => $limit, 'off' => ($page - 1) * $limit];
        $rows = Database::select(
            'SELECT p.id,p.full_name,a.email,p.created_at,GROUP_CONCAT(r.role ORDER BY r.role) AS roles
               FROM profiles p LEFT JOIN accounts a ON a.id=p.id LEFT JOIN user_roles r ON r.user_id=p.id ' .
            $where . " GROUP BY p.id,p.full_name,a.email,p.created_at ORDER BY $sort $dir LIMIT :lim OFFSET :off",
            $listParams);
        $total = (int) Database::selectOne(
            'SELECT COUNT(*) c FROM profiles p LEFT JOIN accounts a ON a.id=p.id ' . $where, $params)['c'];
        foreach ($rows as &$r) {
            $r['created_at'] = Fmt::ts($r['created_at']);
            $r['roles'] = $r['roles'] ? explode(',', (string) $r['roles']) : [];
        }
        CoreSec::json(['items' => $rows, 'total' => $total]);
    }

    public static function setRole(string $rawId, array $b): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['admin']);
        $id = CoreSec::uuid($rawId);
        $role = CoreSec::enum($b['role'] ?? null, 'role', Validator::ROLES);
        $grant = CoreSec::boolean($b['grant'] ?? true, 'grant');
        if ($id === $u['id'] && $role === 'admin' && !$grant) {
            CoreSec::err('Нельзя снять роль admin с себя', 422);
        }
        if (!Database::selectOne('SELECT id FROM profiles WHERE id=:id', ['id' => $id])) {
            CoreSec::err('Пользователь не найден', 404);
        }
        if ($grant) {
            Database::execute('INSERT IGNORE INTO user_roles (id,user_id,role) VALUES (:rid,:uid,:r)',
                ['rid' => CoreSec::newUuid(), 'uid' => $id, 'r' => $role]);
        } else {
            Database::execute('DELETE FROM user_roles WHERE user_id=:uid AND role=:r', ['uid' => $id, 'r' => $role]);
        }
        CoreSec::json(['ok' => true]);
    }

    public static function sync(): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        CoreSec::err('Импорт облачного SQL отключён для сохранения локальных аккаунтов', 410);
    }
}
