<?php
declare(strict_types=1);

namespace Kidonest\Order;

use Kidonest\Coupon\CouponRepository;
use PDO;
use OutOfBoundsException;

final class OrderRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function list(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        if ($filters['status'] !== '') {
            $where[] = '`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        if ($filters['paymentStatus'] !== '') {
            $where[] = '`payment_status` = :payment_status';
            $parameters['payment_status'] = $filters['paymentStatus'];
        }
        if ($filters['search'] !== '') {
            $where[] = '(`order_number` LIKE :search OR `customer_name` LIKE :customer)';
            $parameters['search'] = '%' . $filters['search'] . '%';
            $parameters['customer'] = '%' . $filters['search'] . '%';
        }
        $whereSql = implode(' AND ', $where);
        $orderBy = [
            'date_desc' => '`created_at` DESC, `id` DESC',
            'date_asc' => '`created_at` ASC, `id` ASC',
            'total_desc' => '`grand_total` DESC, `id` DESC',
            'total_asc' => '`grand_total` ASC, `id` ASC',
            'customer_asc' => '`customer_name` ASC, `id` DESC',
        ][$filters['sort']];
        $count = $this->connection->prepare('SELECT COUNT(*) FROM `orders` WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $statement = $this->connection->prepare(
            'SELECT `id` FROM `orders` WHERE ' . $whereSql
            . ' ORDER BY ' . $orderBy . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) $statement->bindValue(':' . $key, $value);
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['limit'], PDO::PARAM_INT);
        $statement->execute();
        $orders = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $order = $this->find((int) $id);
            if ($order !== null) $orders[] = $order;
        }
        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'SUM(CASE WHEN `status` = \'pending\' THEN 1 ELSE 0 END) AS `pending`, '
            . 'SUM(CASE WHEN `status` = \'processing\' THEN 1 ELSE 0 END) AS `processing`, '
            . 'COALESCE(SUM(CASE WHEN `payment_status` = \'paid\' THEN `grand_total` ELSE 0 END), 0) AS `paidRevenue` '
            . 'FROM `orders`'
        )->fetch(PDO::FETCH_ASSOC);
        return [
            'orders' => $orders,
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'pending' => (int) ($summary['pending'] ?? 0),
                'processing' => (int) ($summary['processing'] ?? 0),
                'paidRevenue' => (string) ($summary['paidRevenue'] ?? '0.00'),
            ],
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
        ];
    }

    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM `orders` WHERE `id` = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        $items = $this->connection->prepare('SELECT * FROM `order_items` WHERE `order_id` = :id');
        $items->execute(['id' => $id]);
        $history = $this->connection->prepare(
            'SELECT `status`, `created_at` FROM `order_status_history` WHERE `order_id` = :id ORDER BY `created_at`, `id`'
        );
        $history->execute(['id' => $id]);
        return [
            'id' => (int) $row['id'],
            'publicId' => (string) $row['public_id'],
            'orderNumber' => (string) $row['order_number'],
            'createdAt' => (string) $row['created_at'],
            'status' => ucfirst((string) $row['status']),
            'paymentStatus' => ucfirst((string) $row['payment_status']),
            'paymentMethod' => strtoupper((string) $row['payment_method']),
            'customer' => [
                'name' => (string) $row['customer_name'],
                'phone' => (string) $row['customer_phone'],
                'email' => (string) $row['customer_email'],
            ],
            'shipping' => [
                'addressLine1' => (string) $row['shipping_address'],
                'district' => (string) $row['shipping_district'],
                'area' => (string) $row['shipping_area'],
                'postalCode' => (string) $row['shipping_postal_code'],
                'zoneName' => (string) $row['shipping_zone_name'],
                'deliveryCharge' => (string) $row['delivery_charge'],
            ],
            'subtotal' => (string) $row['subtotal'],
            'discountTotal' => (string) $row['discount_total'],
            'couponCode' => (string) $row['coupon_code_snapshot'],
            'grandTotal' => (string) $row['grand_total'],
            'currencyCode' => (string) $row['currency_code'],
            'items' => array_map(static fn (array $item): array => [
                'productName' => (string) $item['product_name'],
                'sku' => (string) $item['sku'],
                'sizeLabel' => (string) $item['size_label'],
                'colorName' => (string) $item['color_name'],
                'quantity' => (int) $item['quantity'],
                'unitPrice' => (string) $item['unit_price'],
                'lineTotal' => (string) $item['line_total'],
            ], $items->fetchAll(PDO::FETCH_ASSOC)),
            'history' => array_map(static fn (array $entry): array => [
                'status' => ucfirst((string) $entry['status']),
                'createdAt' => (string) $entry['created_at'],
            ], $history->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    public function updateStatus(int $id, string $status): array
    {
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'SELECT `status` FROM `orders` WHERE `id` = :id LIMIT 1 FOR UPDATE'
            );
            $statement->execute(['id' => $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) throw new OutOfBoundsException('Order not found.');
            $previous = (string) $row['status'];
            if (($previous === 'cancelled' && $status !== 'cancelled')
                || ($previous === 'delivered' && $status !== 'delivered')
                || ($previous === 'shipped' && !in_array($status, ['shipped', 'delivered'], true))
            ) {
                throw new \DomainException('Orders cannot be reopened or moved backwards after shipment or cancellation.');
            }
            if ($previous !== $status) {
                $update = $this->connection->prepare('UPDATE `orders` SET `status` = :status WHERE `id` = :id');
                $update->execute(['status' => $status, 'id' => $id]);
                $history = $this->connection->prepare(
                    'INSERT INTO `order_status_history` (`order_id`, `status`) VALUES (:id, :status)'
                );
                $history->execute(['id' => $id, 'status' => $status]);
                if ($status === 'cancelled' && $previous !== 'cancelled') {
                    $this->restoreStock($id);
                    (new CouponRepository($this->connection))->releaseRedemptionForOrder($id);
                    $this->connection->exec(
                        'UPDATE `orders` SET `payment_status` = \'refunded\' WHERE `id` = ' . $id
                    );
                }
            }
            $order = $this->find($id);
            $this->connection->commit();
            if ($order === null) throw new OutOfBoundsException('Order not found.');
            return $order;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function updatePaymentStatus(int $id, string $paymentStatus): array
    {
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'SELECT `status`, `payment_status`, `payment_method` '
                . 'FROM `orders` WHERE `id` = :id LIMIT 1 FOR UPDATE'
            );
            $statement->execute(['id' => $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) throw new OutOfBoundsException('Order not found.');
            if ($row['status'] === 'cancelled') {
                throw new \DomainException('Cancelled orders retain their refunded payment status.');
            }
            if ($row['payment_method'] !== 'cod') {
                throw new \DomainException('Payment status can only be updated for Cash on Delivery orders.');
            }
            if ($row['payment_status'] === 'refunded') {
                throw new \DomainException('Refunded orders cannot be marked pending or paid.');
            }
            $update = $this->connection->prepare(
                'UPDATE `orders` SET `payment_status` = :payment_status WHERE `id` = :id'
            );
            $update->execute(['payment_status' => $paymentStatus, 'id' => $id]);
            $order = $this->find($id);
            $this->connection->commit();
            if ($order === null) throw new OutOfBoundsException('Order not found.');
            return $order;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    private function restoreStock(int $orderId): void
    {
        $items = $this->connection->prepare(
            'SELECT `variant_id`, `product_id`, `quantity` FROM `order_items` WHERE `order_id` = :id'
        );
        $items->execute(['id' => $orderId]);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if ($item['variant_id'] !== null) {
                $statement = $this->connection->prepare(
                    'UPDATE `product_variants` SET `stock` = `stock` + :quantity WHERE `id` = :id'
                );
                $statement->execute(['quantity' => (int) $item['quantity'], 'id' => (int) $item['variant_id']]);
            } else if ($item['product_id'] !== null) {
                $statement = $this->connection->prepare(
                    'UPDATE `products` SET `stock` = `stock` + :quantity WHERE `id` = :id'
                );
                $statement->execute(['quantity' => (int) $item['quantity'], 'id' => (int) $item['product_id']]);
            }
        }
    }
}
