<?php
declare(strict_types=1);

namespace Kidonest\Product;

use PDO;
use RuntimeException;

final class ProductVariantRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function listForProduct(int $productId): array
    {
        $statement = $this->connection->prepare(
            'SELECT v.*, p.`regular_price` AS `product_regular_price`, '
            . 'p.`sale_price` AS `product_sale_price` '
            . 'FROM `product_variants` v INNER JOIN `products` p '
            . 'ON p.`id` = v.`product_id` WHERE v.`product_id` = :product_id '
            . 'ORDER BY v.`id`'
        );
        $statement->execute(['product_id' => $productId]);

        $variants = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $variants[] = $this->withProductPrices(
                $this->hydrate($row),
                [
                    'regularPrice' => (float) $row['product_regular_price'],
                    'salePrice' => $row['product_sale_price'] === null
                        ? null
                        : (float) $row['product_sale_price'],
                ]
            );
        }

        return $variants;
    }

    public function findForProduct(int $productId, int $variantId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM `product_variants` '
            . 'WHERE `product_id` = :product_id AND `id` = :id LIMIT 1'
        );
        $statement->execute(['product_id' => $productId, 'id' => $variantId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function create(int $productId, array $values, ?array $actor = null): array
    {
        $this->connection->beginTransaction();
        try {
            $product = $this->lockProduct($productId);
            $this->assertUniqueOptions($productId, $values);
            $publicId = bin2hex(random_bytes(16));
            $statement = $this->connection->prepare(
                'INSERT INTO `product_variants` ('
                . '`public_id`, `product_id`, `sku`, `size_label`, `color_name`, '
                . '`option_values`, `price`, `sale_price`, `stock`, '
                . '`low_stock_threshold`, `status`'
                . ') VALUES ('
                . ':public_id, :product_id, :sku, :size_label, :color_name, '
                . ':option_values, :price, :sale_price, :stock, '
                . ':low_stock_threshold, :status'
                . ')'
            );
            $statement->execute($values + [
                'public_id' => $publicId,
                'product_id' => $productId,
            ]);
            $variantId = (int) $this->connection->lastInsertId();
            $this->registerSku($values['sku'], $productId, $variantId);
            if ($values['stock'] > 0 && $actor !== null) {
                $this->recordOpeningMovement(
                    $productId,
                    $variantId,
                    $product['name'],
                    $values,
                    $actor
                );
            }
            $variant = $this->findForProduct($productId, $variantId);
            if ($variant === null) {
                throw new RuntimeException('Created product variant could not be loaded.');
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->withProductPrices($variant, $product);
    }

    public function update(int $productId, int $variantId, array $values): ?array
    {
        $this->connection->beginTransaction();
        try {
            $product = $this->lockProduct($productId);
            $existing = $this->findForProduct($productId, $variantId);
            if ($existing === null) {
                $this->connection->rollBack();
                return null;
            }
            $this->assertUniqueOptions($productId, $values, $variantId);
            $statement = $this->connection->prepare(
                'UPDATE `product_variants` SET '
                . '`sku` = :sku, `size_label` = :size_label, `color_name` = :color_name, '
                . '`option_values` = :option_values, `price` = :price, '
                . '`sale_price` = :sale_price, `status` = :status '
                . 'WHERE `product_id` = :product_id AND `id` = :id'
            );
            $statement->execute(array_replace(
                array_intersect_key($values, array_flip([
                    'sku',
                    'size_label',
                    'color_name',
                    'option_values',
                    'price',
                    'sale_price',
                    'status',
                ])),
                [
                'product_id' => $productId,
                'id' => $variantId,
                ]
            ));
            $skuStatement = $this->connection->prepare(
                'UPDATE `product_skus` SET `sku` = :sku '
                . 'WHERE `variant_id` = :variant_id'
            );
            $skuStatement->execute([
                'sku' => $values['sku'],
                'variant_id' => $variantId,
            ]);
            $variant = $this->findForProduct($productId, $variantId);
            if ($variant === null) {
                throw new RuntimeException('Updated product variant could not be loaded.');
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->withProductPrices($variant, $product);
    }

    public function delete(int $productId, int $variantId): bool
    {
        $this->connection->beginTransaction();
        try {
            $this->lockProduct($productId);
            $statement = $this->connection->prepare(
                'DELETE FROM `product_variants` '
                . 'WHERE `product_id` = :product_id AND `id` = :id'
            );
            $statement->execute(['product_id' => $productId, 'id' => $variantId]);
            $deleted = $statement->rowCount() === 1;
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $deleted;
    }

    private function lockProduct(int $productId): array
    {
        $statement = $this->connection->prepare(
            'SELECT `id`, `name`, `regular_price`, `sale_price` FROM `products` '
            . 'WHERE `id` = :id FOR UPDATE'
        );
        $statement->execute(['id' => $productId]);
        $product = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($product)) {
            throw new \OutOfBoundsException('The product was not found.');
        }

        return [
            'name' => (string) $product['name'],
            'regularPrice' => (float) $product['regular_price'],
            'salePrice' => $product['sale_price'] === null
                ? null
                : (float) $product['sale_price'],
        ];
    }

    private function registerSku(string $sku, int $productId, int $variantId): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO `product_skus` (`sku`, `product_id`, `variant_id`) '
            . 'VALUES (:sku, :product_id, :variant_id)'
        );
        $statement->execute([
            'sku' => $sku,
            'product_id' => $productId,
            'variant_id' => $variantId,
        ]);
    }

    private function recordOpeningMovement(
        int $productId,
        int $variantId,
        string $productName,
        array $values,
        array $actor
    ): void {
        $statement = $this->connection->prepare(
            'INSERT INTO `inventory_movements` ('
            . '`item_type`, `item_id`, `product_id`, `variant_id`, `product_name`, '
            . '`sku`, `size_label`, `color_name`, `movement_type`, `quantity_change`, '
            . '`before_stock`, `after_stock`, `reason`, `note`, `actor_id`, `actor_name`'
            . ') VALUES ('
            . '\'variant\', :item_id, :product_id, :variant_id, :product_name, '
            . ':sku, :size_label, :color_name, \'IN\', :quantity_change, '
            . '0, :after_stock, \'Opening balance\', '
            . '\'Initial stock entered when the variant was created.\', :actor_id, :actor_name'
            . ')'
        );
        $statement->execute([
            'item_id' => $variantId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'product_name' => $productName,
            'sku' => $values['sku'],
            'size_label' => $values['size_label'],
            'color_name' => $values['color_name'],
            'quantity_change' => $values['stock'],
            'after_stock' => $values['stock'],
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['name'],
        ]);
    }

    private function assertUniqueOptions(
        int $productId,
        array $values,
        ?int $exceptVariantId = null
    ): void {
        $statement = $this->connection->prepare(
            'SELECT `id`, `size_label`, `color_name`, `option_values` '
            . 'FROM `product_variants` WHERE `product_id` = :product_id'
        );
        $statement->execute(['product_id' => $productId]);
        $candidateOptions = json_decode($values['option_values'], true, 16, JSON_THROW_ON_ERROR);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($exceptVariantId !== null && (int) $row['id'] === $exceptVariantId) {
                continue;
            }
            $existingOptions = json_decode((string) $row['option_values'], true, 16);
            if (strcasecmp((string) $row['size_label'], $values['size_label']) === 0
                && strcasecmp((string) $row['color_name'], $values['color_name']) === 0
                && $this->normalizeOptions($existingOptions) === $this->normalizeOptions($candidateOptions)
            ) {
                throw new \DomainException('A variant with the same option combination already exists.');
            }
        }
    }

    private function normalizeOptions(mixed $options): array
    {
        if (!is_array($options)) {
            return [];
        }
        $normalized = [];
        foreach ($options as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[strtolower($key)] = strtolower($value);
            }
        }
        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    private function hydrate(array $row): array
    {
        $options = json_decode((string) $row['option_values'], true, 16);

        return [
            'id' => (int) $row['id'],
            'publicId' => (string) $row['public_id'],
            'sku' => (string) $row['sku'],
            'sizeLabel' => (string) $row['size_label'],
            'colorName' => (string) $row['color_name'],
            'optionValues' => is_array($options) ? $options : [],
            'price' => $row['price'] === null ? null : (float) $row['price'],
            'salePrice' => $row['sale_price'] === null
                ? null
                : (float) $row['sale_price'],
            'stock' => (int) $row['stock'],
            'lowStockThreshold' => (int) $row['low_stock_threshold'],
            'status' => (string) $row['status'],
            'inStock' => $row['status'] === 'active' && (int) $row['stock'] > 0,
        ];
    }

    private function withProductPrices(array $variant, array $product): array
    {
        $variant['price'] ??= $product['regularPrice'];
        $variant['salePrice'] ??= $product['salePrice'];

        return $variant;
    }
}
