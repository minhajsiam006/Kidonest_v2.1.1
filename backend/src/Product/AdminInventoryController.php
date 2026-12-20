<?php
declare(strict_types=1);

namespace Kidonest\Product;

use InvalidArgumentException;
use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;
use PDOException;

final class AdminInventoryController
{
    private ?array $admin = null;

    public function index(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $filters = $this->filters();
        if ($filters === null) {
            return;
        }
        JsonResponse::success((new InventoryRepository($connection))->list($filters));
    }

    public function show(string $itemType, int $itemId): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        if (!in_array($itemType, ['product', 'variant'], true) || $itemId < 1) {
            JsonResponse::error('not_found', 'The inventory item was not found.', 404);
            return;
        }
        $item = (new InventoryRepository($connection))->findItem($itemType, $itemId);
        if ($item === null) {
            JsonResponse::error('not_found', 'The inventory item was not found.', 404);
            return;
        }
        JsonResponse::success(['item' => $item]);
    }

    public function movements(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $itemType = $_GET['itemType'] ?? null;
        $itemId = $_GET['itemId'] ?? null;
        if ($itemType !== null
            && (!is_string($itemType) || !in_array($itemType, ['product', 'variant'], true))
        ) {
            JsonResponse::error('invalid_query', 'The inventory item type is invalid.', 400);
            return;
        }
        if (($itemType === null) !== ($itemId === null)) {
            JsonResponse::error(
                'invalid_query',
                'Provide both itemType and itemId to filter movements.',
                400
            );
            return;
        }
        $parsedItemId = $itemId === null ? null : $this->integerQuery($itemId, 'itemId', 1, 2147483647);
        if ($itemId !== null && $parsedItemId === null) {
            return;
        }
        $page = $this->integerQuery($_GET['page'] ?? '1', 'page', 1, 100000);
        $limit = $this->integerQuery($_GET['limit'] ?? '20', 'limit', 1, 100);
        if ($page === null || $limit === null) {
            return;
        }
        JsonResponse::success((new InventoryRepository($connection))->movements(
            $itemType,
            $parsedItemId,
            $page,
            $limit
        ));
    }

    public function adjust(): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null || $this->admin === null) {
            return;
        }

        try {
            $input = InventoryInput::adjustment(
                $this->readPayload(),
                $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null
            );
            $result = (new InventoryRepository($connection))->adjust(
                $input,
                (int) $this->admin['id'],
                (string) $this->admin['name']
            );
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_adjustment', $exception->getMessage(), 422);
            return;
        } catch (\DomainException $exception) {
            JsonResponse::error('invalid_adjustment', $exception->getMessage(), 422);
            return;
        } catch (\OutOfBoundsException $exception) {
            JsonResponse::error('not_found', 'The inventory item was not found.', 404);
            return;
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23000') {
                JsonResponse::error(
                    'adjustment_conflict',
                    'This stock adjustment could not be applied.',
                    409
                );
                return;
            }
            throw $exception;
        }

        JsonResponse::success($result);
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
            'SELECT `id`, `name`, `role`, `status` FROM `admin_users` '
            . 'WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $adminId]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($admin) || $admin['status'] !== 'active') {
            SessionManager::destroy();
            JsonResponse::error('unauthenticated', 'Authentication is required.', 401);
            return null;
        }
        if (!in_array($admin['role'], ['owner', 'admin'], true)) {
            JsonResponse::error('forbidden', 'You are not allowed to manage inventory.', 403);
            return null;
        }
        if ($write && !CsrfGuard::isValid()) {
            JsonResponse::error(
                'csrf_token_invalid',
                'A valid CSRF token is required.',
                403
            );
            return null;
        }
        $this->admin = $admin;

        return $connection;
    }

    private function filters(): ?array
    {
        $page = $this->integerQuery($_GET['page'] ?? '1', 'page', 1, 100000);
        $limit = $this->integerQuery($_GET['limit'] ?? '10', 'limit', 1, 100);
        if ($page === null || $limit === null) {
            return null;
        }
        $search = $_GET['q'] ?? '';
        $category = $_GET['category'] ?? '';
        $status = $_GET['status'] ?? '';
        $sort = $_GET['sort'] ?? 'name-asc';
        if (!is_string($search)
            || strlen($search) > 100
            || !is_string($category)
            || ($category !== ''
                && (strlen($category) > 70
                    || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $category) !== 1))
            || !is_string($status)
            || ($status !== '' && !in_array(
                $status,
                ['in-stock', 'low-stock', 'out-of-stock'],
                true
            ))
            || !is_string($sort)
            || !in_array($sort, [
                'name-asc',
                'name-desc',
                'stock-asc',
                'stock-desc',
                'value-asc',
                'value-desc',
            ], true)
        ) {
            JsonResponse::error('invalid_query', 'The inventory query is invalid.', 400);
            return null;
        }

        return [
            'page' => $page,
            'limit' => $limit,
            'search' => trim($search),
            'category' => $category,
            'status' => $status,
            'sort' => $sort,
        ];
    }

    private function integerQuery(
        mixed $value,
        string $label,
        int $minimum,
        int $maximum
    ): ?int {
        $parsed = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT)
            : false;
        if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
            JsonResponse::error(
                'invalid_query',
                'The ' . $label . ' parameter is invalid.',
                400
            );
            return null;
        }

        return $parsed;
    }

    private function readPayload(): array
    {
        $contentType = strtolower(trim(explode(
            ';',
            (string) ($_SERVER['CONTENT_TYPE'] ?? '')
        )[0]));
        if ($contentType !== 'application/json') {
            throw new InvalidArgumentException('Content-Type must be application/json.');
        }
        $body = file_get_contents('php://input', false, null, 0, 32769);
        if ($body === false || strlen($body) > 32768) {
            throw new InvalidArgumentException('The inventory request is too large.');
        }
        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The inventory request is invalid.');
        }
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Inventory adjustment details are required.');
        }

        return $payload;
    }
}
