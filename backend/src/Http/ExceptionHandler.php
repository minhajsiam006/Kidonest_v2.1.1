<?php
declare(strict_types=1);

namespace Kidonest\Http;

use ErrorException;
use Throwable;

final class ExceptionHandler
{
    public static function register(): void
    {
        set_error_handler(static function (
            int $severity,
            string $message,
            string $file,
            int $line
        ): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler([self::class, 'handle']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handle(Throwable $exception): void
    {
        self::logThrowable($exception);
        if (!headers_sent()) {
            JsonResponse::error(
                'internal_server_error',
                'An unexpected error occurred.',
                500
            );
        }
    }

    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
            E_USER_ERROR,
            E_RECOVERABLE_ERROR,
        ], true)) {
            return;
        }

        error_log(sprintf(
            'Fatal PHP error (%d) at %s:%d: %s',
            $error['type'],
            $error['file'],
            $error['line'],
            $error['message']
        ));

        if (!headers_sent()) {
            JsonResponse::error(
                'internal_server_error',
                'An unexpected error occurred.',
                500
            );
        }
    }

    public static function logThrowable(Throwable $exception): void
    {
        error_log(sprintf(
            'Unhandled backend exception (%s) at %s:%d: %s',
            get_class($exception),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getMessage()
        ));
    }
}
