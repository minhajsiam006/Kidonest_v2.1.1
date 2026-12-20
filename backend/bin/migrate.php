<?php
declare(strict_types=1);

use Kidonest\Database\ConnectionFactory;
use Kidonest\Database\Migrator;
use Kidonest\Http\ExceptionHandler;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$mode = $argv[1] ?? '';
if ($mode !== '' && $mode !== '--dry-run') {
    fwrite(STDERR, "Usage: php bin/migrate.php [--dry-run]\n");
    exit(2);
}

$directory = dirname(__DIR__) . DIRECTORY_SEPARATOR
    . 'database' . DIRECTORY_SEPARATOR . 'migrations';

try {
    if ($mode === '--dry-run') {
        $migrations = Migrator::discover($directory);
        fwrite(
            STDOUT,
            'Dry run: ' . count($migrations)
                . " migration(s) discovered. Database state was not checked; migration code was not executed.\n"
        );
        exit(0);
    }

    $applied = (new Migrator())->run(ConnectionFactory::create(), $directory);
    if ($applied === []) {
        fwrite(STDOUT, "No pending migrations. Tracking table is ready.\n");
        exit(0);
    }

    foreach ($applied as $migration) {
        fwrite(STDOUT, 'Applied migration: ' . $migration . "\n");
    }
} catch (\Throwable $exception) {
    ExceptionHandler::logThrowable($exception);
    fwrite(STDERR, "Migration failed. Check the PHP/server error log for details.\n");
    exit(1);
}
