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

final class AdminProductController
{
    private ?array $currentAdmin = null;

    public function index(): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }

        $filters = $this->filters(false);
        if ($filters === null) {
            return;
        }
        JsonResponse::success((new ProductRepository($connection))->listAdmin($filters));
    }

    public function show(int $id): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        if ($id < 1) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        $product = (new ProductRepository($connection))->findAdmin($id);
        if ($product === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }
        JsonResponse::success(['product' => $product]);
    }

    public function create(): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }

        try {
            $request = ProductInput::readRequest();
            if (!is_array($request['payload'])) {
                throw new InvalidArgumentException('Product details are required.');
            }
            $values = ProductInput::validate($request['payload'], null, $connection);
            $images = ProductImageStorage::store($request['files'], $values['name']);
            try {
                $product = (new ProductRepository($connection))->create(
                    $values,
                    $images,
                    $this->currentAdmin
                );
            } catch (\Throwable $exception) {
                ProductImageStorage::removePaths(array_column($images, 'path'));
                throw $exception;
            }
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_product', $exception->getMessage(), 422);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error('product_conflict', 'The SKU is already in use.', 409);
                return;
            }
            throw $exception;
        }

        JsonResponse::success(['product' => $product], 201);
    }

    public function update(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        if ($id < 1) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        $repository = new ProductRepository($connection);
        $existing = $repository->findAdmin($id);
        if ($existing === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        try {
            $request = ProductInput::readRequest();
            if (!is_array($request['payload'])) {
                throw new InvalidArgumentException('Product details are required.');
            }
            $values = ProductInput::validate($request['payload'], $existing, $connection);
            $images = ProductImageStorage::store($request['files'], $values['name']);
            try {
                $result = $repository->update(
                    $id,
                    $values,
                    $images,
                    $images !== [],
                    $this->currentAdmin
                );
            } catch (\Throwable $exception) {
                ProductImageStorage::removePaths(array_column($images, 'path'));
                throw $exception;
            }
            if ($images !== []) {
                ProductImageStorage::removeNames($result['oldStorageNames']);
            }
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_product', $exception->getMessage(), 422);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error('product_conflict', 'The SKU is already in use.', 409);
                return;
            }
            throw $exception;
        }

        JsonResponse::success(['product' => $result['product']]);
    }

    public function delete(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        if ($id < 1) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        $result = (new ProductRepository($connection))->delete($id);
        if ($result === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }
        ProductImageStorage::removeNames($result['storageNames']);
        JsonResponse::success(['deleted' => true]);
    }

    public function image(int $productId, string $publicId): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }

        $image = (new ProductRepository($connection))->findAdminImage($productId, $publicId);
        if ($image === null) {
            JsonResponse::error('not_found', 'The product image was not found.', 404);
            return;
        }
        $path = ProductImageStorage::path((string) $image['storage_name']);
        if (!is_file($path) || !is_readable($path)) {
            JsonResponse::error('not_found', 'The product image was not found.', 404);
            return;
        }

        header('Content-Type: ' . $image['mime_type']);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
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
            'SELECT `name`, `role`, `status` FROM `admin_users` '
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
            JsonResponse::error('forbidden', 'You are not allowed to manage products.', 403);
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
        $this->currentAdmin = [
            'id' => $adminId,
            'name' => (string) $admin['name'],
        ];

        return $connection;
    }

    private function filters(bool $storefront): ?array
    {
        $query = $_GET;
        $page = $this->integerQuery($query['page'] ?? '1', 'page', 1, 100000);
        if ($page === null) {
            return null;
        }
        $defaultLimit = $storefront ? 24 : 5;
        $limit = $this->integerQuery(
            $query['limit'] ?? (string) $defaultLimit,
            'limit',
            1,
            100
        );
        if ($limit === null) {
            return null;
        }
        $search = $query['q'] ?? '';
        if (!is_string($search) || strlen($search) > 100) {
            JsonResponse::error('invalid_query', 'Search text is invalid.', 400);
            return null;
        }

        $category = $query['category'] ?? '';
        if (!is_string($category)
            || ($category !== ''
                && (strlen($category) > 70
                    || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $category) !== 1))
        ) {
            JsonResponse::error('invalid_query', 'Product category is invalid.', 400);
            return null;
        }

        $status = $query['status'] ?? '';
        if (!$storefront
            && (!is_string($status)
                || ($status !== '' && !in_array($status, ['draft', 'published'], true)))
        ) {
            JsonResponse::error('invalid_query', 'Product status is invalid.', 400);
            return null;
        }

        $stock = $query['stock'] ?? '';
        if (!$storefront
            && (!is_string($stock)
                || ($stock !== '' && !in_array(
                    $stock,
                    ['in-stock', 'low-stock', 'out-of-stock'],
                    true
                )))
        ) {
            JsonResponse::error('invalid_query', 'Stock filter is invalid.', 400);
            return null;
        }

        $sort = $query['sort'] ?? 'created-desc';
        if (!$storefront
            && (!is_string($sort)
                || !in_array($sort, [
                    'created-desc',
                    'name-asc',
                    'name-desc',
                    'price-asc',
                    'price-desc',
                    'stock-asc',
                    'stock-desc',
                ], true))
        ) {
            JsonResponse::error('invalid_query', 'Product sort order is invalid.', 400);
            return null;
        }

        return [
            'page' => $page,
            'limit' => $limit,
            'search' => trim($search),
            'category' => $category,
            'status' => $storefront ? '' : $status,
            'stock' => $storefront ? '' : $stock,
            'sort' => $storefront ? 'created-desc' : $sort,
        ];
    }

    private function integerQuery(
        mixed $value,
        string $label,
        int $minimum,
        int $maximum
    ): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            JsonResponse::error('invalid_query', 'The ' . $label . ' parameter is invalid.', 400);
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
            JsonResponse::error('invalid_query', 'The ' . $label . ' parameter is invalid.', 400);
            return null;
        }
        return $parsed;
    }

    private function isConstraintViolation(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23000';
    }
}
