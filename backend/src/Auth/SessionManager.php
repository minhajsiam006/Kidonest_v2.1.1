<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use RuntimeException;

final class SessionManager
{
    private const COOKIE_NAME = 'KIDONEST_ADMIN_SESSION';
    private const COOKIE_PATH = '/api/v1/admin';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent()) {
            throw new RuntimeException('Session cannot be started after output.');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => self::COOKIE_PATH,
            'secure' => self::isSecureContext(),
            'httponly' => true,
            'samesite' => self::sameSitePolicy(),
        ]);

        if (!session_start()) {
            throw new RuntimeException('Session could not be started.');
        }
    }

    public static function regenerate(): void
    {
        self::start();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Session ID could not be regenerated.');
        }
    }

    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];

        if (!setcookie(self::COOKIE_NAME, '', [
            'expires' => time() - 42000,
            'path' => self::COOKIE_PATH,
            'secure' => self::isSecureContext(),
            'httponly' => true,
            'samesite' => self::sameSitePolicy(),
        ])) {
            throw new RuntimeException('Session cookie could not be cleared.');
        }

        if (!session_destroy()) {
            throw new RuntimeException('Session could not be destroyed.');
        }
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
