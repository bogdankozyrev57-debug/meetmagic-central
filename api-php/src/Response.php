<?php

declare(strict_types=1);

namespace Sbor;

/** Тонкая обёртка над CoreSec (совместимость) + CSV-выгрузка. */
final class Response
{
    public static function json(array $data, int $status = 200): never
    {
        CoreSec::json($data, $status);
    }

    public static function error(string $message, int $status, array $fields = []): never
    {
        CoreSec::err($message, $status, $fields);
    }

    public static function csv(string $filename, array $header, array $rows): never
    {
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9._-]/i', '', $filename) . '"');
        $out = fopen('php://output', 'w');
        fputcsv($out, $header, ",", "\"", "");
        foreach ($rows as $row) {
            // защита от CSV-инъекций в Excel
            fputcsv($out, array_map(static fn($c) => is_string($c) && preg_match('/^(?:[\t\r\n]|\s*[=+\-@])/', $c) ? "'" . $c : $c, array_values($row)), ",", "\"", "");
        }
        fclose($out);
        exit;
    }
}
