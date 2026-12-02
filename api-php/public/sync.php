<?php

declare(strict_types=1);

// HTTP-вход не обходит сессии, права и CSRF основного API.
if (PHP_SAPI !== 'cli') {
    require __DIR__ . '/index.php';
    exit;
}

require_once dirname(__DIR__) . '/src/Sync.php';
try {
    Sbor\Sync::run();
} catch (Throwable $e) {
    error_log('[sbor-sync] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    fwrite(STDERR, "Импорт облачного SQL отключён; используйте локальные миграции в phpMyAdmin.\n");
    exit(1);
}
