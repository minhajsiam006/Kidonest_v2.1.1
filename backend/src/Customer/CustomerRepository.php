<?php
declare(strict_types=1);

namespace Kidonest\Customer;

use PDO;
use RuntimeException;

final class CustomerRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function upsertFromCheckout(array $customer): int
    {
        $name = trim((string) $customer['customerName']);
        $phone = trim((string) $customer['customerPhone']);
        $statement = $this->connection->prepare(
            'INSERT INTO `customers` ('
            . '`name`, `name_normalized`, `phone`, `phone_normalized`, `email`, '
            . '`address_line1`, `district`, `area`, `status`'
            . ') VALUES ('
            . ':name, :name_key, :phone, :phone_key, :email, :address, :district, :area, \'active\''
            . ') ON DUPLICATE KEY UPDATE '
            . '`id` = LAST_INSERT_ID(`id`), `name` = VALUES(`name`), `phone` = VALUES(`phone`), '
            . '`email` = IF(VALUES(`email`) = \'\', `email`, VALUES(`email`)), '
            . '`address_line1` = VALUES(`address_line1`), `district` = VALUES(`district`), '
            . '`area` = VALUES(`area`)'
        );
        $statement->execute([
            'name' => $name,
            'name_key' => CustomerIdentity::nameKey($name),
            'phone' => $phone,
            'phone_key' => CustomerIdentity::phoneKey($phone),
            'email' => trim((string) ($customer['customerEmail'] ?? '')),
            'address' => trim((string) $customer['addressLine1']),
            'district' => trim((string) $customer['district']),
            'area' => trim((string) $customer['area']),
        ]);
        $id = (int) $this->connection->lastInsertId();
        if ($id < 1) {
            throw new RuntimeException('Customer could not be saved.');
        }

        return $id;
    }

    public function listAdmin(array $filters): array
    {
        $where = [];
        $parameters = [];
        if ($filters['search'] !== '') {
            $phoneKey = CustomerIdentity::phoneKey($filters['search']);
            $phoneSearch = $phoneKey === '' ? '' : ' OR c.`phone_normalized` LIKE :phone_key';
            $where[] = '(c.`name` LIKE :name OR c.`email` LIKE :email OR c.`phone` LIKE :phone'
                . $phoneSearch . ')';
            $search = '%' . $filters['search'] . '%';
            $parameters = [
                'name' => $search,
                'email' => $search,
                'phone' => $search,
            ];
            if ($phoneKey !== '') {
                $parameters['phone_key'] = '%' . $phoneKey . '%';
            }
        }
        if ($filters['status'] !== '') {
            $where[] = 'c.`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        $whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT COUNT(*) FROM `customers` c WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $sorts = [
            'registered-desc' => 'c.`created_at` DESC, c.`id` DESC',
            'registered-asc' => 'c.`created_at` ASC, c.`id` ASC',
            'name-asc' => 'c.`name` ASC, c.`id` ASC',
            'name-desc' => 'c.`name` DESC, c.`id` DESC',
            'orders-desc' => '`order_count` DESC, c.`name` ASC',
            'spent-desc' => '`total_spent` DESC, c.`name` ASC',
            'spent-asc' => '`total_spent` ASC, c.`name` ASC',
        ];
        $statement = $this->connection->prepare(
            'SELECT c.`id`, c.`name`, c.`phone`, c.`email`, c.`address_line1`, '
            . 'c.`district`, c.`area`, c.`status`, c.`created_at`, '
            . 'COALESCE(os.`order_count`, 0) AS `order_count`, '
            . 'COALESCE(os.`total_spent`, 0) AS `total_spent`, os.`last_order_at` '
            . 'FROM `customers` c LEFT JOIN ('
            . 'SELECT `customer_id`, COUNT(*) AS `order_count`, '
            . 'SUM(CASE WHEN `status` <> \'cancelled\' THEN `grand_total` ELSE 0 END) AS `total_spent`, '
            . 'MAX(`created_at`) AS `last_order_at` FROM `orders` '
            . 'WHERE `customer_id` IS NOT NULL GROUP BY `customer_id`'
            . ') os ON os.`customer_id` = c.`id` WHERE ' . $whereSql
            . ' ORDER BY ' . ($sorts[$filters['sort']] ?? $sorts['registered-desc'])
            . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['limit'], PDO::PARAM_INT);
        $statement->execute();

        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'COALESCE(SUM(`status` = \'active\'), 0) AS `active`, '
            . 'COALESCE(SUM(`status` = \'inactive\'), 0) AS `inactive`, '
            . '(SELECT COALESCE(SUM(`grand_total`), 0) FROM `orders` '
            . 'WHERE `status` <> \'cancelled\') AS `lifetime_value` FROM `customers`'
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'customers' => array_map([self::class, 'format'], $statement->fetchAll(PDO::FETCH_ASSOC)),
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
            'summary' => [
                'totalCustomers' => (int) ($summary['total'] ?? 0),
                'activeCustomers' => (int) ($summary['active'] ?? 0),
                'inactiveCustomers' => (int) ($summary['inactive'] ?? 0),
                'lifetimeValue' => (string) ($summary['lifetime_value'] ?? '0.00'),
            ],
        ];
    }

    public function findAdmin(int $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT c.`id`, c.`name`, c.`phone`, c.`email`, c.`address_line1`, '
            . 'c.`district`, c.`area`, c.`status`, c.`created_at`, '
            . 'COUNT(o.`id`) AS `order_count`, '
            . 'COALESCE(SUM(CASE WHEN o.`status` <> \'cancelled\' THEN o.`grand_total` ELSE 0 END), 0) AS `total_spent`, '
            . 'MAX(o.`created_at`) AS `last_order_at` '
            . 'FROM `customers` c LEFT JOIN `orders` o ON o.`customer_id` = c.`id` '
            . 'WHERE c.`id` = :id GROUP BY c.`id` LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $history = $this->connection->prepare(
            'SELECT `id`, `order_number`, `created_at`, `status`, `grand_total`, '
            . '(SELECT COUNT(*) FROM `order_items` WHERE `order_id` = `orders`.`id`) AS `item_count` '
            . 'FROM `orders` WHERE `customer_id` = :id ORDER BY `created_at` DESC, `id` DESC'
        );
        $history->execute(['id' => $id]);
        $customer = self::format($row);
        $customer['orders'] = array_map(
            static fn (array $order): array => [
                'id' => (int) $order['id'],
                'orderNumber' => (string) $order['order_number'],
                'createdAt' => (string) $order['created_at'],
                'status' => (string) $order['status'],
                'grandTotal' => (string) $order['grand_total'],
                'itemCount' => (int) $order['item_count'],
            ],
            $history->fetchAll(PDO::FETCH_ASSOC)
        );

        return $customer;
    }

    public function updateStatus(int $id, string $status): bool
    {
        $statement = $this->connection->prepare(
            'UPDATE `customers` SET `status` = :status WHERE `id` = :id'
        );
        $statement->execute(['status' => $status, 'id' => $id]);

        return $statement->rowCount() > 0 || $this->findAdmin($id) !== null;
    }

    private static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'phone' => (string) $row['phone'],
            'email' => (string) $row['email'],
            'addressLine1' => (string) $row['address_line1'],
            'district' => (string) $row['district'],
            'area' => (string) $row['area'],
            'status' => (string) $row['status'],
            'createdAt' => (string) $row['created_at'],
            'orderCount' => (int) $row['order_count'],
            'totalSpent' => (string) $row['total_spent'],
            'lastOrderAt' => $row['last_order_at'] === null ? null : (string) $row['last_order_at'],
        ];
    }
}
