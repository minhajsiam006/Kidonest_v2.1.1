<?php
declare(strict_types=1);

namespace Kidonest\Database;

use PDO;
use RuntimeException;
use Throwable;

final class Migrator
{
    private const LOCK_NAME = 'kidonest_schema_migrations';

    public static function discover(string $directory): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new RuntimeException('Migration directory is unavailable.');
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.php');
        if ($files === false) {
            throw new RuntimeException('Migration files could not be listed.');
        }

        sort($files, SORT_STRING);
        $migrations = [];
        foreach ($files as $file) {
            $filename = basename($file);
            if (!preg_match('/^(\d{14}_[a-z0-9_]+)\.php$/D', $filename, $matches)
                || strlen($matches[1]) > 191
            ) {
                throw new RuntimeException('A migration filename is invalid.');
            }

            $migrations[] = [
                'name' => $matches[1],
                'path' => $file,
            ];
        }

        return $migrations;
    }

    public function run(PDO $connection, string $directory): array
    {
        $migrations = self::discover($directory);
        $connection->exec(
            'CREATE TABLE IF NOT EXISTS `schema_migrations` ('
            . '`migration` VARCHAR(191) NOT NULL PRIMARY KEY, '
            . '`applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        $lockStatement = $connection->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lockStatement->execute(['lock_name' => self::LOCK_NAME]);
        if ((string) $lockStatement->fetchColumn() !== '1') {
            throw new RuntimeException('Could not acquire the migration lock.');
        }

        $appliedNow = [];
        try {
            $appliedStatement = $connection->query(
                'SELECT `migration` FROM `schema_migrations`'
            );
            $applied = $appliedStatement->fetchAll(PDO::FETCH_COLUMN);
            $appliedSet = array_fill_keys($applied, true);

            foreach ($migrations as $migration) {
                if (isset($appliedSet[$migration['name']])) {
                    continue;
                }

                $up = require $migration['path'];
                if (!is_callable($up)) {
                    throw new RuntimeException('A migration must return a callable.');
                }

                $this->applyOne($connection, [
                    'name' => $migration['name'],
                    'up' => $up,
                ]);
                $appliedNow[] = $migration['name'];
            }
        } finally {
            $releaseStatement = $connection->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $releaseStatement->execute(['lock_name' => self::LOCK_NAME]);
        }

        return $appliedNow;
    }

    private function applyOne(PDO $connection, array $migration): void
    {
        $connection->beginTransaction();
        try {
            call_user_func($migration['up'], $connection);
            $statement = $connection->prepare(
                'INSERT INTO `schema_migrations` (`migration`) VALUES (:migration)'
            );
            $statement->execute(['migration' => $migration['name']]);

            if ($connection->inTransaction()) {
                $connection->commit();
            }
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }
}
