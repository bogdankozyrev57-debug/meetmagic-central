<?php

declare(strict_types=1);

namespace Sbor;

/** Управление пользователями и ролями — только admin. */
final class AdminController
{
    public static function users(array $q): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $sort = CoreSec::sortCol($q['sort'] ?? null, ['created_at', 'full_name', 'email'], 'created_at');
        $dir = CoreSec::sortCol(strtoupper((string) ($q['dir'] ?? '')), ['ASC', 'DESC'], 'DESC');
        $rows = Database::select(
            "SELECT p.id, p.full_name, a.email, p.created_at,
                    GROUP_CONCAT(r.role ORDER BY r.role) AS roles
               FROM profiles p LEFT JOIN accounts a ON a.id = p.id
               LEFT JOIN user_roles r ON r.user_id = p.id
              GROUP BY p.id, p.full_name, a.email, p.created_at
              ORDER BY $sort $dir LIMIT 500"
        );
        CoreSec::json(['items' => $rows]);
    }

    public static function setRole(string $rawId, array $b): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['admin']);
        $id = CoreSec::uuid($rawId);
        $role = CoreSec::enum($b['role'] ?? null, 'role', Validator::ROLES);
        $grant = filter_var($b['grant'] ?? true, FILTER_VALIDATE_BOOL);
        if ($id === $u['id'] && $role === 'admin' && !$grant) {
            CoreSec::err('Нельзя снять роль admin с себя', 422);
        }
        if (!Database::selectOne('SELECT id FROM profiles WHERE id = :id', ['id' => $id])) {
            CoreSec::err('Пользователь не найден', 404);
        }
        if ($grant) {
            Database::execute('INSERT IGNORE INTO user_roles (id, user_id, role) VALUES (:rid, :uid, :r)',
                ['rid' => CoreSec::newUuid(), 'uid' => $id, 'r' => $role]);
        } else {
            Database::execute('DELETE FROM user_roles WHERE user_id = :uid AND role = :r', ['uid' => $id, 'r' => $role]);
        }
        CoreSec::json(['ok' => true]);
    }

    public static function sync(): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        try {
            CoreSec::json(['message' => Sync::run()]);
        } catch (\Throwable $e) {
            error_log('[sbor-sync] ' . $e->getMessage());
            CoreSec::err('Синхронизация не удалась', 502);
        }
    }
}
