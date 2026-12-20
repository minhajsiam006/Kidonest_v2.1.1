<?php
declare(strict_types=1);

namespace Kidonest\Config;

use RuntimeException;

final class Environment
{
    public static function loadFromFile(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        if (!is_readable($path)) {
            throw new RuntimeException('Environment file is not readable.');
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException('Environment file could not be read.');
        }

        foreach ($lines as $index => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $separator = strpos($line, '=');
            if ($separator === false) {
                throw new RuntimeException(
                    'Invalid environment entry on line ' . ($index + 1) . '.'
                );
            }

            $name = trim(substr($line, 0, $separator));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                throw new RuntimeException(
                    'Invalid environment variable name on line ' . ($index + 1) . '.'
                );
            }

            if (getenv($name) !== false) {
                continue;
            }

            $value = self::parseValue(trim(substr($line, $separator + 1)), $index + 1);
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    public static function get(string $name, ?string $default = null): ?string
    {
        $value = getenv($name);
        if ($value !== false) {
            return $value;
        }

        if (isset($_ENV[$name]) && is_string($_ENV[$name])) {
            return $_ENV[$name];
        }

        if (isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
            return $_SERVER[$name];
        }

        return $default;
    }

    private static function parseValue(string $value, int $lineNumber): string
    {
        if ($value === '') {
            return '';
        }

        $first = $value[0];
        if ($first === '"' || $first === "'") {
            if (strlen($value) < 2 || substr($value, -1) !== $first) {
                throw new RuntimeException(
                    'Unclosed quoted environment value on line ' . $lineNumber . '.'
                );
            }

            $value = substr($value, 1, -1);
            if ($first === '"') {
                $value = strtr($value, [
                    '\\n' => "\n",
                    '\\r' => "\r",
                    '\\"' => '"',
                    '\\\\' => '\\',
                ]);
            }

            return $value;
        }

        $value = preg_replace('/\s+#.*$/', '', $value);
        return trim($value ?? '');
    }
}
