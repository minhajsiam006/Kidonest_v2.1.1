<?php
declare(strict_types=1);

namespace Kidonest\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class DashboardRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function summary(int $days): array
    {
        $now = new DateTimeImmutable('today', new DateTimeZone('Asia/Dhaka'));
        $since = $now->modify('-' . ($days - 1) . ' days')->format('Y-m-d 00:00:00');
        $sales = $this->connection->prepare(
            'SELECT COALESCE(SUM(`grand_total`), 0) FROM `orders` '
            . 'WHERE `status` <> \'cancelled\' AND `created_at` >= :since'
        );
        $sales->execute(['since' => $since]);
        $orders = $this->connection->prepare(
            'SELECT COUNT(*) FROM `orders` WHERE `created_at` >= :since'
        );
        $orders->execute(['since' => $since]);

        $productCount = (int) $this->connection->query('SELECT COUNT(*) FROM `products`')->fetchColumn();
        $categoryCount = (int) $this->connection->query('SELECT COUNT(*) FROM `categories`')->fetchColumn();
        $customerCount = (int) $this->connection->query('SELECT COUNT(*) FROM `customers`')->fetchColumn();

        $daily = $this->connection->prepare(
            'SELECT DATE(`created_at`) AS `day`, '
            . 'COALESCE(SUM(CASE WHEN `status` <> \'cancelled\' THEN `grand_total` ELSE 0 END), 0) AS `revenue` '
            . 'FROM `orders` WHERE `created_at` >= :since GROUP BY DATE(`created_at`) ORDER BY `day`'
        );
        $daily->execute(['since' => $since]);
        $dailyRows = [];
        foreach ($daily->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $dailyRows[(string) $row['day']] = (string) $row['revenue'];
        }
        $chart = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $day = $now->modify('-' . ($days - $offset - 1) . ' days');
            $key = $day->format('Y-m-d');
            $chart[] = [
                'date' => $key,
                'label' => $day->format($days > 7 ? 'M j' : 'D'),
                'revenue' => $dailyRows[$key] ?? '0.00',
            ];
        }

        $recent = $this->connection->query(
            'SELECT o.`id`, o.`order_number`, o.`customer_name`, o.`created_at`, '
            . 'o.`grand_total`, o.`status`, '
            . '(SELECT oi.`product_name` FROM `order_items` oi '
            . 'WHERE oi.`order_id` = o.`id` ORDER BY oi.`id` LIMIT 1) AS `first_product`, '
            . '(SELECT COUNT(*) FROM `order_items` oi WHERE oi.`order_id` = o.`id`) AS `item_count` '
            . 'FROM `orders` o ORDER BY o.`created_at` DESC, o.`id` DESC LIMIT 5'
        )->fetchAll(PDO::FETCH_ASSOC);
        $topProducts = $this->connection->query(
            'SELECT oi.`product_name`, SUM(oi.`quantity`) AS `units_sold`, '
            . 'SUM(oi.`line_total`) AS `revenue` FROM `order_items` oi '
            . 'INNER JOIN `orders` o ON o.`id` = oi.`order_id` '
            . 'WHERE o.`status` <> \'cancelled\' '
            . 'GROUP BY oi.`product_name` ORDER BY `units_sold` DESC, `revenue` DESC LIMIT 4'
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'summary' => [
                'sales' => (string) $sales->fetchColumn(),
                'orders' => (int) $orders->fetchColumn(),
                'products' => $productCount,
                'categories' => $categoryCount,
                'customers' => $customerCount,
            ],
            'sales' => $chart,
            'recentOrders' => array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'orderNumber' => (string) $row['order_number'],
                    'customerName' => (string) $row['customer_name'],
                    'createdAt' => (string) $row['created_at'],
                    'grandTotal' => (string) $row['grand_total'],
                    'status' => (string) $row['status'],
                    'firstProduct' => (string) ($row['first_product'] ?? ''),
                    'itemCount' => (int) $row['item_count'],
                ],
                $recent
            ),
            'topProducts' => array_map(
                static fn (array $row): array => [
                    'name' => (string) $row['product_name'],
                    'unitsSold' => (int) $row['units_sold'],
                    'revenue' => (string) $row['revenue'],
                ],
                $topProducts
            ),
            'periodDays' => $days,
        ];
    }
}
