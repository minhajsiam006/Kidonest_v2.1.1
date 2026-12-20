<?php
declare(strict_types=1);

namespace Kidonest\Product;

use PDO;
use PDOException;
use RuntimeException;

final class InventoryRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function list(array $filters): array
    {
        $parameters = [];
        $where = ['1 = 1'];
        if ($filters['search'] !== '') {
            $where[] = '(inventory.`productName` LIKE :search_name '
                . 'OR inventory.`sku` LIKE :search_sku)';
            $parameters['search_name'] = '%' . $filters['search'] . '%';
            $parameters['search_sku'] = '%' . $filters['search'] . '%';
        }
        if ($filters['category'] !== '') {
            $where[] = 'inventory.`categorySlug` = :category';
            $parameters['category'] = $filters['category'];
        }
        if ($filters['status'] === 'in-stock') {
            $where[] = 'inventory.`stock` > inventory.`lowStockThreshold`';
        } elseif ($filters['status'] === 'low-stock') {
            $where[] = 'inventory.`stock` BETWEEN 1 AND inventory.`lowStockThreshold`';
        } elseif ($filters['status'] === 'out-of-stock') {
            $where[] = 'inventory.`stock` = 0';
        }

        $from = '(' . $this->itemsSql() . ') inventory';
        $whereSql = implode(' AND ', $where);
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM ' . $from . ' WHERE ' . $whereSql
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $sorts = [
            'name-asc' => 'inventory.`productName` ASC, inventory.`itemId` ASC',
            'name-desc' => 'inventory.`productName` DESC, inventory.`itemId` DESC',
            'stock-asc' => 'inventory.`stock` ASC, inventory.`itemId` ASC',
            'stock-desc' => 'inventory.`stock` DESC, inventory.`itemId` DESC',
            'value-asc' => '(inventory.`stock` * inventory.`price`) ASC, inventory.`itemId` ASC',
            'value-desc' => '(inventory.`stock` * inventory.`price`) DESC, inventory.`itemId` DESC',
        ];
        $statement = $this->connection->prepare(
            'SELECT inventory.* FROM ' . $from . ' WHERE ' . $whereSql
            . ' ORDER BY ' . $sorts[$filters['sort']]
            . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(
            ':offset',
            ($filters['page'] - 1) * $filters['limit'],
            PDO::PARAM_INT
        );
        $statement->execute();
        $items = array_map(
            static fn (array $row): array => self::hydrateItem($row),
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );

        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `items`, COALESCE(SUM(`stock`), 0) AS `total_stock`, '
            . 'SUM(CASE WHEN `stock` > 0 AND `stock` <= `lowStockThreshold` '
            . 'THEN 1 ELSE 0 END) AS `low_stock`, '
            . 'SUM(CASE WHEN `stock` = 0 THEN 1 ELSE 0 END) AS `out_of_stock`, '
            . 'COALESCE(SUM(`stock` * `price`), 0) AS `inventory_value` '
            . 'FROM ' . $from
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'items' => $items,
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
            'summary' => [
                'items' => (int) ($summary['items'] ?? 0),
                'totalStock' => (int) ($summary['total_stock'] ?? 0),
                'lowStock' => (int) ($summary['low_stock'] ?? 0),
                'outOfStock' => (int) ($summary['out_of_stock'] ?? 0),
                'inventoryValue' => (float) ($summary['inventory_value'] ?? 0),
            ],
        ];
    }

    public function findItem(string $itemType, int $itemId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT inventory.* FROM (' . $this->itemsSql() . ') inventory '
            . 'WHERE inventory.`itemType` = :item_type AND inventory.`itemId` = :item_id '
            . 'LIMIT 1'
        );
        $statement->execute(['item_type' => $itemType, 'item_id' => $itemId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrateItem($row) : null;
    }

    public function movements(
        ?string $itemType,
        ?int $itemId,
        int $page,
        int $limit
    ): array {
        $where = ['1 = 1'];
        $parameters = [];
        if ($itemType !== null) {
            $where[] = '`item_type` = :item_type';
            $parameters['item_type'] = $itemType;
        }
        if ($itemId !== null) {
            $where[] = '`item_id` = :item_id';
            $parameters['item_id'] = $itemId;
        }
        $whereSql = implode(' AND ', $where);
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM `inventory_movements` WHERE ' . $whereSql
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $statement = $this->connection->prepare(
            'SELECT * FROM `inventory_movements` WHERE ' . $whereSql
            . ' ORDER BY `created_at` DESC, `id` DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $statement->execute();

        return [
            'movements' => array_map(
                static fn (array $row): array => self::hydrateMovement($row),
                $statement->fetchAll(PDO::FETCH_ASSOC)
            ),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function adjust(array $input, int $actorId, string $actorName): array
    {
        $this->connection->beginTransaction();
        try {
            $previous = $this->findByIdempotencyKey($input['idempotencyKey']);
            if ($previous !== null) {
                if (!$this->matchesRequest($previous, $input)) {
                    throw new \DomainException(
                        'This Idempotency-Key has already been used for a different stock adjustment.'
                    );
                }
                $this->connection->commit();
                return [
                    'movement' => $previous,
                    'stock' => $previous['afterStock'],
                    'replayed' => true,
                ];
            }

            $item = $this->lockItem($input['itemType'], $input['itemId']);
            if ($item === null) {
                throw new \OutOfBoundsException('The inventory item was not found.');
            }
            $before = $item['stock'];
            $after = match ($input['type']) {
                'IN' => $this->safeAdd($before, $input['quantity']),
                'OUT' => $before - $input['quantity'],
                'ADJUSTMENT' => $input['quantity'],
            };
            if ($after < 0) {
                throw new \DomainException('The adjustment would make stock negative.');
            }
            if ($after === $before
                && ($input['lowStockThreshold'] === null
                    || $input['lowStockThreshold'] === $item['lowStockThreshold'])
            ) {
                throw new \DomainException('The adjustment does not change stock or its threshold.');
            }

            $this->saveStock(
                $input['itemType'],
                $input['itemId'],
                $after,
                $input['lowStockThreshold']
            );
            $movement = null;
            if ($after !== $before) {
                $movement = $this->insertMovement(
                    $item,
                    $input,
                    $before,
                    $after,
                    $actorId,
                    $actorName
                );
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            if ($exception instanceof PDOException
                && ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23000'
            ) {
                $previous = $this->findByIdempotencyKey($input['idempotencyKey']);
                if ($previous !== null) {
                    if (!$this->matchesRequest($previous, $input)) {
                        throw new \DomainException(
                            'This Idempotency-Key has already been used for a different stock adjustment.'
                        );
                    }
                    return [
                        'movement' => $previous,
                        'stock' => $previous['afterStock'],
                        'replayed' => true,
                    ];
                }
            }
            throw $exception;
        }

        return ['movement' => $movement, 'stock' => $after, 'replayed' => false];
    }

    private function itemsSql(): string
    {
        return '(SELECT \'product\' AS `itemType`, p.`id` AS `itemId`, '
            . 'p.`name` AS `productName`, p.`sku`, p.`category_slug` AS `categorySlug`, '
            . 'c.`name` AS `categoryName`, p.`stock`, p.`low_stock_threshold` AS `lowStockThreshold`, '
            . 'p.`regular_price` AS `regularPrice`, p.`sale_price` AS `salePrice`, '
            . 'COALESCE(p.`sale_price`, p.`regular_price`) AS `price`, '
            . '\'\' AS `sizeLabel`, \'\' AS `colorName`, '
            . 'p.`status` AS `productStatus`, \'active\' AS `itemStatus` '
            . 'FROM `products` p INNER JOIN `categories` c ON c.`slug` = p.`category_slug` '
            . 'WHERE NOT EXISTS (SELECT 1 FROM `product_variants` v '
            . 'WHERE v.`product_id` = p.`id`) '
            . 'UNION ALL '
            . 'SELECT \'variant\' AS `itemType`, v.`id` AS `itemId`, '
            . 'p.`name` AS `productName`, v.`sku`, p.`category_slug` AS `categorySlug`, '
            . 'c.`name` AS `categoryName`, v.`stock`, '
            . 'v.`low_stock_threshold` AS `lowStockThreshold`, '
            . 'COALESCE(v.`price`, p.`regular_price`) AS `regularPrice`, '
            . 'COALESCE(v.`sale_price`, p.`sale_price`) AS `salePrice`, '
            . 'COALESCE(v.`sale_price`, p.`sale_price`, v.`price`, p.`regular_price`) AS `price`, '
            . 'v.`size_label` AS `sizeLabel`, v.`color_name` AS `colorName`, '
            . 'p.`status` AS `productStatus`, v.`status` AS `itemStatus` '
            . 'FROM `product_variants` v INNER JOIN `products` p ON p.`id` = v.`product_id` '
            . 'INNER JOIN `categories` c ON c.`slug` = p.`category_slug`)';
    }

    private function lockItem(string $itemType, int $itemId): ?array
    {
        if ($itemType === 'product') {
            $sql = 'SELECT p.`id`, p.`name`, p.`sku`, p.`stock`, '
                . 'p.`low_stock_threshold`, \'\' AS `size_label`, \'\' AS `color_name` '
                . 'FROM `products` p WHERE p.`id` = :id '
                . 'AND NOT EXISTS (SELECT 1 FROM `product_variants` v '
                . 'WHERE v.`product_id` = p.`id`) FOR UPDATE';
        } else {
            $sql = 'SELECT v.`id`, v.`product_id`, v.`sku`, v.`stock`, '
                . 'v.`low_stock_threshold`, v.`size_label`, v.`color_name`, '
                . 'p.`name` AS `product_name` FROM `product_variants` v '
                . 'INNER JOIN `products` p ON p.`id` = v.`product_id` '
                . 'WHERE v.`id` = :id FOR UPDATE';
        }
        $statement = $this->connection->prepare($sql);
        $statement->execute(['id' => $itemId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'productId' => (int) ($row['product_id'] ?? $row['id']),
            'productName' => (string) ($row['product_name'] ?? $row['name']),
            'itemId' => $itemId,
            'sku' => (string) $row['sku'],
            'stock' => (int) $row['stock'],
            'lowStockThreshold' => (int) $row['low_stock_threshold'],
            'sizeLabel' => (string) $row['size_label'],
            'colorName' => (string) $row['color_name'],
        ];
    }

    private function saveStock(
        string $itemType,
        int $itemId,
        int $stock,
        ?int $threshold
    ): void {
        $table = $itemType === 'product' ? 'products' : 'product_variants';
        $thresholdSql = $threshold === null ? '' : ', `low_stock_threshold` = :threshold';
        $statement = $this->connection->prepare(
            'UPDATE `' . $table . '` SET `stock` = :stock' . $thresholdSql . ' WHERE `id` = :id'
        );
        $parameters = ['stock' => $stock, 'id' => $itemId];
        if ($threshold !== null) {
            $parameters['threshold'] = $threshold;
        }
        $statement->execute($parameters);
        if ($statement->rowCount() === 0) {
            $current = $this->lockItem($itemType, $itemId);
            if ($current === null) {
                throw new \OutOfBoundsException('The inventory item was not found.');
            }
        }
    }

    private function insertMovement(
        array $item,
        array $input,
        int $before,
        int $after,
        int $actorId,
        string $actorName
    ): array {
        $statement = $this->connection->prepare(
            'INSERT INTO `inventory_movements` ('
            . '`item_type`, `item_id`, `product_id`, `variant_id`, `product_name`, '
            . '`sku`, `size_label`, `color_name`, `movement_type`, `quantity_change`, '
            . '`before_stock`, `after_stock`, `reason`, `reference`, `note`, '
            . '`actor_id`, `actor_name`, `idempotency_key`'
            . ') VALUES ('
            . ':item_type, :item_id, :product_id, :variant_id, :product_name, '
            . ':sku, :size_label, :color_name, :movement_type, :quantity_change, '
            . ':before_stock, :after_stock, :reason, :reference, :note, '
            . ':actor_id, :actor_name, :idempotency_key'
            . ')'
        );
        $variantId = $input['itemType'] === 'variant' ? $input['itemId'] : null;
        $statement->execute([
            'item_type' => $input['itemType'],
            'item_id' => $input['itemId'],
            'product_id' => $item['productId'],
            'variant_id' => $variantId,
            'product_name' => $item['productName'],
            'sku' => $item['sku'],
            'size_label' => $item['sizeLabel'],
            'color_name' => $item['colorName'],
            'movement_type' => $input['type'],
            'quantity_change' => $after - $before,
            'before_stock' => $before,
            'after_stock' => $after,
            'reason' => $input['reason'],
            'reference' => $input['reference'],
            'note' => $input['note'],
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'idempotency_key' => $input['idempotencyKey'],
        ]);
        $movement = $this->findMovement((int) $this->connection->lastInsertId());
        if ($movement === null) {
            throw new RuntimeException('Inventory movement could not be loaded.');
        }

        return $movement;
    }

    private function findByIdempotencyKey(string $key): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM `inventory_movements` WHERE `idempotency_key` = :key LIMIT 1'
        );
        $statement->execute(['key' => $key]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrateMovement($row) : null;
    }

    private function matchesRequest(array $movement, array $input): bool
    {
        $changeMatches = match ($input['type']) {
            'IN' => $movement['quantityChange'] === $input['quantity'],
            'OUT' => $movement['quantityChange'] === -$input['quantity'],
            'ADJUSTMENT' => $movement['afterStock'] === $input['quantity'],
        };

        return $movement['itemType'] === $input['itemType']
            && $movement['itemId'] === $input['itemId']
            && $movement['type'] === $input['type']
            && $movement['reason'] === $input['reason']
            && $movement['reference'] === $input['reference']
            && $movement['note'] === $input['note']
            && $changeMatches;
    }

    private function findMovement(int $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM `inventory_movements` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrateMovement($row) : null;
    }

    private function safeAdd(int $stock, int $quantity): int
    {
        if ($quantity > 2147483647 - $stock) {
            throw new \DomainException('The resulting stock exceeds the supported limit.');
        }

        return $stock + $quantity;
    }

    private static function hydrateItem(array $row): array
    {
        $stock = (int) $row['stock'];
        $threshold = (int) $row['lowStockThreshold'];
        return [
            'itemType' => (string) $row['itemType'],
            'itemId' => (int) $row['itemId'],
            'productName' => (string) $row['productName'],
            'sku' => (string) $row['sku'],
            'categorySlug' => (string) $row['categorySlug'],
            'categoryName' => (string) $row['categoryName'],
            'stock' => $stock,
            'lowStockThreshold' => $threshold,
            'regularPrice' => (float) $row['regularPrice'],
            'salePrice' => $row['salePrice'] === null ? null : (float) $row['salePrice'],
            'price' => (float) $row['price'],
            'sizeLabel' => (string) $row['sizeLabel'],
            'colorName' => (string) $row['colorName'],
            'productStatus' => (string) $row['productStatus'],
            'itemStatus' => (string) $row['itemStatus'],
            'stockStatus' => $stock === 0
                ? 'out-of-stock'
                : ($stock <= $threshold ? 'low-stock' : 'in-stock'),
        ];
    }

    private static function hydrateMovement(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'itemType' => (string) $row['item_type'],
            'itemId' => (int) $row['item_id'],
            'productName' => (string) $row['product_name'],
            'sku' => (string) $row['sku'],
            'sizeLabel' => (string) $row['size_label'],
            'colorName' => (string) $row['color_name'],
            'type' => (string) $row['movement_type'],
            'quantityChange' => (int) $row['quantity_change'],
            'beforeStock' => (int) $row['before_stock'],
            'afterStock' => (int) $row['after_stock'],
            'reason' => (string) $row['reason'],
            'reference' => (string) $row['reference'],
            'note' => (string) $row['note'],
            'actorId' => (int) $row['actor_id'],
            'actorName' => (string) $row['actor_name'],
            'createdAt' => (string) $row['created_at'],
        ];
    }
}
