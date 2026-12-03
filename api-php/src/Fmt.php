<?php

declare(strict_types=1);

namespace Sbor;

/** Приведение строк MySQL к типам, которые ждёт React-клиент (числа, bool, ISO-время UTC). */
final class Fmt
{
    public static function ts(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return str_replace(' ', 'T', (string) $v) . 'Z';
    }

    /** @param array<string, mixed> $r */
    public static function event(array $r): array
    {
        foreach (['starts_at', 'ends_at', 'created_at', 'updated_at'] as $k) {
            if (array_key_exists($k, $r)) {
                $r[$k] = self::ts($r[$k]);
            }
        }
        foreach (['lat', 'lng'] as $k) {
            if (array_key_exists($k, $r)) {
                $r[$k] = $r[$k] === null ? null : (float) $r[$k];
            }
        }
        if (array_key_exists('capacity', $r)) {
            $r['capacity'] = (int) $r['capacity'];
        }
        if (array_key_exists('price', $r)) {
            $r['price'] = (int) round((float) $r['price']);
        }
        if (array_key_exists('is_published', $r)) {
            $r['is_published'] = (bool) $r['is_published'];
        }
        return $r;
    }

    /** @param array<string, mixed> $r */
    public static function reg(array $r): array
    {
        $r['checked_in_at'] = self::ts($r['checked_in_at'] ?? null);
        $r['created_at'] = self::ts($r['created_at'] ?? null);
        return $r;
    }
}
