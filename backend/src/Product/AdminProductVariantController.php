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

final class AdminProductVariantController
{
    private ?array $currentAdmin = null;

    public function index(int $productId): void
    {
        $connection = $this->authenticated(false);
        if ($connection === null) {
            return;
        }
        $product = $productId > 0
            ? (new ProductRepository($connection))->findAdmin($productId)
            : null;
        if ($product === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }
        JsonResponse::success([
            'variants' => (new ProductVariantRepository($connection))
                ->listForProduct($productId),
        ]);
    }

    public function create(int $productId): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        $product = $productId > 0
            ? (new ProductRepository($connection))->findAdmin($productId)
            : null;
        if ($product === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        try {
            $values = ProductVariantInput::validate(
                $this->readPayload(),
                null,
                $product['regularPrice'],
                $product['salePrice']
            );
            $variant = (new ProductVariantRepository($connection))
                ->create($productId, $values, $this->currentAdmin);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_variant', $exception->getMessage(), 422);
            return;
        } catch (\DomainException $exception) {
            JsonResponse::error('variant_conflict', $exception->getMessage(), 409);
            return;
        } catch (\OutOfBoundsException $exception) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error('sku_conflict', 'This SKU is already in use.', 409);
                return;
            }
            throw $exception;
        }

        JsonResponse::success(['variant' => $variant], 201);
    }

    public function update(int $productId, int $variantId): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        $product = $productId > 0
            ? (new ProductRepository($connection))->findAdmin($productId)
            : null;
        $repository = new ProductVariantRepository($connection);
        $existing = $product !== null && $variantId > 0
            ? $repository->findForProduct($productId, $variantId)
            : null;
        if ($product === null || $existing === null) {
            JsonResponse::error('not_found', 'The product variant was not found.', 404);
            return;
        }

        try {
            $values = ProductVariantInput::validate(
                $this->readPayload(),
                $existing,
                $product['regularPrice'],
                $product['salePrice']
            );
            $variant = $repository->update($productId, $variantId, $values);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_variant', $exception->getMessage(), 422);
            return;
        } catch (\DomainException $exception) {
            JsonResponse::error('variant_conflict', $exception->getMessage(), 409);
            return;
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                JsonResponse::error('sku_conflict', 'This SKU is already in use.', 409);
                return;
            }
            throw $exception;
        }
        if ($variant === null) {
            JsonResponse::error('not_found', 'The product variant was not found.', 404);
            return;
        }

        JsonResponse::success(['variant' => $variant]);
    }

    public function delete(int $productId, int $variantId): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        if ($productId < 1 || $variantId < 1) {
            JsonResponse::error('not_found', 'The product variant was not found.', 404);
            return;
        }

        try {
            $deleted = (new ProductVariantRepository($connection))
                ->delete($productId, $variantId);
        } catch (\OutOfBoundsException $exception) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }
        if (!$deleted) {
            JsonResponse::error('not_found', 'The product variant was not found.', 404);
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
            JsonResponse::error('forbidden', 'You are not allowed to manage product variants.', 403);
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
            'id' => (int) $admin['id'],
            'name' => (string) $admin['name'],
        ];

        return $connection;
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
            throw new InvalidArgumentException('The variant request is too large.');
        }
        try {
            $decoded = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The variant request is invalid.');
        }
        if (!$decoded instanceof \stdClass) {
            throw new InvalidArgumentException('Variant details are required.');
        }
        $payload = get_object_vars($decoded);
        if (array_key_exists('optionValues', $payload)) {
            if (!$payload['optionValues'] instanceof \stdClass) {
                throw new InvalidArgumentException('Additional variant options must be a JSON object.');
            }
            $payload['optionValues'] = get_object_vars($payload['optionValues']);
        }

        return $payload;
    }

    private function isConstraintViolation(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23000';
    }
}
