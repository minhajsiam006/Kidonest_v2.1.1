<?php
declare(strict_types=1);

namespace Kidonest\Customer;

final class CustomerIdentity
{
    public static function phoneKey(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    public static function nameKey(string $name): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($name));
        if (!is_string($normalized)) {
            $normalized = trim($name);
        }

        return function_exists('mb_strtolower')
            ? mb_strtolower($normalized, 'UTF-8')
            : strtolower($normalized);
    }
}
