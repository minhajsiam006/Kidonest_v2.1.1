<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use PDO;
use RuntimeException;

final class LoginRateLimiter
{
    private const MAX_FAILURES = 10;

    public function isBlocked(PDO $connection, string $remoteAddress): bool
    {
        $this->removeExpired($connection);

        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM `admin_login_attempts` '
            . 'WHERE `ip_address` = :ip_address '
            . 'AND `attempted_at` >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE'
        );
        $statement->bindValue(':ip_address', self::addressKey($remoteAddress), PDO::PARAM_LOB);
        $statement->execute();

        return (int) $statement->fetchColumn() >= self::MAX_FAILURES;
    }

    public function recordFailure(PDO $connection, string $remoteAddress): void
    {
        $statement = $connection->prepare(
            'INSERT INTO `admin_login_attempts` (`ip_address`, `attempted_at`) '
            . 'VALUES (:ip_address, UTC_TIMESTAMP())'
        );
        $statement->bindValue(':ip_address', self::addressKey($remoteAddress), PDO::PARAM_LOB);
        $statement->execute();
    }

    public function clear(PDO $connection, string $remoteAddress): void
    {
        $statement = $connection->prepare(
            'DELETE FROM `admin_login_attempts` WHERE `ip_address` = :ip_address'
        );
        $statement->bindValue(':ip_address', self::addressKey($remoteAddress), PDO::PARAM_LOB);
        $statement->execute();
    }

    private static function addressKey(string $remoteAddress): string
    {
        $packed = @inet_pton($remoteAddress);
        if ($packed !== false) {
            return $packed;
        }

        if ($remoteAddress === '') {
            throw new RuntimeException('Client address is unavailable.');
        }

        return substr(hash('sha256', $remoteAddress, true), 0, 16);
    }

    private function removeExpired(PDO $connection): void
    {
        $connection->exec(
            'DELETE FROM `admin_login_attempts` '
            . 'WHERE `attempted_at` < UTC_TIMESTAMP() - INTERVAL 1 DAY LIMIT 1000'
        );
    }
}
