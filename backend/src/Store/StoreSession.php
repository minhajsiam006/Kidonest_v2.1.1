<?php
declare(strict_types=1);

namespace Kidonest\Store;

final class StoreSession
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name('KIDONEST_STORE_SESSION');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/api/v1/store',
            'secure' => self::isSecureContext(),
            'httponly' => true,
            'samesite' => self::sameSitePolicy(),
        ]);
        session_start();
        if (empty($_SESSION['store_csrf_token'])) {
            $_SESSION['store_csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    public static function key(): string
    {
        return hash('sha256', session_id());
    }

    public static function csrfValid(): bool
    {
        $expected = $_SESSION['store_csrf_token'] ?? '';
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        return is_string($expected) && $expected !== '' && is_string($provided)
            && $provided !== '' && hash_equals($expected, $provided);
    }

    private static function isSecureContext(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        return ($https !== '' && $https !== 'off' && $https !== '0')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || $forwardedProto === 'https';
    }

    private static function sameSitePolicy(): string
    {
        $origin = strtolower(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')));
        return str_starts_with($origin, 'https://')
            ? 'None'
            : 'Lax';
    }
}
