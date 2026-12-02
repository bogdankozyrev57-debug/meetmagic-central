<?php

declare(strict_types=1);

namespace Sbor;

/** Старый импорт SQL не совместим с локальными аккаунтами и политикой PDO. */
final class Sync
{
    public static function run(): string
    {
        throw new \RuntimeException('Импорт облачного SQL отключён: он может удалить локальные аккаунты. Используйте проверенные миграции в phpMyAdmin.');
    }
}
