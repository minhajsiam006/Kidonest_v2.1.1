<?php
declare(strict_types=1);

namespace Kidonest\Customer;

use InvalidArgumentException;
use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class AdminCustomerController
{
    public function index(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $filters = $this->filters();
        if ($filters !== null) {
            JsonResponse::success((new CustomerRepository($connection))->listAdmin($filters));
        }
    }

    public function show(int $id): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $customer = $id > 0 ? (new CustomerRepository($connection))->findAdmin($id) : null;
        if ($customer === null) {
            JsonResponse::error('not_found', 'The customer was not found.', 404);
            return;
        }
        JsonResponse::success(['customer' => $customer]);
    }

    public function updateStatus(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        try {
            $payload = $this->readPayload();
            if (array_keys($payload) !== ['status'] || !is_string($payload['status'] ?? null)) {
                throw new InvalidArgumentException('Only customer status may be updated.');
            }
            $status = strtolower(trim($payload['status']));
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Customer status must be active or inactive.');
            }
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_customer_status', $exception->getMessage(), 422);
            return;
        }

        $repository = new CustomerRepository($connection);
        if ($id < 1 || !$repository->updateStatus($id, $status)) {
            JsonResponse::error('not_found', 'The customer was not found.', 404);
            return;
        }
        JsonResponse::success(['customer' => $repository->findAdmin($id)]);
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
        if (!is_array($admin) || $admin['status'] !== 'active') {
            SessionManager::destroy();
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return null;
        }
        if (!in_array($admin['role'], ['owner', 'admin'], true)) {
            JsonResponse::error('forbidden', 'You are not allowed to manage customers.', 403);
            return null;
        }
        if ($write && !CsrfGuard::isValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return null;
        }
        return $connection;
    }

    private function filters(): ?array
    {
        $page = $this->integerQuery('page', 1, 100000);
        $limit = $this->integerQuery('limit', 1, 100);
        $status = $this->queryText('status', 16);
        $sort = $this->queryText('sort', 24);
        if ($page === null || $limit === null) {
            return null;
        }
        if (!in_array($status, ['', 'active', 'inactive'], true)
            || !in_array($sort, ['', 'registered-desc', 'registered-asc', 'name-asc', 'name-desc',
                'orders-desc', 'spent-desc', 'spent-asc'], true)
        ) {
            JsonResponse::error('invalid_query', 'One or more customer filters are invalid.', 400);
            return null;
        }
        return [
            'page' => $page,
            'limit' => $limit,
            'search' => $this->queryText('q', 100),
            'status' => $status,
            'sort' => $sort === '' ? 'registered-desc' : $sort,
        ];
    }

    private function integerQuery(string $name, int $minimum, int $maximum): ?int
    {
        $value = $_GET[$name] ?? (string) $minimum;
        if (!is_string($value) || preg_match('/^\d{1,6}$/D', $value) !== 1) {
            JsonResponse::error('invalid_query', $name . ' must be a whole number.', 400);
            return null;
        }
        $number = (int) $value;
        if ($number < $minimum || $number > $maximum) {
            JsonResponse::error('invalid_query', $name . ' is outside the allowed range.', 400);
            return null;
        }
        return $number;
    }

    private function queryText(string $name, int $maximum): string
    {
        $value = $_GET[$name] ?? '';
        return is_string($value) ? substr(trim($value), 0, $maximum) : '';
    }

    private function readPayload(): array
    {
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            throw new InvalidArgumentException('Content-Type must be application/json.');
        }
        $body = file_get_contents('php://input', false, null, 0, 2049);
        if ($body === false || strlen($body) > 2048) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        try {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        return is_array($payload) ? $payload : [];
    }
}
