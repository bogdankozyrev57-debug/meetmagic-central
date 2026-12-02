<?php

declare(strict_types=1);

namespace Sbor;

/** Предметные проверки входных данных (поверх CoreSec). */
final class Validator
{
    public const ROLES = ['admin', 'organizer', 'user'];
    public const REG_STATUSES = ['registered', 'attended', 'cancelled'];
    public const CATEGORIES = ['Конференция', 'Воркшоп', 'Нетворкинг', 'Спорт', 'Концерт', 'Выставка', 'Другое'];

    public static function ticketCode(mixed $v): string
    {
        if (!is_string($v) || !preg_match('/^[0-9a-zA-Z_-]{6,64}$/', trim($v))) {
            CoreSec::err('Validation', 400, ['ticket_code' => 'format']);
        }
        return trim($v);
    }

    /** @return array<string, mixed> */
    public static function event(array $b): array
    {
        $e = [
            'title' => CoreSec::str($b['title'] ?? null, 'title', 3, 255),
            'description' => CoreSec::str($b['description'] ?? null, 'description', 10, 5000),
            'category' => CoreSec::enum($b['category'] ?? null, 'category', self::CATEGORIES),
            'starts_at' => CoreSec::dateTime($b['starts_at'] ?? null, 'starts_at'),
            'ends_at' => isset($b['ends_at']) && $b['ends_at'] !== '' ? CoreSec::dateTime($b['ends_at'], 'ends_at') : null,
            'venue_name' => CoreSec::str($b['venue_name'] ?? null, 'venue_name', 2, 255),
            'address' => CoreSec::str($b['address'] ?? null, 'address', 3, 255),
            'lat' => isset($b['lat']) && $b['lat'] !== '' ? CoreSec::num($b['lat'], 'lat', -90, 90) : null,
            'lng' => isset($b['lng']) && $b['lng'] !== '' ? CoreSec::num($b['lng'], 'lng', -180, 180) : null,
            'capacity' => CoreSec::intId($b['capacity'] ?? 100, 'capacity'),
            'price' => CoreSec::num($b['price'] ?? 0, 'price', 0, 1000000),
            'cover_url' => CoreSec::url($b['cover_url'] ?? null, 'cover_url'),
            'is_published' => CoreSec::boolean($b['is_published'] ?? true, 'is_published') ? 1 : 0,
        ];
        if ($e['capacity'] > 100000) {
            CoreSec::err('Validation', 422, ['capacity' => '1..100000']);
        }
        if ($e['ends_at'] !== null && $e['ends_at'] < $e['starts_at']) {
            CoreSec::err('Validation', 422, ['ends_at' => 'must be after starts_at']);
        }
        return $e;
    }
}
