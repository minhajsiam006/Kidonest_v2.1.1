<?php
declare(strict_types=1);

namespace Kidonest\Order;

use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class AdminOrderController
{
    public function index(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) return;
        $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT);
        $limit = filter_var($_GET['limit'] ?? '10', FILTER_VALIDATE_INT);
        $status = $_GET['status'] ?? '';
        $paymentStatus = $_GET['payment_status'] ?? '';
        $sort = $_GET['sort'] ?? 'date_desc';
        $search = $_GET['q'] ?? '';
        if ($page === false || $page < 1 || $limit === false || $limit < 1 || $limit > 100
            || !is_string($status) || ($status !== '' && !in_array($status, ['pending','processing','shipped','delivered','cancelled'], true))
            || !is_string($paymentStatus) || ($paymentStatus !== '' && !in_array($paymentStatus, ['pending','paid','refunded'], true))
            || !is_string($sort) || !in_array($sort, ['date_desc', 'date_asc', 'total_desc', 'total_asc', 'customer_asc'], true)
            || !is_string($search) || strlen($search) > 100
        ) {
            JsonResponse::error('invalid_query', 'The order query is invalid.', 400);
            return;
        }
        $repository = new OrderRepository($connection);
        JsonResponse::success($repository->list([
            'page' => (int) $page,
            'limit' => (int) $limit,
            'status' => $status,
            'paymentStatus' => $paymentStatus,
            'sort' => $sort,
            'search' => trim($search),
        ]));
    }

    public function show(int $id): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) return;
        $order = (new OrderRepository($connection))->find($id);
        if ($order === null) {
            JsonResponse::error('not_found', 'The order was not found.', 404);
            return;
        }
        JsonResponse::success(['order' => $order]);
    }

    public function updateStatus(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) return;
        $body = file_get_contents('php://input');
        try {
            $payload = is_string($body) ? json_decode($body, true, 16, JSON_THROW_ON_ERROR) : [];
        } catch (\JsonException $exception) {
            JsonResponse::error('invalid_order', 'The request body is invalid.', 422);
            return;
        }
        $status = is_array($payload) ? ($payload['status'] ?? null) : null;
        if (!is_string($status) || !in_array(strtolower($status), ['pending','processing','shipped','delivered','cancelled'], true)) {
            JsonResponse::error('invalid_order', 'The order status is invalid.', 422);
            return;
        }
        try {
            $order = (new OrderRepository($connection))->updateStatus($id, strtolower($status));
        } catch (\OutOfBoundsException $exception) {
            JsonResponse::error('not_found', 'The order was not found.', 404);
            return;
        } catch (\DomainException $exception) {
            JsonResponse::error('invalid_order_status', $exception->getMessage(), 422);
            return;
        }
        JsonResponse::success(['order' => $order]);
    }

    public function updatePaymentStatus(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) return;
        $body = file_get_contents('php://input');
        try {
            $payload = is_string($body) ? json_decode($body, true, 16, JSON_THROW_ON_ERROR) : [];
        } catch (\JsonException $exception) {
            JsonResponse::error('invalid_order', 'The request body is invalid.', 422);
            return;
        }
        $status = is_array($payload) ? ($payload['paymentStatus'] ?? null) : null;
        if (!is_string($status) || !in_array(strtolower($status), ['pending', 'paid'], true)) {
            JsonResponse::error('invalid_order', 'The COD payment status is invalid.', 422);
            return;
        }
        try {
            $order = (new OrderRepository($connection))->updatePaymentStatus($id, strtolower($status));
        } catch (\OutOfBoundsException $exception) {
            JsonResponse::error('not_found', 'The order was not found.', 404);
            return;
        } catch (\DomainException $exception) {
            JsonResponse::error('invalid_order', $exception->getMessage(), 422);
            return;
        }
        JsonResponse::success(['order' => $order]);
    }

    private function authenticated(bool $write): ?PDO
    {
        SessionManager::start();
        $adminId = $_SESSION['admin_user_id'] ?? null;
        if (!is_int($adminId) || $adminId < 1) {
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return null;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `role`, `status` FROM `admin_users` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $adminId]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($admin) || $admin['status'] !== 'active'
            || !in_array($admin['role'], ['owner', 'admin'], true)
        ) {
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return null;
        }
        if ($write && !CsrfGuard::isValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return null;
        }
        return $connection;
    }
}
