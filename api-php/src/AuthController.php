<?php

declare(strict_types=1);

namespace Sbor;

/** Регистрация, вход, выход и cookie-сессия. Пароли хранятся только как password_hash. */
final class AuthController
{
    public static function primaryRole(string $userId): string
    {
        $rows = Database::select('SELECT role FROM user_roles WHERE user_id = :id', ['id' => $userId]);
        $roles = array_column($rows, 'role');
        foreach (['admin', 'organizer'] as $role) {
            if (in_array($role, $roles, true)) return $role;
        }
        return 'user';
    }

    public static function register(array $b): never
    {
        $email = CoreSec::email($b['email'] ?? null);
        $password = CoreSec::password($b['password'] ?? null, 8);
        $name = CoreSec::str($b['full_name'] ?? null, 'full_name', 2, 100);
        if (Database::selectOne('SELECT id FROM accounts WHERE email = :e', ['e' => $email])) {
            CoreSec::err('Эта почта уже зарегистрирована', 422, ['email' => 'taken']);
        }

        $id = CoreSec::newUuid();
        $admins = array_filter(array_map('trim', explode(',', mb_strtolower((string) Env::get('ADMIN_EMAILS', '')))));
        $isAdmin = in_array($email, $admins, true);
        try {
            Database::tx(static function () use ($id, $email, $password, $name, $isAdmin): void {
                Database::execute('INSERT INTO profiles (id, full_name) VALUES (:id, :n)', ['id' => $id, 'n' => $name]);
                Database::execute('INSERT INTO accounts (id, email, password_hash) VALUES (:id, :e, :h)',
                    ['id' => $id, 'e' => $email, 'h' => password_hash($password, PASSWORD_DEFAULT)]);
                Database::execute('INSERT INTO user_roles (id, user_id, role) VALUES (:rid, :uid, \'user\')',
                    ['rid' => CoreSec::newUuid(), 'uid' => $id]);
                if ($isAdmin) {
                    Database::execute('INSERT INTO user_roles (id, user_id, role) VALUES (:rid, :uid, \'admin\')',
                        ['rid' => CoreSec::newUuid(), 'uid' => $id]);
                }
            });
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                CoreSec::err('Эта почта уже зарегистрирована', 422, ['email' => 'taken']);
            }
            throw $e;
        }
        self::startSession($id, $isAdmin ? 'admin' : 'user', $name);
        CoreSec::json(['user' => self::payload(CoreSec::auth())], 201);
    }

    public static function login(array $b): never
    {
        $email = CoreSec::email($b['email'] ?? null);
        $password = CoreSec::password($b['password'] ?? null, 1);
        $acc = Database::selectOne(
            'SELECT a.id, a.password_hash, p.full_name FROM accounts a JOIN profiles p ON p.id = a.id WHERE a.email = :e',
            ['e' => $email]
        );
        if ($acc === null || !password_verify($password, (string) $acc['password_hash'])) {
            CoreSec::err('Неверная почта или пароль', 401);
        }
        $admins = array_filter(array_map('trim', explode(',', mb_strtolower((string) Env::get('ADMIN_EMAILS', '')))));
        if (in_array($email, $admins, true)) {
            Database::execute('INSERT IGNORE INTO user_roles (id, user_id, role) VALUES (:rid, :uid, \'admin\')',
                ['rid' => CoreSec::newUuid(), 'uid' => (string) $acc['id']]);
        }
        self::startSession((string) $acc['id'], self::primaryRole((string) $acc['id']), (string) ($acc['full_name'] ?? ''));
        CoreSec::json(['user' => self::payload(CoreSec::auth())]);
    }

    public static function logout(): never
    {
        CoreSec::session();
        $_SESSION = [];
        session_regenerate_id(true);
        CoreSec::json(['ok' => true, 'csrfToken' => CoreSec::csrfToken()]);
    }

    /** Общедоступная проверка сессии: гость получает null, а не ошибку 401. */
    public static function session(): never
    {
        CoreSec::session();
        if (empty($_SESSION['user']['id'])) CoreSec::json(['user' => null]);
        CoreSec::json(['user' => self::payload(CoreSec::auth())]);
    }

    public static function me(): never
    {
        CoreSec::json(['user' => self::payload(CoreSec::auth())]);
    }

    private static function payload(array $u): array
    {
        $account = Database::selectOne('SELECT email FROM accounts WHERE id = :id', ['id' => $u['id']]);
        $rows = Database::select('SELECT role FROM user_roles WHERE user_id = :id', ['id' => $u['id']]);
        $owned = array_column($rows, 'role');
        $roles = array_values(array_filter(['admin', 'organizer', 'user'], static fn($r) => in_array($r, $owned, true)));
        if (!$roles) $roles = ['user'];
        return ['id' => $u['id'], 'email' => (string) ($account['email'] ?? ''), 'name' => $u['name'],
            'role' => $u['role'], 'roles' => $roles];
    }

    private static function startSession(string $id, string $role, string $name): void
    {
        CoreSec::session();
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => $id, 'role' => $role, 'name' => $name];
        unset($_SESSION['csrf']);
        CoreSec::csrfToken();
    }
}
