<?php
declare(strict_types=1);

use Kidonest\Auth\LoginRateLimiter;
use Kidonest\Auth\OwnerBootstrapper;
use Kidonest\Database\ConnectionFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$backendDirectory = dirname(__DIR__);
require $backendDirectory . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$baseUrl = rtrim(getenv('AUTH_TEST_BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$connection = ConnectionFactory::create();
$initialAttemptId = (int) $connection->query(
    'SELECT COALESCE(MAX(`id`), 0) FROM `admin_login_attempts`'
)->fetchColumn();
$tag = bin2hex(random_bytes(8));
$activeEmail = 'phase2-active-' . $tag . '@example.invalid';
$inactiveEmail = 'phase2-inactive-' . $tag . '@example.invalid';
$ownerEmail = 'phase2-owner-' . $tag . '@example.invalid';
$password = 'Test-Only-' . bin2hex(random_bytes(16));
$wrongPassword = 'Wrong-Only-' . bin2hex(random_bytes(16));
$ownerPassword = 'Owner-Only-' . bin2hex(random_bytes(16));
$activeId = null;
$inactiveId = null;
$ownerId = null;
$rateTestIp = '';

function assertTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }

    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

function requestApi(
    string $baseUrl,
    string $method,
    string $path,
    ?array $payload = null,
    ?string $cookie = null,
    ?string $csrfToken = null,
    ?string $origin = null
): array {
    $headers = ['Accept: application/json'];
    if ($origin !== null) {
        $headers[] = 'Origin: ' . $origin;
    }
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($cookie !== null) {
        $headers[] = 'Cookie: KIDONEST_ADMIN_SESSION=' . $cookie;
    }
    if ($csrfToken !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
    }

    $handle = curl_init($baseUrl . $path);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $payload === null
            ? null
            : json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);

    $response = curl_exec($handle);
    if (!is_string($response)) {
        $message = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('HTTP test request failed: ' . $message);
    }

    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    curl_close($handle);

    $headersText = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    $decoded = json_decode($body, true);

    return [
        'status' => $status,
        'headers' => $headersText,
        'body' => $body,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

function sessionCookie(array $response): ?string
{
    if (preg_match(
        '/^Set-Cookie:\s*KIDONEST_ADMIN_SESSION=([^;\r\n]*)/mi',
        $response['headers'],
        $matches
    ) !== 1) {
        return null;
    }

    return $matches[1] !== '' ? $matches[1] : null;
}

function insertFixture(PDO $connection, string $name, string $email, string $password, string $status): int
{
    $statement = $connection->prepare(
        'INSERT INTO `admin_users` (`name`, `email`, `password_hash`, `role`, `status`) '
        . 'VALUES (:name, :email, :password_hash, \'admin\', :status)'
    );
    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'status' => $status,
    ]);

    return (int) $connection->lastInsertId();
}

