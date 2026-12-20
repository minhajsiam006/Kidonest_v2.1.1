<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DomainException;
use InvalidArgumentException;
use Kidonest\Auth\CsrfGuard;
use Kidonest\Auth\SessionManager;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use OutOfBoundsException;
use PDO;
use PDOException;

final class AdminCouponController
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
        JsonResponse::success((new CouponRepository($connection))->list($filters));
    }

    public function create(): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        try {
            $coupon = (new CouponRepository($connection))->create($this->readPayload());
            JsonResponse::success(['coupon' => $coupon], 201);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_coupon', $exception->getMessage(), 422);
        } catch (PDOException $exception) {
            $this->storageError($exception);
        }
    }

    public function update(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        try {
            $coupon = (new CouponRepository($connection))->update($id, $this->readPayload());
            JsonResponse::success(['coupon' => $coupon]);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_coupon', $exception->getMessage(), 422);
        } catch (OutOfBoundsException) {
            JsonResponse::error('not_found', 'The coupon was not found.', 404);
        } catch (PDOException $exception) {
            $this->storageError($exception);
        }
    }

    public function setStatus(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        try {
            $payload = $this->readPayload();
            if (array_keys($payload) !== ['status'] || !is_string($payload['status'] ?? null)) {
                throw new InvalidArgumentException('Only coupon status may be updated.');
            }
            $status = strtolower(trim($payload['status']));
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Coupon status must be active or inactive.');
            }
            $coupon = (new CouponRepository($connection))->setStatus($id, $status);
            if ($coupon === null) {
                JsonResponse::error('not_found', 'The coupon was not found.', 404);
                return;
            }
            JsonResponse::success(['coupon' => $coupon]);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_coupon_status', $exception->getMessage(), 422);
        } catch (PDOException) {
            JsonResponse::error('coupon_storage_unavailable', 'Coupon status could not be updated.', 503);
        }
    }

    public function delete(int $id): void
    {
        $connection = $this->authenticated(true);
        if ($connection === null) {
            return;
        }
        try {
            if (!(new CouponRepository($connection))->delete($id)) {
                JsonResponse::error('not_found', 'The coupon was not found.', 404);
                return;
            }
            JsonResponse::success(['deleted' => true]);
        } catch (DomainException $exception) {
            JsonResponse::error('coupon_in_use', $exception->getMessage(), 409);
        } catch (PDOException) {
            JsonResponse::error('coupon_storage_unavailable', 'The coupon could not be deleted.', 503);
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
            JsonResponse::error('forbidden', 'You are not allowed to manage coupons.', 403);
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
        if ($page === null || $limit === null) {
            return null;
        }
        $status = $this->queryText('status', 16);
        $type = $this->queryText('discountType', 16);
        $sort = $this->queryText('sort', 24);
        if (!in_array($status, ['', 'active', 'inactive'], true)
            || !in_array($type, ['', 'fixed', 'percentage'], true)
            || !in_array($sort, ['', 'code-asc', 'code-desc', 'value-asc', 'value-desc',
                'expiry-asc', 'expiry-desc', 'used-desc'], true)
        ) {
            JsonResponse::error('invalid_query', 'One or more coupon filters are invalid.', 400);
            return null;
        }
        return [
            'page' => $page,
            'limit' => $limit,
            'search' => $this->queryText('q', 32),
            'status' => $status,
            'discountType' => $type,
            'sort' => $sort === '' ? 'code-asc' : $sort,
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
        $body = file_get_contents('php://input', false, null, 0, 8193);
        if ($body === false || strlen($body) > 8192) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        try {
            $payload = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        return is_array($payload) ? $payload : [];
    }

    private function storageError(PDOException $exception): void
    {
        if ((string) ($exception->errorInfo[0] ?? '') === '23000') {
            JsonResponse::error('coupon_code_conflict', 'A coupon with that code already exists.', 409);
            return;
        }
        JsonResponse::error('coupon_storage_unavailable', 'The coupon could not be saved.', 503);
    }
}
