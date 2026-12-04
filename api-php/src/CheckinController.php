<?php

declare(strict_types=1);

namespace Sbor;

/** Отметка прохода по QR (организатор своего события или admin) и отчёт посещаемости (admin). */
final class CheckinController
{
    public static function checkin(array $b): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['organizer', 'admin']);
        $code = Validator::ticketCode($b['ticket_code'] ?? null);

        $t = Database::selectOne(
            'SELECT r.id, r.checked_in_at, r.status, e.title, e.organizer_id, COALESCE(p.full_name, :anon) AS attendee
               FROM registrations r JOIN events e ON e.id = r.event_id
               LEFT JOIN profiles p ON p.id = r.user_id
              WHERE r.ticket_code = :code',
            ['code' => $code, 'anon' => 'Участник']
        );
        if ($t === null) {
            CoreSec::err('Билет не найден', 404);
        }
        CoreSec::ownerOrAdmin($u, $t['organizer_id']);
        if ($t['status'] === 'cancelled') {
            CoreSec::err('Регистрация отменена', 409);
        }
        if ($t['checked_in_at'] !== null) {
            CoreSec::json(['already' => true, 'event_title' => $t['title'], 'attendee' => $t['attendee'], 'checked_in_at' => Fmt::ts($t['checked_in_at'])]);
        }
        Database::execute("UPDATE registrations SET checked_in_at = UTC_TIMESTAMP(), status = 'attended' WHERE id = :id", ['id' => $t['id']]);
        CoreSec::json(['already' => false, 'event_title' => $t['title'], 'attendee' => $t['attendee'], 'checked_in_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public static function attendanceReport(): never
    {
        $u = CoreSec::auth();
        CoreSec::role($u, ['admin']);
        $rows = Database::select(
            "SELECT e.title, DATE_FORMAT(e.starts_at, '%Y-%m-%d %H:%i') AS starts_at,
                    COUNT(r.id) AS registered, COUNT(r.checked_in_at) AS attended
               FROM events e LEFT JOIN registrations r ON r.event_id = e.id
              GROUP BY e.id, e.title, e.starts_at ORDER BY e.starts_at DESC"
        );
        Response::csv('attendance.csv', ['Мероприятие', 'Начало', 'Записей', 'Пришло'], $rows);
    }
}
