<?php

declare(strict_types=1);

namespace Sbor;

/** Журнал ошибок клиента: запись — любой посетитель (с ограничением длины), чтение и удаление — admin. */
final class LogsController
{
    public static function add(array $b): never
    {
        CoreSec::session();
        $uid = $_SESSION['user']['id'] ?? null;
        Database::execute(
            'INSERT INTO error_logs (id, user_id, source, message, stack, url, user_agent)
             VALUES (:id, :u, :s, :m, :st, :url, :ua)',
            [
                'id' => CoreSec::newUuid(),
                'u' => is_string($uid) ? $uid : null,
                's' => CoreSec::str($b['source'] ?? 'client', 'source', 1, 64),
                'm' => CoreSec::str($b['message'] ?? null, 'message', 1, 2000),
                'st' => CoreSec::optStr($b['stack'] ?? null, 'stack', 10000),
                'url' => CoreSec::optStr($b['url'] ?? null, 'url', 2000),
                'ua' => CoreSec::optStr($b['user_agent'] ?? null, 'user_agent', 500),
            ]
        );
        CoreSec::json(['ok' => true], 201);
    }

    public static function list(array $q): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        $limit = min(100, max(1, (int) ($q['limit'] ?? 10)));
        $page = min(1000000, max(1, (int) ($q['page'] ?? 1)));
        $rows = Database::select(
            'SELECT id, created_at, source, message, stack, url, user_agent FROM error_logs
              ORDER BY created_at DESC LIMIT :lim OFFSET :off',
            ['lim' => $limit, 'off' => ($page - 1) * $limit]
        );
        $total = (int) Database::selectOne('SELECT COUNT(*) c FROM error_logs')['c'];
        foreach ($rows as &$r) {
            $r['created_at'] = Fmt::ts($r['created_at']);
        }
        CoreSec::json(['items' => $rows, 'total' => $total]);
    }

    public static function delete(string $rawId): never
    {
        CoreSec::role(CoreSec::auth(), ['admin']);
        Database::execute('DELETE FROM error_logs WHERE id = :id', ['id' => CoreSec::uuid($rawId)]);
        CoreSec::json(['ok' => true]);
    }
}
