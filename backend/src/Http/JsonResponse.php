<?php
declare(strict_types=1);

namespace Kidonest\Http;

final class JsonResponse
{
    public static function success(mixed $data, int $status = 200): void
    {
        self::send(['data' => $data], $status);
    }

    public static function error(string $code, string $message, int $status): void
    {
        self::send([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }

    public static function noContent(): void
    {
        http_response_code(204);
    }

    private static function send(array $payload, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');

        echo json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
}
