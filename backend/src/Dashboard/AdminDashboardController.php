<?php
declare(strict_types=1);

namespace Kidonest\Dashboard;

use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class AdminDashboardController
{
    public function summary(): void
    {
        SessionManager::start();
        $adminId = $_SESSION['admin_user_id'] ?? null;
        if (!is_int($adminId) || $adminId < 1) {
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `role`, `status` FROM `admin_users` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $adminId]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($admin) || $admin['status'] !== 'active') {
            SessionManager::destroy();
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return;
        }
        if (!in_array($admin['role'], ['owner', 'admin'], true)) {
            JsonResponse::error('forbidden', 'You are not allowed to view store metrics.', 403);
            return;
        }

        $days = $_GET['days'] ?? '7';
        if (!is_string($days) || !in_array($days, ['7', '30', '90'], true)) {
            JsonResponse::error('invalid_query', 'The dashboard period must be 7, 30, or 90 days.', 400);
            return;
        }
        JsonResponse::success((new DashboardRepository($connection))->summary((int) $days));
    }
}
