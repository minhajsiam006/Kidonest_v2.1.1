<?php
declare(strict_types=1);

namespace Kidonest\Database;

use Kidonest\Config\Environment;
use PDO;
use RuntimeException;

final class ConnectionFactory
{
    public static function create(): PDO
    {
        $host = self::required('DB_HOST');
        $database = self::required('DB_DATABASE');
        $username = self::required('DB_USERNAME');
        $password = Environment::get('DB_PASSWORD');
        $portValue = Environment::get('DB_PORT', '3306');

        if ($password === null || $password === '') {
            throw new RuntimeException('Database configuration is incomplete.');
        }

        if (!preg_match('/^[A-Za-z0-9._:-]+$/D', $host)) {
            throw new RuntimeException('Database host configuration is invalid.');
        }

        if (!preg_match('/^[A-Za-z0-9_]+$/D', $database)) {
            throw new RuntimeException('Database name configuration is invalid.');
        }

        if ($portValue === null || !ctype_digit($portValue)) {
            throw new RuntimeException('Database port configuration is invalid.');
        }

        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Database port configuration is invalid.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $database
        );

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    private static function required(string $name): string
    {
        $value = Environment::get($name);
        if ($value === null || trim($value) === '') {
            throw new RuntimeException('Database configuration is incomplete.');
        }

        return $value;
    }
}
