<?php

declare(strict_types=1);

namespace Sbor;

/** Регистрация, вход, выход, текущий пользователь (сессия HttpOnly + SameSite=Lax). */
final class AuthController
{
    /** Главная роль пользователя: admin > organizer > user. */
    public static function primaryRole(string $userId): string
    {
        $rows = Database::select('SELECT role FROM user_roles WHERE user_id = :id', ['id' => $userId]);
        $roles = array_column($rows, 'role');
        foreach (['admin', 'organizer'] as $r) {
            if (in_array($r, $roles, true)) {
                return $r;
            }
        }
        return 'user';
    }

    public static function register(array $b): never
    {
        $email = CoreSec::email($b['email'] ?? null);
        $password = CoreSec::password($b['password'] ?? null, 8);
        $name = CoreSec::str($b['full_name'] ?? null, 'full_name', 2, 100);

        if (Database::selectOne('SELECT id FROM accounts WHERE email = :e', ['e' => $email])) {
            CoreSec::err('Validation', 422, ['email' => 'taken']);
        }

        $id = CoreSec::newUuid();
        $admins = array_filter(array_map('trim', explode(',', mb_strtolower((string) Env::get('ADMIN_EMAILS', '')))));
        $role = in_array($email, $admins, true) ? 'admin' : 'user';

        try {
            Database::tx(static function () use ($id, $email, $password, $name, $role): void {
            Database::execute('INSERT INTO profiles (id, full_name) VALUES (:id, :n)', ['id' => $id, 'n' => $name]);
            Database::execute(
                'INSERT INTO accounts (id, email, password_hash) VALUES (:id, :e, :h)',
                ['id' => $id, 'e' => $email, 'h' => password_hash($password, PASSWORD_DEFAULT)]
            );
            Database::execute('INSERT INTO user_roles (id, user_id, role) VALUES (:rid, :uid, :r)',
                ['rid' => CoreSec::newUuid(), 'uid' => $id, 'r' => 'user']);
            if ($role === 'admin') {
                Database::execute('INSERT INTO user_roles (id, user_id, role) VALUES (:rid, :uid, :r)',
                    ['rid' => CoreSec::newUuid(), 'uid' => $id, 'r' => 'admin']);
            }
            });
        } catch (\PDOException $e) {
            // Уникальный индекс закрывает и одновременные регистрации одной почты.
            if (($e->errorInfo[1] ?? null) === 1062) {
                CoreSec::err('Validation', 422, ['email' => 'taken']);
            }
            throw $e;
        }

        self::startSession($id, $role, $name);
        CoreSec::json(['user' => $_SESSION['user']], 201);
    }

    public static function login(array $b): never
    {
        $email = CoreSec::email($b['email'] ?? null);
        $password = CoreSec::password($b['password'] ?? null, 1);

        $acc = Database::selectOne(
            'SELECT a.id, a.password_hash, p.full_name FROM accounts a JOIN profiles p ON p.id = a.id WHERE a.email = :e',
            ['e' => $email]
        );
        // одинаковый ответ для «нет пользователя» и «неверный пароль»
        if ($acc === null || !password_verify($password, (string) $acc['password_hash'])) {
            CoreSec::err('Неверная почта или пароль', 401);
        }

        self::startSession((string) $acc['id'], self::primaryRole((string) $acc['id']), (string) ($acc['full_name'] ?? ''));
        CoreSec::json(['user' => $_SESSION['user']]);
    }

    public static function logout(): never
    {
        CoreSec::session();
        $_SESSION = [];
        session_regenerate_id(true);
        CoreSec::json(['ok' => true, 'csrfToken' => CoreSec::csrfToken()]);
    }

    public static function me(): never
    {
        $u = CoreSec::auth();
        CoreSec::json(['user' => $u]);
    }

    private static function startSession(string $id, string $role, string $name): void
    {
        CoreSec::session();
        session_regenerate_id(true); // защита от фиксации сессии
        $_SESSION['user'] = ['id' => $id, 'role' => $role, 'name' => $name];
        unset($_SESSION['csrf']); // новый CSRF-токен после входа
        CoreSec::csrfToken();
    }
}
