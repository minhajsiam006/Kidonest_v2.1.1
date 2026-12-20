<?php
declare(strict_types=1);

namespace Kidonest\Auth;

final class CsrfGuard
{
    public static function isValid(): bool
    {
        $expected = $_SESSION['csrf_token'] ?? '';
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

        return is_string($expected)
            && $expected !== ''
            && is_string($provided)
            && $provided !== ''
            && hash_equals($expected, $provided);
    }
}
