<?php
declare(strict_types=1);

namespace Kidonest\Health;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\ExceptionHandler;
use Kidonest\Http\JsonResponse;
use Throwable;

final class HealthController
{
    public function live(): void
    {
        JsonResponse::success(['status' => 'ok']);
    }

    public function ready(): void
    {
        try {
            $connection = ConnectionFactory::create();
            $connection->query('SELECT 1')->fetchColumn();
        } catch (Throwable $exception) {
            ExceptionHandler::logThrowable($exception);
            JsonResponse::error(
                'service_unavailable',
                'The service is not ready.',
                503
            );
            return;
        }

        JsonResponse::success([
            'status' => 'ready',
            'checks' => [
                'database' => 'ok',
            ],
        ]);
    }
}