$testCount = 0;
try {
    $configuredOrigins = array_values(array_filter(array_map(
        'trim',
        explode(',', getenv('CORS_ALLOWED_ORIGINS') ?: '')
    )));
    if ($configuredOrigins !== []) {
        $allowedCors = requestApi(
            $baseUrl,
            'GET',
            '/api/v1/health/live',
            null,
            null,
            null,
            $configuredOrigins[0]
        );
        assertTest(
            $allowedCors['status'] === 200
                && stripos(
                    $allowedCors['headers'],
                    'Access-Control-Allow-Origin: ' . $configuredOrigins[0]
                ) !== false
                && stripos(
                    $allowedCors['headers'],
                    'Access-Control-Allow-Credentials: true'
                ) !== false,
            'configured exact origin receives credentialed CORS headers'
        );
        $testCount++;
    }

    $disallowedOrigin = 'https://phase2-' . $tag . '.invalid';
    $rejectedCors = requestApi(
        $baseUrl,
        'GET',
        '/api/v1/health/live',
        null,
        null,
        null,
        $disallowedOrigin
    );
    assertTest(
        $rejectedCors['status'] === 403
            && stripos($rejectedCors['headers'], 'Access-Control-Allow-Origin:') === false,
        'unconfigured origin is rejected without wildcard CORS access'
    );
    $testCount++;

    $activeId = insertFixture(
        $connection,
        'Phase 2 Active Fixture',
        $activeEmail,
        $password,
        'active'
    );
    $inactiveId = insertFixture(
        $connection,
        'Phase 2 Inactive Fixture',
        $inactiveEmail,
        $password,
        'inactive'
    );

    $unauthenticated = requestApi(
        $baseUrl,
        'GET',
        '/api/v1/admin/auth/me'
    );
    assertTest(
        $unauthenticated['status'] === 401,
        'unauthenticated /me is rejected'
    );
    $testCount++;
    $initialSession = sessionCookie($unauthenticated);
    assertTest(is_string($initialSession), 'unauthenticated request receives an HttpOnly session cookie');
    assertTest(
        stripos($unauthenticated['headers'], 'httponly') !== false
            && stripos($unauthenticated['headers'], 'samesite=lax') !== false
            && stripos($unauthenticated['headers'], 'path=/api/v1/admin') !== false,
        'session cookie has HttpOnly, SameSite=Lax, and Admin path restrictions'
    );
    $testCount += 2;

    $login = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $activeEmail, 'password' => $password],
        $initialSession
    );
    assertTest($login['status'] === 200, 'valid credentials log in');
    $testCount++;

    $authenticatedSession = sessionCookie($login);
    assertTest(
        is_string($authenticatedSession) && $authenticatedSession !== $initialSession,
        'session ID changes after successful login'
    );
    $testCount++;

    $deactivate = $connection->prepare(
        'UPDATE `admin_users` SET `status` = \'inactive\' WHERE `id` = :id'
    );
    $deactivate->execute(['id' => $activeId]);
    $revokedSession = requestApi(
        $baseUrl,
        'GET',
        '/api/v1/admin/auth/me',
        null,
        $authenticatedSession
    );
    assertTest(
        $revokedSession['status'] === 401,
        'session is rejected after its account becomes inactive'
    );
    $testCount++;
    $reactivate = $connection->prepare(
        'UPDATE `admin_users` SET `status` = \'active\' WHERE `id` = :id'
    );
    $reactivate->execute(['id' => $activeId]);
    $relogin = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $activeEmail, 'password' => $password]
    );
    $authenticatedSession = sessionCookie($relogin);
    $csrfToken = $relogin['json']['data']['csrfToken'] ?? null;
    assertTest(
        $relogin['status'] === 200
            && is_string($authenticatedSession)
            && is_string($csrfToken),
        'active account can log in again after reactivation'
    );
    $testCount++;

    $loginUser = $login['json']['data']['user'] ?? null;
    $loginCsrfToken = $login['json']['data']['csrfToken'] ?? null;
    assertTest(
        is_array($loginUser)
            && ($loginUser['email'] ?? null) === $activeEmail
            && !array_key_exists('password_hash', $loginUser),
        'login returns a sanitized user without a password hash'
    );
    assertTest(
        is_string($loginCsrfToken) && strlen($loginCsrfToken) === 64,
        'login returns a session-bound CSRF token'
    );
    assertTest(
        strpos($login['body'], $password) === false
            && stripos($login['body'], 'password_hash') === false,
        'login response does not contain plaintext password or hash field'
    );
    $testCount += 3;

    $me = requestApi(
        $baseUrl,
        'GET',
        '/api/v1/admin/auth/me',
        null,
        $authenticatedSession
    );
    assertTest(
        $me['status'] === 200
            && ($me['json']['data']['user']['id'] ?? null) === $activeId
            && stripos($me['body'], 'password_hash') === false
            && strpos($me['body'], $password) === false,
        'authenticated /me returns the active account'
    );
    $testCount++;

    $wrongPasswordResponse = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $activeEmail, 'password' => $wrongPassword]
    );
    $unknownEmailResponse = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => 'unknown-' . $tag . '@example.invalid', 'password' => $wrongPassword]
    );
    $inactiveResponse = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $inactiveEmail, 'password' => $password]
    );
    assertTest(
        $wrongPasswordResponse['status'] === 401
            && $unknownEmailResponse['status'] === 401
            && $inactiveResponse['status'] === 401,
        'wrong, unknown, and inactive-account credentials are rejected'
    );
    assertTest(
        ($wrongPasswordResponse['json']['error']['message'] ?? null)
            === ($unknownEmailResponse['json']['error']['message'] ?? null)
            && ($wrongPasswordResponse['json']['error']['message'] ?? null)
                === ($inactiveResponse['json']['error']['message'] ?? null),
        'login failures do not reveal whether an email exists or is active'
    );
    assertTest(
        strpos($wrongPasswordResponse['body'], $password) === false
            && strpos($unknownEmailResponse['body'], $password) === false,
        'failed-login responses do not disclose submitted credentials'
    );
    $testCount += 3;
    assertTest(
        strpos($wrongPasswordResponse['body'], 'D:\\projects\\Kidonest') === false
            && stripos($wrongPasswordResponse['body'], 'stack trace') === false
            && stripos($wrongPasswordResponse['body'], 'PDOException') === false,
        'authentication errors do not disclose internal paths or exception details'
    );
    $testCount++;

    $logoutWithoutCsrf = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $authenticatedSession
    );
    $logoutWithInvalidCsrf = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $authenticatedSession,
        'invalid-token'
    );
    assertTest(
        $logoutWithoutCsrf['status'] === 403
            && $logoutWithInvalidCsrf['status'] === 403,
        'logout rejects missing and invalid CSRF tokens'
    );
    $testCount++;

    $logout = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $authenticatedSession,
        $csrfToken
    );
    assertTest(
        $logout['status'] === 200
            && ($logout['json']['data']['loggedOut'] ?? false) === true,
        'valid CSRF token permits logout'
    );
    $testCount++;

    $afterLogout = requestApi(
        $baseUrl,
        'GET',
        '/api/v1/admin/auth/me',
        null,
        $authenticatedSession
    );
    assertTest(
        $afterLogout['status'] === 401,
        'session is unauthenticated after logout'
    );
    $testCount++;

    $unauthenticatedLogout = requestApi(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        []
    );
    assertTest(
        $unauthenticatedLogout['status'] === 401,
        'unauthenticated logout is rejected'
    );
    $testCount++;

    $rateLimiter = new LoginRateLimiter();
    $startOctet = random_int(1, 254);
    for ($offset = 0; $offset < 254; $offset++) {
        $octet = (($startOctet + $offset - 1) % 254) + 1;
        $candidateIp = '203.0.113.' . $octet;
        $candidateKey = inet_pton($candidateIp);
        $checkIp = $connection->prepare(
            'SELECT COUNT(*) FROM `admin_login_attempts` WHERE `ip_address` = :ip_address'
        );
        $checkIp->bindValue(':ip_address', $candidateKey, PDO::PARAM_LOB);
        $checkIp->execute();
        if ((int) $checkIp->fetchColumn() === 0) {
            $rateTestIp = $candidateIp;
            break;
        }
    }
    if ($rateTestIp === '') {
        throw new RuntimeException('Could not reserve an unused test IP address.');
    }

    for ($attempt = 0; $attempt < 10; $attempt++) {
        assertTest(
            !$rateLimiter->isBlocked($connection, $rateTestIp),
            'rate limit permits failure ' . ($attempt + 1) . ' of 10'
        );
        $rateLimiter->recordFailure($connection, $rateTestIp);
        $testCount++;
    }
    assertTest(
        $rateLimiter->isBlocked($connection, $rateTestIp),
        'rate limit blocks after 10 failed attempts from one IP'
    );
    $testCount++;
    $rateLimiter->clear($connection, $rateTestIp);

    $bootstrapper = new OwnerBootstrapper();
    if (!$bootstrapper->ownerExists($connection)) {
        $ownerId = $bootstrapper->createFirstOwner(
            $connection,
            'Phase 2 Owner Fixture',
            $ownerEmail,
            $ownerPassword
        );
        $ownerCheck = $connection->prepare(
            'SELECT `password_hash` FROM `admin_users` WHERE `id` = :id'
        );
        $ownerCheck->execute(['id' => $ownerId]);
        $ownerHash = $ownerCheck->fetchColumn();
        assertTest(
            is_string($ownerHash) && password_verify($ownerPassword, $ownerHash),
            'Owner bootstrap stores a password hash that verifies'
        );
        $testCount++;
    }

    $refusalProcess = proc_open(
        [PHP_BINARY, $backendDirectory . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'create-owner.php'],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $backendDirectory
    );
    assertTest(is_resource($refusalProcess), 'Owner CLI refusal process starts');
    $testCount++;
    fclose($pipes[0]);
    $refusalOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $refusalExit = proc_close($refusalProcess);
    assertTest(
        $refusalExit !== 0
            && strpos($refusalOutput, 'Owner account already exists') !== false
            && strpos($refusalOutput, $ownerPassword) === false,
        'Owner CLI refuses a second Owner without prompting for or exposing a password'
    );
    $testCount++;

    fwrite(STDOUT, 'All ' . $testCount . " assertions passed.\n");
} finally {
    if ($ownerId !== null) {
        $deleteOwner = $connection->prepare('DELETE FROM `admin_users` WHERE `id` = :id');
        $deleteOwner->execute(['id' => $ownerId]);
    }

    $fixtureIds = array_values(array_filter([$activeId, $inactiveId], 'is_int'));
    if ($fixtureIds !== []) {
        $placeholders = implode(',', array_fill(0, count($fixtureIds), '?'));
        $deleteFixtures = $connection->prepare(
            'DELETE FROM `admin_users` WHERE `id` IN (' . $placeholders . ')'
        );
        $deleteFixtures->execute($fixtureIds);
    }

    if ($rateTestIp !== '') {
        (new LoginRateLimiter())->clear($connection, $rateTestIp);
    }

    $loopbackIp = inet_pton('127.0.0.1');
    $cleanupLoopbackAttempts = $connection->prepare(
        'DELETE FROM `admin_login_attempts` '
        . 'WHERE `ip_address` = :ip_address AND `id` > :initial_attempt_id'
    );
    $cleanupLoopbackAttempts->bindValue(':ip_address', $loopbackIp, PDO::PARAM_LOB);
    $cleanupLoopbackAttempts->bindValue(
        ':initial_attempt_id',
        $initialAttemptId,
        PDO::PARAM_INT
    );
    $cleanupLoopbackAttempts->execute();
}
