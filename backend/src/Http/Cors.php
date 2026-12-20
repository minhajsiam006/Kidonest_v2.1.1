<?php
declare(strict_types=1);

namespace Kidonest\Http;

use Kidonest\Config\Environment;
use RuntimeException;

final class Cors
{
    public function handle(): bool
    {
        header('Vary: Origin', false);
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowedOrigins = $this->allowedOrigins();

        if ($origin !== '') {
            if (!in_array($origin, $allowedOrigins, true)) {
                JsonResponse::error(
                    'origin_not_allowed',
                    'The request origin is not allowed.',
                    403
                );
                return true;
            }

            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
        }

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
            header(
                'Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Authorization, Idempotency-Key'
            );
            header('Access-Control-Max-Age: 600');
            JsonResponse::noContent();
            return true;
        }

        return false;
    }

    private function allowedOrigins(): array
    {
        $configured = Environment::get('CORS_ALLOWED_ORIGINS', '') ?? '';
        $origins = [];

        foreach (explode(',', $configured) as $candidate) {
            $origin = trim($candidate);
            if ($origin === '') {
                continue;
            }

            if (strpos($origin, '*') !== false || !$this->isExactOrigin($origin)) {
                throw new RuntimeException(
                    'CORS_ALLOWED_ORIGINS must contain exact HTTP or HTTPS origins.'
                );
            }

            $origins[] = $origin;
        }

        return array_values(array_unique($origins));
    }

    private function isExactOrigin(string $origin): bool
    {
        $parts = parse_url($origin);
        if (!is_array($parts)) {
            return false;
        }

        if (!isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_intersect(
                ['user', 'pass', 'path', 'query', 'fragment'],
                array_keys($parts)
            ) !== []
        ) {
            return false;
        }

        return !isset($parts['port']) || ($parts['port'] >= 1 && $parts['port'] <= 65535);
    }
}
