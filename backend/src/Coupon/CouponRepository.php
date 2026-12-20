<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use PDO;
use RuntimeException;
use Throwable;

final class CouponRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function list(array $filters): array
    {
        $where = [];
        $parameters = [];
        if ($filters['search'] !== '') {
            $where[] = '`code` LIKE :search';
            $parameters['search'] = '%' . strtoupper($filters['search']) . '%';
        }
        if ($filters['status'] !== '') {
            $where[] = '`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        if ($filters['discountType'] !== '') {
            $where[] = '`discount_type` = :discount_type';
            $parameters['discount_type'] = $filters['discountType'];
        }
        $whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);
        $sorts = [
            'code-asc' => '`code` ASC',
            'code-desc' => '`code` DESC',
            'value-asc' => '`discount_value` ASC, `code` ASC',
            'value-desc' => '`discount_value` DESC, `code` ASC',
            'expiry-asc' => '`expires_at` ASC, `code` ASC',
            'expiry-desc' => '`expires_at` DESC, `code` DESC',
            'used-desc' => '`usage_count` DESC, `code` ASC',
        ];
        $count = $this->connection->prepare('SELECT COUNT(*) FROM `coupons` WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $statement = $this->connection->prepare(
            'SELECT * FROM `coupons` WHERE ' . $whereSql
            . ' ORDER BY ' . $sorts[$filters['sort']] . ', `id` DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['limit'], PDO::PARAM_INT);
        $statement->execute();
        $coupons = array_map([Coupon::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'COALESCE(SUM(`status` = \'active\'), 0) AS `active`, '
            . 'COALESCE(SUM(`usage_count`), 0) AS `redemptions` FROM `coupons`'
        )->fetch(PDO::FETCH_ASSOC);
        $expiring = $this->connection->prepare(
            'SELECT COUNT(*) FROM `coupons` WHERE `status` = \'active\' '
            . 'AND `expires_at` BETWEEN :now AND :soon'
        );
        $now = new DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka'));
        $expiring->execute([
            'now' => $now->format('Y-m-d H:i:s'),
            'soon' => $now->modify('+30 days')->format('Y-m-d H:i:s'),
        ]);

        return [
            'coupons' => $coupons,
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'active' => (int) ($summary['active'] ?? 0),
                'redemptions' => (int) ($summary['redemptions'] ?? 0),
                'expiring' => (int) $expiring->fetchColumn(),
            ],
        ];
    }

    public function findById(int $id): ?Coupon
    {
        $statement = $this->connection->prepare('SELECT * FROM `coupons` WHERE `id` = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? Coupon::fromRow($row) : null;
    }

    public function findByCode(string $code): ?Coupon
    {
        $statement = $this->connection->prepare('SELECT * FROM `coupons` WHERE `code` = :code LIMIT 1');
        $statement->execute(['code' => CouponInput::normalizeCode($code)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? Coupon::fromRow($row) : null;
    }

    public function findByCodeForUpdate(string $code): ?Coupon
    {
        $this->requireTransaction();
        $statement = $this->connection->prepare(
            'SELECT * FROM `coupons` WHERE `code` = :code LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['code' => CouponInput::normalizeCode($code)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? Coupon::fromRow($row) : null;
    }

    public function create(array $payload): Coupon
    {
        $input = CouponInput::fromPayload($payload);
        $this->save($input);
        return $this->findById((int) $this->connection->lastInsertId())
            ?? throw new RuntimeException('Created coupon could not be loaded.');
    }

    public function update(int $id, array $payload): Coupon
    {
        $input = CouponInput::fromPayload($payload);
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare('SELECT `usage_count` FROM `coupons` WHERE `id` = :id FOR UPDATE');
            $lock->execute(['id' => $id]);
            $usageCount = $lock->fetchColumn();
            if ($usageCount === false) {
                throw new OutOfBoundsException('Coupon not found.');
            }
            if ($input['usageLimit'] !== null && (int) $usageCount > $input['usageLimit']) {
                throw new InvalidArgumentException('Usage limit cannot be lower than the current used count.');
            }
            $input['id'] = $id;
            $this->save($input);
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->findById($id) ?? throw new OutOfBoundsException('Coupon not found.');
    }

    public function setStatus(int $id, string $status): ?Coupon
    {
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'SELECT `id`, `expires_at` FROM `coupons` WHERE `id` = :id FOR UPDATE'
            );
            $statement->execute(['id' => $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->connection->commit();
                return null;
            }
            if ($status === 'active'
                && new DateTimeImmutable((string) $row['expires_at'], new \DateTimeZone('Asia/Dhaka'))
                    < new DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka'))
            ) {
                throw new InvalidArgumentException('An expired coupon cannot be activated.');
            }
            $update = $this->connection->prepare('UPDATE `coupons` SET `status` = :status WHERE `id` = :id');
            $update->execute(['status' => $status, 'id' => $id]);
            $coupon = $this->findById($id);
            $this->connection->commit();
            return $coupon;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $id): bool
    {
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare(
                'SELECT `status` FROM `coupons` WHERE `id` = :id FOR UPDATE'
            );
            $lock->execute(['id' => $id]);
            $status = $lock->fetchColumn();
            if ($status === false) {
                $this->connection->commit();
                return false;
            }
            if ($status !== 'inactive') {
                throw new DomainException('Deactivate the coupon before deleting it.');
            }
            $redemptions = $this->connection->prepare(
                'SELECT COUNT(*) FROM `coupon_redemptions` WHERE `coupon_id` = :id'
            );
            $redemptions->execute(['id' => $id]);
            if ((int) $redemptions->fetchColumn() > 0) {
                throw new DomainException('A coupon with redemption history cannot be deleted.');
            }
            $delete = $this->connection->prepare('DELETE FROM `coupons` WHERE `id` = :id');
            $delete->execute(['id' => $id]);
            $this->connection->commit();
            return $delete->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function recordRedemption(
        Coupon $coupon,
        int $orderId,
        int $discountCents,
        int $subtotalCents
    ): void
    {
        $this->requireTransaction();
        $increment = $this->connection->prepare(
            'UPDATE `coupons` SET `usage_count` = `usage_count` + 1 '
            . 'WHERE `id` = :id AND `status` = \'active\' '
            . 'AND `starts_at` <= :starts_now AND `expires_at` >= :expires_now '
            .             'AND `minimum_subtotal` <= :subtotal '
            . 'AND (`usage_limit` IS NULL OR `usage_count` < `usage_limit`)'
        );
        $increment->execute([
            'id' => $coupon->id,
            'starts_now' => (new DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka')))->format('Y-m-d H:i:s'),
            'expires_now' => (new DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka')))->format('Y-m-d H:i:s'),
            'subtotal' => CouponMoney::fromMinorUnits($subtotalCents),
        ]);
        if ($increment->rowCount() !== 1) {
            throw new DomainException('The coupon is invalid or no longer available.');
        }
        $redemption = $this->connection->prepare(
            'INSERT INTO `coupon_redemptions` (`coupon_id`, `order_id`, `discount_amount`) '
            . 'VALUES (:coupon_id, :order_id, :discount)'
        );
        $redemption->execute([
            'coupon_id' => $coupon->id,
            'order_id' => $orderId,
            'discount' => CouponMoney::fromMinorUnits($discountCents),
        ]);
    }

    public function releaseRedemptionForOrder(int $orderId): bool
    {
        $this->requireTransaction();
        $statement = $this->connection->prepare(
            'SELECT `id`, `coupon_id`, `status` FROM `coupon_redemptions` '
            . 'WHERE `order_id` = :order_id LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);
        $redemption = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($redemption) || $redemption['status'] === 'released') {
            return false;
        }
        if ($redemption['status'] !== 'redeemed') {
            throw new RuntimeException('Coupon redemption has an unsupported status.');
        }
        $decrement = $this->connection->prepare(
            'UPDATE `coupons` SET `usage_count` = `usage_count` - 1 '
            . 'WHERE `id` = :id AND `usage_count` > 0'
        );
        $decrement->execute(['id' => (int) $redemption['coupon_id']]);
        if ($decrement->rowCount() !== 1) {
            throw new RuntimeException('Coupon usage count could not be released safely.');
        }
        $release = $this->connection->prepare(
            'UPDATE `coupon_redemptions` SET `status` = \'released\', `released_at` = CURRENT_TIMESTAMP '
            . 'WHERE `id` = :id AND `status` = \'redeemed\''
        );
        $release->execute(['id' => (int) $redemption['id']]);
        if ($release->rowCount() !== 1) {
            throw new RuntimeException('Coupon redemption could not be released safely.');
        }
        return true;
    }

    private function save(array $input): void
    {
        $params = [
            'code' => $input['code'],
            'type' => $input['discountType'],
            'value' => $input['discountType'] === 'percentage'
                ? number_format($input['discountValueCents'] / 100, 2, '.', '')
                : CouponMoney::fromMinorUnits($input['discountValueCents']),
            'minimum' => CouponMoney::fromMinorUnits($input['minimumSubtotalCents']),
            'limit' => $input['usageLimit'],
            'starts' => $input['startsAt']->format('Y-m-d H:i:s'),
            'expires' => $input['expiresAt']->format('Y-m-d H:i:s'),
            'status' => $input['status'],
        ];
        if (isset($input['id'])) {
            $params['id'] = $input['id'];
            $statement = $this->connection->prepare(
                'UPDATE `coupons` SET `code` = :code, `discount_type` = :type, '
                . '`discount_value` = :value, `minimum_subtotal` = :minimum, '
                . '`usage_limit` = :limit, `starts_at` = :starts, `expires_at` = :expires, '
                . '`status` = :status WHERE `id` = :id'
            );
        } else {
            $statement = $this->connection->prepare(
                'INSERT INTO `coupons` (`code`, `discount_type`, `discount_value`, '
                . '`minimum_subtotal`, `usage_limit`, `starts_at`, `expires_at`, `status`) '
                . 'VALUES (:code, :type, :value, :minimum, :limit, :starts, :expires, :status)'
            );
        }
        $statement->execute($params);
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->inTransaction()) {
            throw new LogicException('Coupon redemption operations require an active transaction.');
        }
    }
}
