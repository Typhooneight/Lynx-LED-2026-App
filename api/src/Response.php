<?php
declare(strict_types=1);

namespace Lynx;

final class Response
{
    /** @param array<string, mixed>|list<mixed>|null $body */
    public static function json(?array $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if ($body === null) {
            exit;
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function noContent(): never
    {
        http_response_code(204);
        exit;
    }

    public static function error(string $code, string $message, int $status): never
    {
        self::json(['error' => $code, 'message' => $message], $status);
    }
}
