<?php
declare(strict_types=1);

namespace Kidonest\Shipping;

use InvalidArgumentException;
use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class AdminShippingController
{
    public function index(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) return;
        $filters = $this->filters();
        if ($filters === null) return;
        JsonResponse::success((new ShippingRepository($connection))->list($filters));
    }

    public function create(): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) return;
        $this->writeZone($connection, null);
    }

    public function update(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) return;
        $this->writeZone($connection, $id);
    }

    public function delete(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) return;
        if (!(new ShippingRepository($connection))->delete($id)) {
            JsonResponse::error('not_found', 'The shipping zone was not found.', 404);
            return;
        }
        JsonResponse::success(['deleted' => true]);
    }

    private function writeZone(PDO $connection, ?int $id): void
    {
        try {
            $input = ShippingInput::fromPayload($this->readPayload());
            $repository = new ShippingRepository($connection);
            $zone = $id === null ? $repository->create($input) : $repository->update($id, $input);
            if ($zone === null) {
                JsonResponse::error('not_found', 'The shipping zone was not found.', 404);
                return;
            }
            JsonResponse::success(['zone' => $zone]);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_zone', $exception->getMessage(), 422);
        } catch (\DomainException $exception) {
            JsonResponse::error('invalid_zone', $exception->getMessage(), 422);
        }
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
            'SELECT `id`, `role`, `status` FROM `admin_users` WHERE `id` = :id LIMIT 1'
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

    private function filters(): ?array
    {
        $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT);
        $limit = filter_var($_GET['limit'] ?? '10', FILTER_VALIDATE_INT);
        $search = $_GET['q'] ?? '';
        $status = $_GET['status'] ?? '';
        $sort = $_GET['sort'] ?? 'name-asc';
        if ($page === false || $page < 1 || $limit === false || $limit < 1 || $limit > 100
            || !is_string($search) || strlen($search) > 100
            || !is_string($status) || ($status !== '' && !in_array(strtolower($status), ['active', 'inactive'], true))
            || !is_string($sort) || !in_array($sort, ['name-asc','name-desc','charge-asc','charge-desc','delivery-asc','delivery-desc','threshold-asc'], true)
        ) {
            JsonResponse::error('invalid_query', 'The shipping zone query is invalid.', 400);
            return null;
        }
        return ['page' => (int) $page, 'limit' => (int) $limit, 'search' => trim($search),
            'status' => strtolower((string) $status), 'sort' => $sort];
    }

    private function readPayload(): array
    {
        $body = file_get_contents('php://input', false, null, 0, 16385);
        if ($body === false || strlen($body) > 16384) throw new InvalidArgumentException('The request body is invalid.');
        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        if (!is_array($payload)) throw new InvalidArgumentException('The request body is invalid.');
        return $payload;
    }
}
