<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use JsonException;
use PDO;
use RuntimeException;

final class AdminAuthController
{
    private const MAX_REQUEST_BYTES = 8192;
    private const MAX_PASSWORD_BYTES = 72;

    private static ?string $dummyPasswordHash = null;

    public function login(): void
    {
        $credentials = $this->readCredentials();
        if ($credentials === null) {
            return;
        }

        $connection = ConnectionFactory::create();
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $rateLimiter = new LoginRateLimiter();
        if ($rateLimiter->isBlocked($connection, $remoteAddress)) {
            JsonResponse::error(
                'too_many_attempts',
                'Too many login attempts. Please try again later.',
                429
            );
            return;
        }

        $statement = $connection->prepare(
            'SELECT `id`, `name`, `email`, `password_hash`, `role`, `status` '
            . 'FROM `admin_users` WHERE `email` = :email LIMIT 1'
        );
        $statement->execute(['email' => $credentials['email']]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);

        $hash = is_array($admin) && is_string($admin['password_hash'] ?? null)
            ? $admin['password_hash']
            : self::dummyPasswordHash();
        $passwordMatches = password_verify($credentials['password'], $hash);

        if (!is_array($admin)
            || !$passwordMatches
            || ($admin['status'] ?? '') !== 'active'
        ) {
            $rateLimiter->recordFailure($connection, $remoteAddress);
            JsonResponse::error(
                'invalid_credentials',
                'Invalid email or password.',
                401
            );
            return;
        }

        SessionManager::start();
        SessionManager::regenerate();

        $csrfToken = bin2hex(random_bytes(32));
        $_SESSION = [
            'admin_user_id' => (int) $admin['id'],
            'csrf_token' => $csrfToken,
        ];

        JsonResponse::success([
            'user' => self::publicUser($admin),
            'csrfToken' => $csrfToken,
        ]);
    }

    public function logout(): void
    {
        SessionManager::start();
        if (!isset($_SESSION['admin_user_id']) || !is_int($_SESSION['admin_user_id'])) {
            JsonResponse::error(
                'unauthenticated',
                'Authentication is required.',
                401
            );
            return;
        }

        if (!CsrfGuard::isValid()) {
            JsonResponse::error(
                'csrf_token_invalid',
                'A valid CSRF token is required.',
                403
            );
            return;
        }

        SessionManager::destroy();
        JsonResponse::success(['loggedOut' => true]);
    }

    public function me(): void
    {
        SessionManager::start();
        $adminId = $_SESSION['admin_user_id'] ?? null;
        if (!is_int($adminId) || $adminId < 1) {
            JsonResponse::error(
                'unauthenticated',
                'Authentication is required.',
                401
            );
            return;
        }

        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `id`, `name`, `email`, `role`, `status` '
            . 'FROM `admin_users` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $adminId]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($admin) || ($admin['status'] ?? '') !== 'active') {
            SessionManager::destroy();
            JsonResponse::error(
                'unauthenticated',
                'Authentication is required.',
                401
            );
            return;
        }

        $csrfToken = $_SESSION['csrf_token'] ?? '';
        if (!is_string($csrfToken) || $csrfToken === '') {
            $csrfToken = bin2hex(random_bytes(32));
            $_SESSION['csrf_token'] = $csrfToken;
        }

        JsonResponse::success([
            'user' => self::publicUser($admin),
            'csrfToken' => $csrfToken,
        ]);
    }

    private function readCredentials(): ?array
    {
        $contentType = strtolower(trim(explode(
            ';',
            (string) ($_SERVER['CONTENT_TYPE'] ?? '')
        )[0]));
        if ($contentType !== 'application/json') {
            JsonResponse::error(
                'unsupported_media_type',
                'Content-Type must be application/json.',
                415
            );
            return null;
        }

        $body = file_get_contents('php://input', false, null, 0, self::MAX_REQUEST_BYTES + 1);
        if ($body === false || strlen($body) > self::MAX_REQUEST_BYTES) {
            JsonResponse::error('invalid_request', 'The request body is invalid.', 400);
            return null;
        }

        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            JsonResponse::error('invalid_request', 'The request body is invalid.', 400);
            return null;
        }

        if (!is_array($payload)
            || !is_string($payload['email'] ?? null)
            || !is_string($payload['password'] ?? null)
        ) {
            JsonResponse::error(
                'invalid_request',
                'Email and password are required.',
                400
            );
            return null;
        }

        $email = strtolower(trim($payload['email']));
        $password = $payload['password'];
        if (strlen($email) > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $password === ''
            || strlen($password) > self::MAX_PASSWORD_BYTES
        ) {
            JsonResponse::error(
                'invalid_request',
                'Email and password are invalid.',
                400
            );
            return null;
        }

        return [
            'email' => $email,
            'password' => $password,
        ];
    }

    private static function dummyPasswordHash(): string
    {
        if (self::$dummyPasswordHash === null) {
            $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            if (!is_string($hash)) {
                throw new RuntimeException('Authentication could not be completed.');
            }

            self::$dummyPasswordHash = $hash;
        }

        return self::$dummyPasswordHash;
    }

    private static function publicUser(array $admin): array
    {
        return [
            'id' => (int) $admin['id'],
            'name' => (string) $admin['name'],
            'email' => (string) $admin['email'],
            'role' => (string) $admin['role'],
        ];
    }
}
