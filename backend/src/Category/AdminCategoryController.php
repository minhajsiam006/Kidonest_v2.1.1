<?php
declare(strict_types=1);

namespace Kidonest\Category;

use InvalidArgumentException;
use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;
use PDOException;

final class AdminCategoryController
{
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

        JsonResponse::success((new CategoryRepository($connection))->listAdmin($filters));
    }

    public function show(int $id): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $category = $id > 0
            ? (new CategoryRepository($connection))->find($id)
            : null;
        if ($category === null) {
            JsonResponse::error('not_found', 'The category was not found.', 404);
            return;
        }

        JsonResponse::success(['category' => $category]);
    }

    public function create(): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }

        try {
            $payload = $this->readPayload();
            $values = CategoryInput::validate($payload, $connection);
            $category = (new CategoryRepository($connection))->create($values);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_category', $exception->getMessage(), 422);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error(
                    'category_conflict',
                    'A category with this name or slug already exists.',
                    409
                );
                return;
            }
            throw $exception;
        }

        JsonResponse::success(['category' => $category], 201);
    }

    public function update(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        $repository = new CategoryRepository($connection);
        $existing = $id > 0 ? $repository->find($id) : null;
        if ($existing === null) {
            JsonResponse::error('not_found', 'The category was not found.', 404);
            return;
        }

        try {
            $payload = $this->readPayload();
            $values = CategoryInput::validate($payload, $connection, $existing);
            if ($existing['status'] === 'active'
                && $values['status'] === 'inactive'
                && $existing['parentId'] === null
                && $repository->hasActiveChildren($id)
            ) {
                JsonResponse::error(
                    'category_has_active_children',
                    'Deactivate or move its active subcategories before deactivating this category.',
                    409
                );
                return;
            }
            $category = $repository->update($id, $values);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_category', $exception->getMessage(), 422);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error(
                    'category_conflict',
                    'A category with this name or slug already exists.',
                    409
                );
                return;
            }
            throw $exception;
        }

        if ($category === null) {
            JsonResponse::error('not_found', 'The category was not found.', 404);
            return;
        }
        JsonResponse::success(['category' => $category]);
    }

    public function delete(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        if ($id < 1) {
            JsonResponse::error('not_found', 'The category was not found.', 404);
            return;
        }

        try {
            $result = (new CategoryRepository($connection))->delete($id);
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error(
                    'category_in_use',
                    'This category is assigned to products or subcategories and cannot be deleted.',
                    409
                );
                return;
            }
            throw $exception;
        }
        if ($result === null) {
            JsonResponse::error('not_found', 'The category was not found.', 404);
            return;
        }
        if (($result['error'] ?? '') === 'products_assigned') {
            JsonResponse::error(
                'category_in_use',
                'This category is assigned to ' . $result['productCount']
                    . ' product(s) and cannot be deleted.',
                409
            );
            return;
        }
        if (($result['error'] ?? '') === 'subcategories_assigned') {
            JsonResponse::error(
                'category_has_children',
                'Move or delete its subcategories before deleting this category.',
                409
            );
            return;
        }

        JsonResponse::success(['deleted' => true]);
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
            JsonResponse::error('forbidden', 'You are not allowed to manage categories.', 403);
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

        return $connection;
    }

    private function filters(): ?array
    {
        $page = $this->integerQuery($_GET['page'] ?? '1', 'page', 1, 100000);
        if ($page === null) {
            return null;
        }
        $limit = $this->integerQuery($_GET['limit'] ?? '6', 'limit', 1, 100);
        if ($limit === null) {
            return null;
        }
        $search = $_GET['q'] ?? '';
        $status = $_GET['status'] ?? '';
        $parent = $_GET['parent'] ?? '';
        $sort = $_GET['sort'] ?? 'name-asc';
        if (!is_string($search)
            || strlen($search) > 100
            || !is_string($status)
            || !in_array($status, ['', 'active', 'inactive'], true)
            || !is_string($parent)
            || ($parent !== '' && $parent !== 'root'
                && filter_var($parent, FILTER_VALIDATE_INT) === false)
            || !is_string($sort)
            || !in_array($sort, [
                'name-asc',
                'name-desc',
                'products-desc',
                'products-asc',
                'status-asc',
            ], true)
        ) {
            JsonResponse::error('invalid_query', 'The category filters are invalid.', 400);
            return null;
        }
        if ($parent !== '' && $parent !== 'root' && (int) $parent < 1) {
            JsonResponse::error('invalid_query', 'The parent filter is invalid.', 400);
            return null;
        }

        return [
            'page' => $page,
            'limit' => $limit,
            'search' => trim($search),
            'status' => $status,
            'parent' => $parent,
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
        $body = file_get_contents('php://input', false, null, 0, 65537);
        if ($body === false || strlen($body) > 65536) {
            throw new InvalidArgumentException('The category request is too large.');
        }
        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The category request is invalid.');
        }
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Category details are required.');
        }
        return $payload;
    }

    private function isConstraintViolation(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23000';
    }
}
