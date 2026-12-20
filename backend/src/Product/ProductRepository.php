<?php
declare(strict_types=1);

namespace Kidonest\Product;

use PDO;
use InvalidArgumentException;
use RuntimeException;

final class ProductRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function listAdmin(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        if ($filters['search'] !== '') {
            $where[] = '(p.`name` LIKE :search_name OR p.`sku` LIKE :search_sku)';
            $parameters['search_name'] = '%' . $filters['search'] . '%';
            $parameters['search_sku'] = '%' . $filters['search'] . '%';
        }
        if ($filters['category'] !== '') {
            $where[] = 'p.`category_slug` = :category';
            $parameters['category'] = $filters['category'];
        }
        if ($filters['status'] !== '') {
            $where[] = 'p.`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        if ($filters['stock'] === 'in-stock') {
            $where[] = $this->stockExpression() . ' > p.`low_stock_threshold`';
        } elseif ($filters['stock'] === 'low-stock') {
            $where[] = $this->stockExpression()
                . ' BETWEEN 1 AND p.`low_stock_threshold`';
        } elseif ($filters['stock'] === 'out-of-stock') {
            $where[] = $this->stockExpression() . ' = 0';
        }

        $result = $this->paginate(implode(' AND ', $where), $parameters, $filters);
        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'SUM(CASE WHEN `status` = \'published\' THEN 1 ELSE 0 END) AS `published`, '
            . 'SUM(CASE WHEN `status` = \'draft\' THEN 1 ELSE 0 END) AS `draft`, '
            . 'SUM(CASE WHEN '
            . '(CASE WHEN EXISTS (SELECT 1 FROM `product_variants` pv '
            . 'WHERE pv.`product_id` = p.`id`) '
            . 'THEN (SELECT COALESCE(SUM(pv2.`stock`), 0) FROM `product_variants` pv2 '
            . 'WHERE pv2.`product_id` = p.`id` AND pv2.`status` = \'active\') '
            . 'ELSE p.`stock` END) BETWEEN 1 AND p.`low_stock_threshold` '
            . 'THEN 1 ELSE 0 END) AS `low_stock` '
            . 'FROM `products` p'
        )->fetch(PDO::FETCH_ASSOC);
        $result['summary'] = [
            'total' => (int) ($summary['total'] ?? 0),
            'published' => (int) ($summary['published'] ?? 0),
            'draft' => (int) ($summary['draft'] ?? 0),
            'lowStock' => (int) ($summary['low_stock'] ?? 0),
        ];

        return $result;
    }

    public function listPublished(array $filters): array
    {
        $where = [
            'p.`status` = :status',
            'EXISTS ('
                . 'SELECT 1 FROM `categories` visible_category '
                . 'LEFT JOIN `categories` visible_parent '
                . 'ON visible_parent.`id` = visible_category.`parent_id` '
                . 'WHERE visible_category.`slug` = p.`category_slug` '
                . 'AND visible_category.`status` = \'active\' '
                . 'AND (visible_category.`parent_id` IS NULL '
                . 'OR visible_parent.`status` = \'active\')'
                . ')',
        ];
        $parameters = ['status' => 'published'];
        if ($filters['category'] !== '') {
            $where[] = 'p.`category_slug` = :category';
            $parameters['category'] = $filters['category'];
        }
        if ($filters['search'] !== '') {
            $where[] = '(p.`name` LIKE :search_name OR p.`short_description` LIKE :search_description)';
            $parameters['search_name'] = '%' . $filters['search'] . '%';
            $parameters['search_description'] = '%' . $filters['search'] . '%';
        }

        return $this->paginate(implode(' AND ', $where), $parameters, $filters, true);
    }

    public function findAdmin(int $id): ?array
    {
        $product = $this->findProduct('p.`id` = :value', ['value' => $id]);
        return $product;
    }

    public function findPublishedBySlug(string $slug): ?array
    {
        $product = $this->findProduct(
            'p.`slug` = :value AND p.`status` = :status '
                . 'AND EXISTS ('
                . 'SELECT 1 FROM `categories` visible_category '
                . 'LEFT JOIN `categories` visible_parent '
                . 'ON visible_parent.`id` = visible_category.`parent_id` '
                . 'WHERE visible_category.`slug` = p.`category_slug` '
                . 'AND visible_category.`status` = \'active\' '
                . 'AND (visible_category.`parent_id` IS NULL '
                . 'OR visible_parent.`status` = \'active\')'
                . ')',
            ['value' => $slug, 'status' => 'published']
        );
        if ($product !== null) {
            foreach ($product['images'] as &$image) {
                $image['url'] = '/api/v1/store/media/' . $image['publicId'];
            }
            unset($image);
        }

        return $product;
    }

    public function findAdminImage(int $productId, string $publicId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT i.`public_id`, i.`storage_name`, i.`mime_type`, i.`alt_text` '
            . 'FROM `product_images` i '
            . 'INNER JOIN `products` p ON p.`id` = i.`product_id` '
            . 'WHERE i.`product_id` = :product_id AND i.`public_id` = :public_id LIMIT 1'
        );
        $statement->execute([
            'product_id' => $productId,
            'public_id' => $publicId,
        ]);
        $image = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($image) ? $image : null;
    }

    public function findPublishedImage(string $publicId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT i.`public_id`, i.`storage_name`, i.`mime_type`, i.`alt_text` '
            . 'FROM `product_images` i '
            . 'INNER JOIN `products` p ON p.`id` = i.`product_id` '
            . 'WHERE i.`public_id` = :public_id AND p.`status` = :status '
            . 'AND EXISTS ('
            . 'SELECT 1 FROM `categories` visible_category '
            . 'LEFT JOIN `categories` visible_parent '
            . 'ON visible_parent.`id` = visible_category.`parent_id` '
            . 'WHERE visible_category.`slug` = p.`category_slug` '
            . 'AND visible_category.`status` = \'active\' '
            . 'AND (visible_category.`parent_id` IS NULL '
            . 'OR visible_parent.`status` = \'active\')'
            . ') LIMIT 1'
        );
        $statement->execute([
            'public_id' => $publicId,
            'status' => 'published',
        ]);
        $image = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($image) ? $image : null;
    }

    public function create(array $values, array $images, ?array $actor = null): array
    {
        $slug = $this->uniqueSlug($values['name']);
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'INSERT INTO `products` ('
                . '`name`, `slug`, `sku`, `category_slug`, `regular_price`, `sale_price`, '
                . '`stock`, `status`, `featured`, `short_description`, `description`'
                . ') VALUES ('
                . ':name, :slug, :sku, :category_slug, :regular_price, :sale_price, '
                . ':stock, :status, :featured, :short_description, :description'
                . ')'
            );
            $statement->execute($values + ['slug' => $slug]);
            $id = (int) $this->connection->lastInsertId();
            $this->registerProductSku($values['sku'], $id);
            if ($values['stock'] > 0 && $actor !== null) {
                $this->recordProductMovement(
                    $id,
                    $values['name'],
                    $values['sku'],
                    'IN',
                    $values['stock'],
                    0,
                    $values['stock'],
                    'Opening balance',
                    'Initial stock entered when the product was created.',
                    $actor
                );
            }
            $this->insertImages($id, $images);
            $product = $this->findAdmin($id);
            if ($product === null) {
                throw new RuntimeException('Created product could not be loaded.');
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $product;
    }

    public function update(
        int $id,
        array $values,
        array $images,
        bool $replaceImages,
        ?array $actor = null
    ): array
    {
        $oldStorageNames = [];
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare(
                'SELECT `id`, `name`, `sku`, `stock` FROM `products` '
                . 'WHERE `id` = :id FOR UPDATE'
            );
            $lock->execute(['id' => $id]);
            $lockedProduct = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($lockedProduct)) {
                throw new RuntimeException('The product was not found.');
            }
            $hasVariantsStatement = $this->connection->prepare(
                'SELECT 1 FROM `product_variants` WHERE `product_id` = :id LIMIT 1'
            );
            $hasVariantsStatement->execute(['id' => $id]);
            $hasVariants = $hasVariantsStatement->fetchColumn() !== false;
            $this->assertVariantPrices(
                $id,
                (float) $values['regular_price'],
                $values['sale_price'] === null ? null : (float) $values['sale_price']
            );
            $stockBefore = (int) $lockedProduct['stock'];
            $stockAfter = $hasVariants ? $stockBefore : $values['stock'];
            if ($replaceImages) {
                $oldStatement = $this->connection->prepare(
                    'SELECT `storage_name` FROM `product_images` WHERE `product_id` = :id'
                );
                $oldStatement->execute(['id' => $id]);
                $oldStorageNames = $oldStatement->fetchAll(PDO::FETCH_COLUMN);
                $deleteImages = $this->connection->prepare(
                    'DELETE FROM `product_images` WHERE `product_id` = :id'
                );
                $deleteImages->execute(['id' => $id]);
            }

            $slug = $this->uniqueSlug($values['name'], $id);
            $statement = $this->connection->prepare(
                'UPDATE `products` SET '
                . '`name` = :name, `slug` = :slug, `sku` = :sku, '
                . '`category_slug` = :category_slug, `regular_price` = :regular_price, '
                . '`sale_price` = :sale_price, `stock` = :stock, `status` = :status, '
                . '`featured` = :featured, `short_description` = :short_description, '
                . '`description` = :description WHERE `id` = :id'
            );
            $statement->execute(array_replace(
                $values,
                ['stock' => $stockAfter, 'slug' => $slug, 'id' => $id]
            ));
            $skuStatement = $this->connection->prepare(
                'UPDATE `product_skus` SET `sku` = :sku '
                . 'WHERE `product_id` = :id AND `variant_id` IS NULL'
            );
            $skuStatement->execute(['sku' => $values['sku'], 'id' => $id]);
            if (!$hasVariants && $stockBefore !== $stockAfter && $actor !== null) {
                $this->recordProductMovement(
                    $id,
                    $values['name'],
                    $values['sku'],
                    'ADJUSTMENT',
                    $stockAfter - $stockBefore,
                    $stockBefore,
                    $stockAfter,
                    'Product stock updated',
                    'Stock was changed from the product management form.',
                    $actor
                );
            }
            $this->insertImages($id, $images);
            $product = $this->findAdmin($id);
            if ($product === null) {
                throw new RuntimeException('Updated product could not be loaded.');
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return ['product' => $product, 'oldStorageNames' => $oldStorageNames];
    }

    public function delete(int $id): ?array
    {
        $product = $this->findAdmin($id);
        if ($product === null) {
            return null;
        }

        $imagesStatement = $this->connection->prepare(
            'SELECT `storage_name` FROM `product_images` WHERE `product_id` = :id'
        );
        $imagesStatement->execute(['id' => $id]);
        $storageNames = $imagesStatement->fetchAll(PDO::FETCH_COLUMN);

        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'DELETE FROM `products` WHERE `id` = :id'
            );
            $statement->execute(['id' => $id]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return ['storageNames' => $storageNames];
    }

    private function paginate(
        string $where,
        array $parameters,
        array $filters,
        bool $storefront = false
    ): array {
        $sorts = [
            'created-desc' => 'p.`created_at` DESC, p.`id` DESC',
            'name-asc' => 'p.`name` ASC, p.`id` ASC',
            'name-desc' => 'p.`name` DESC, p.`id` DESC',
            'price-asc' => 'COALESCE(p.`sale_price`, p.`regular_price`) ASC, p.`id` DESC',
            'price-desc' => 'COALESCE(p.`sale_price`, p.`regular_price`) DESC, p.`id` DESC',
            'stock-asc' => $this->stockExpression() . ' ASC, p.`id` DESC',
            'stock-desc' => $this->stockExpression() . ' DESC, p.`id` DESC',
        ];
        $sort = $storefront ? 'created-desc' : $filters['sort'];
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM `products` p WHERE ' . $where
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $statement = $this->connection->prepare(
            'SELECT p.`id`, p.`name`, p.`slug`, p.`sku`, p.`category_slug`, '
            . 'c.`name` AS `category_name`, '
            . 'p.`regular_price`, p.`sale_price`, p.`stock`, '
            . 'p.`low_stock_threshold`, p.`status`, p.`featured`, '
            . 'p.`short_description`, p.`description`, p.`created_at`, p.`updated_at` '
            . 'FROM `products` p INNER JOIN `categories` c '
            . 'ON c.`slug` = p.`category_slug` WHERE ' . $where
            . ' ORDER BY ' . $sorts[$sort]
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

        $products = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $product = $this->hydrate($row, $storefront);
            $products[] = $storefront ? $this->toStorefront($product) : $product;
        }

        return [
            'products' => $products,
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
        ];
    }

    private function findProduct(string $where, array $parameters): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT p.`id`, p.`name`, p.`slug`, p.`sku`, p.`category_slug`, '
            . 'c.`name` AS `category_name`, '
            . 'p.`regular_price`, p.`sale_price`, p.`stock`, '
            . 'p.`low_stock_threshold`, p.`status`, p.`featured`, '
            . 'p.`short_description`, p.`description`, p.`created_at`, p.`updated_at` '
            . 'FROM `products` p INNER JOIN `categories` c '
            . 'ON c.`slug` = p.`category_slug` WHERE ' . $where . ' LIMIT 1'
        );
        $statement->execute($parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    private function hydrate(array $row, bool $storefront = false): array
    {
        $imagesStatement = $this->connection->prepare(
            'SELECT `public_id`, `mime_type`, `alt_text`, `sort_order` '
            . 'FROM `product_images` WHERE `product_id` = :id ORDER BY `sort_order`, `id`'
        );
        $imagesStatement->execute(['id' => (int) $row['id']]);
        $images = [];
        foreach ($imagesStatement->fetchAll(PDO::FETCH_ASSOC) as $index => $image) {
            $images[] = [
                'publicId' => (string) $image['public_id'],
                'url' => $storefront
                    ? '/api/v1/store/media/' . $image['public_id']
                    : '/api/v1/admin/products/' . (int) $row['id']
                        . '/images/' . $image['public_id'],
                'altText' => (string) $image['alt_text'],
                'isPrimary' => $index === 0,
            ];
        }

        $variantStatement = $this->connection->prepare(
            'SELECT * FROM `product_variants` WHERE `product_id` = :id ORDER BY `id`'
        );
        $variantStatement->execute(['id' => (int) $row['id']]);
        $variants = [];
        foreach ($variantStatement->fetchAll(PDO::FETCH_ASSOC) as $variantRow) {
            $options = json_decode((string) $variantRow['option_values'], true);
            $variantPrice = $variantRow['price'] === null
                ? (float) $row['regular_price']
                : (float) $variantRow['price'];
            $variantSalePrice = $variantRow['sale_price'] === null
                ? ($row['sale_price'] === null ? null : (float) $row['sale_price'])
                : (float) $variantRow['sale_price'];
            $variants[] = [
                'id' => (int) $variantRow['id'],
                'publicId' => (string) $variantRow['public_id'],
                'sku' => (string) $variantRow['sku'],
                'sizeLabel' => (string) $variantRow['size_label'],
                'colorName' => (string) $variantRow['color_name'],
                'optionValues' => is_array($options) ? $options : [],
                'price' => $variantPrice,
                'priceOverride' => $variantRow['price'] === null
                    ? null
                    : (float) $variantRow['price'],
                'salePrice' => $variantSalePrice,
                'salePriceOverride' => $variantRow['sale_price'] === null
                    ? null
                    : (float) $variantRow['sale_price'],
                'stock' => (int) $variantRow['stock'],
                'lowStockThreshold' => (int) $variantRow['low_stock_threshold'],
                'status' => (string) $variantRow['status'],
                'inStock' => $variantRow['status'] === 'active'
                    && (int) $variantRow['stock'] > 0,
            ];
        }
        $baseStock = (int) $row['stock'];
        $availableStock = $variants === []
            ? $baseStock
            : array_sum(array_map(
                static fn (array $variant): int => $variant['status'] === 'active'
                    ? $variant['stock']
                    : 0,
                $variants
            ));

        $product = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'sku' => (string) $row['sku'],
            'categorySlug' => (string) $row['category_slug'],
            'category' => (string) $row['category_name'],
            'regularPrice' => (float) $row['regular_price'],
            'salePrice' => $row['sale_price'] === null ? null : (float) $row['sale_price'],
            'stock' => $availableStock,
            'lowStockThreshold' => (int) $row['low_stock_threshold'],
            'status' => (string) $row['status'],
            'featured' => (bool) $row['featured'],
            'shortDescription' => (string) $row['short_description'],
            'description' => (string) $row['description'],
            'created' => (string) $row['created_at'],
            'updated' => (string) $row['updated_at'],
            'images' => $images,
            'variants' => $variants,
        ];
        if (!$storefront) {
            $product['baseStock'] = $baseStock;
        }

        return $product;
    }

    public function toStorefront(array $product): array
    {
        $variants = array_values(array_map(
            static fn (array $variant): array => [
                'publicId' => $variant['publicId'],
                'sizeLabel' => $variant['sizeLabel'],
                'colorName' => $variant['colorName'],
                'optionValues' => $variant['optionValues'],
                'price' => $variant['price'],
                'salePrice' => $variant['salePrice'],
                'inStock' => $variant['inStock'],
            ],
            array_filter(
                $product['variants'],
                static fn (array $variant): bool => $variant['status'] === 'active'
            )
        ));
        if ($variants === [] && $product['variants'] === []) {
            $variants[] = [
                'publicId' => 'simple-' . $product['id'],
                'sizeLabel' => '',
                'colorName' => '',
                'optionValues' => [],
                'price' => $product['regularPrice'],
                'salePrice' => $product['salePrice'],
                'inStock' => $product['stock'] > 0,
            ];
        }

        return [
            'id' => $product['id'],
            'name' => $product['name'],
            'slug' => $product['slug'],
            'price' => $product['regularPrice'],
            'salePrice' => $product['salePrice'],
            'shortDescription' => $product['shortDescription'],
            'description' => $product['description'],
            'categories' => [[
                'slug' => $product['categorySlug'],
                'name' => $product['category'],
            ]],
            'images' => $product['images'],
            'featured' => $product['featured'],
            'variants' => $variants,
        ];
    }

    private function registerProductSku(string $sku, int $productId): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO `product_skus` (`sku`, `product_id`, `variant_id`) '
            . 'VALUES (:sku, :product_id, NULL)'
        );
        $statement->execute([
            'sku' => $sku,
            'product_id' => $productId,
        ]);
    }

    private function recordProductMovement(
        int $productId,
        string $productName,
        string $sku,
        string $type,
        int $change,
        int $before,
        int $after,
        string $reason,
        string $note,
        array $actor
    ): void {
        $statement = $this->connection->prepare(
            'INSERT INTO `inventory_movements` ('
            . '`item_type`, `item_id`, `product_id`, `product_name`, `sku`, '
            . '`movement_type`, `quantity_change`, `before_stock`, `after_stock`, '
            . '`reason`, `note`, `actor_id`, `actor_name`'
            . ') VALUES ('
            . '\'product\', :item_id, :product_id, :product_name, :sku, '
            . ':movement_type, :quantity_change, :before_stock, :after_stock, '
            . ':reason, :note, :actor_id, :actor_name'
            . ')'
        );
        $statement->execute([
            'item_id' => $productId,
            'product_id' => $productId,
            'product_name' => $productName,
            'sku' => $sku,
            'movement_type' => $type,
            'quantity_change' => $change,
            'before_stock' => $before,
            'after_stock' => $after,
            'reason' => $reason,
            'note' => $note,
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['name'],
        ]);
    }

    private function assertVariantPrices(
        int $productId,
        float $regularPrice,
        ?float $salePrice
    ): void {
        $statement = $this->connection->prepare(
            'SELECT `price`, `sale_price` FROM `product_variants` '
            . 'WHERE `product_id` = :product_id'
        );
        $statement->execute(['product_id' => $productId]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $variant) {
            $effectivePrice = $variant['price'] === null
                ? $regularPrice
                : (float) $variant['price'];
            $effectiveSale = $variant['sale_price'] === null
                ? $salePrice
                : (float) $variant['sale_price'];
            if ($effectiveSale !== null && $effectiveSale >= $effectivePrice) {
                throw new InvalidArgumentException(
                    'Product pricing cannot be changed because it would make a variant sale price invalid.'
                );
            }
        }
    }

    private function stockExpression(): string
    {
        return '(CASE WHEN EXISTS (SELECT 1 FROM `product_variants` pv '
            . 'WHERE pv.`product_id` = p.`id`) '
            . 'THEN (SELECT COALESCE(SUM(pv2.`stock`), 0) FROM `product_variants` pv2 '
            . 'WHERE pv2.`product_id` = p.`id` AND pv2.`status` = \'active\') '
            . 'ELSE p.`stock` END)';
    }

    private function insertImages(int $productId, array $images): void
    {
        if ($images === []) {
            return;
        }

        $statement = $this->connection->prepare(
            'INSERT INTO `product_images` ('
            . '`product_id`, `public_id`, `storage_name`, `mime_type`, `alt_text`, `sort_order`'
            . ') VALUES ('
            . ':product_id, :public_id, :storage_name, :mime_type, :alt_text, :sort_order'
            . ')'
        );
        foreach ($images as $index => $image) {
            $statement->execute([
                'product_id' => $productId,
                'public_id' => $image['publicId'],
                'storage_name' => $image['storageName'],
                'mime_type' => $image['mimeType'],
                'alt_text' => $image['altText'],
                'sort_order' => $index,
            ]);
        }
    }

    private function uniqueSlug(string $name, ?int $exceptId = null): string
    {
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $base = strtolower((string) $transliterated);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        if ($base === '') {
            $base = 'product';
        }
        $base = substr($base, 0, 130);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $slug = $attempt === 0
                ? $base
                : $base . '-' . bin2hex(random_bytes(4));
            $sql = 'SELECT 1 FROM `products` WHERE `slug` = :slug';
            $parameters = ['slug' => $slug];
            if ($exceptId !== null) {
                $sql .= ' AND `id` <> :id';
                $parameters['id'] = $exceptId;
            }
            $statement = $this->connection->prepare($sql . ' LIMIT 1');
            $statement->execute($parameters);
            if ($statement->fetchColumn() === false) {
                return $slug;
            }
        }

        throw new RuntimeException('A unique product URL could not be generated.');
    }
}
