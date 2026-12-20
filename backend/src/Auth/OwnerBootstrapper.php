<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use PDO;
use RuntimeException;
use Throwable;

final class OwnerBootstrapper
{
    private const LOCK_NAME = 'kidonest_owner_bootstrap';

    public function ownerExists(PDO $connection): bool
    {
        $statement = $connection->query(
            'SELECT 1 FROM `admin_users` WHERE `role` = \'owner\' LIMIT 1'
        );

        return $statement->fetchColumn() !== false;
    }

    public function createFirstOwner(
        PDO $connection,
        string $name,
        string $email,
        string $password
    ): int {
        $name = trim($name);
        $email = strtolower(trim($email));

        if ($name === '' || strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new RuntimeException('Owner name is invalid.');
        }

        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Owner email is invalid.');
        }

        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new RuntimeException('Owner password must be between 12 and 72 bytes.');
        }

        $lockStatement = $connection->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lockStatement->execute(['lock_name' => self::LOCK_NAME]);
        if ((string) $lockStatement->fetchColumn() !== '1') {
            throw new RuntimeException('Could not acquire the Owner bootstrap lock.');
        }

        try {
            if ($this->ownerExists($connection)) {
                throw new OwnerAlreadyExistsException();
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($passwordHash)) {
                throw new RuntimeException('Owner password could not be hashed.');
            }

            $connection->beginTransaction();
            try {
                $statement = $connection->prepare(
                    'INSERT INTO `admin_users` (`name`, `email`, `password_hash`, `role`, `status`) '
                    . 'VALUES (:name, :email, :password_hash, \'owner\', \'active\')'
                );
                $statement->execute([
                    'name' => $name,
                    'email' => $email,
                    'password_hash' => $passwordHash,
                ]);
                $id = (int) $connection->lastInsertId();
                $connection->commit();
                return $id;
            } catch (Throwable $exception) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } finally {
            $releaseStatement = $connection->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $releaseStatement->execute(['lock_name' => self::LOCK_NAME]);
        }
    }
}
