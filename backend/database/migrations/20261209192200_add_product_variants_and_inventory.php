<?php
declare(strict_types=1);

return static function (\PDO $connection): void {
    $connection->exec(
        'ALTER TABLE `products` '
        . 'ADD COLUMN `low_stock_threshold` INT UNSIGNED NOT NULL DEFAULT 10, '
        . 'ADD KEY `idx_products_stock_threshold` (`stock`, `low_stock_threshold`)'
    );

    $connection->exec(
        'CREATE TABLE `product_variants` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`public_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`product_id` BIGINT UNSIGNED NOT NULL, '
        . '`sku` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`size_label` VARCHAR(40) NOT NULL DEFAULT \'\', '
        . '`color_name` VARCHAR(60) NOT NULL DEFAULT \'\', '
        . '`option_values` JSON NOT NULL, '
        . '`price` DECIMAL(10,2) UNSIGNED NULL, '
        . '`sale_price` DECIMAL(10,2) UNSIGNED NULL, '
        . '`stock` INT UNSIGNED NOT NULL DEFAULT 0, '
        . '`low_stock_threshold` INT UNSIGNED NOT NULL DEFAULT 10, '
        . '`status` VARCHAR(16) NOT NULL DEFAULT \'active\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_product_variants_public_id` (`public_id`), '
        . 'UNIQUE KEY `uq_product_variants_product_id_id` (`product_id`, `id`), '
        . 'KEY `idx_product_variants_product_status` (`product_id`, `status`), '
        . 'KEY `idx_product_variants_stock_threshold` (`stock`, `low_stock_threshold`), '
        . 'CONSTRAINT `chk_product_variants_status` CHECK (`status` IN (\'active\', \'inactive\')), '
        . 'CONSTRAINT `chk_product_variants_sale_price` CHECK '
        . '(`sale_price` IS NULL OR `price` IS NULL OR `sale_price` < `price`), '
        . 'CONSTRAINT `fk_product_variants_product` FOREIGN KEY (`product_id`) '
        . 'REFERENCES `products` (`id`) ON DELETE CASCADE'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $connection->exec(
        'CREATE TABLE `product_skus` ('
        . '`sku` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`product_id` BIGINT UNSIGNED NOT NULL, '
        . '`variant_id` BIGINT UNSIGNED NULL, '
        . 'PRIMARY KEY (`sku`), '
        . 'UNIQUE KEY `uq_product_skus_variant` (`variant_id`), '
        . 'KEY `idx_product_skus_product` (`product_id`), '
        . 'CONSTRAINT `fk_product_skus_product` FOREIGN KEY (`product_id`) '
        . 'REFERENCES `products` (`id`) ON DELETE CASCADE, '
        . 'CONSTRAINT `fk_product_skus_variant` FOREIGN KEY (`product_id`, `variant_id`) '
        . 'REFERENCES `product_variants` (`product_id`, `id`) ON DELETE CASCADE'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $connection->exec(
        'INSERT INTO `product_skus` (`sku`, `product_id`, `variant_id`) '
        . 'SELECT UPPER(`sku`), `id`, NULL FROM `products`'
    );

    $connection->exec(
        'CREATE TABLE `inventory_movements` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`item_type` VARCHAR(16) NOT NULL, '
        . '`item_id` BIGINT UNSIGNED NOT NULL, '
        . '`product_id` BIGINT UNSIGNED NULL, '
        . '`variant_id` BIGINT UNSIGNED NULL, '
        . '`product_name` VARCHAR(120) NOT NULL, '
        . '`sku` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`size_label` VARCHAR(40) NOT NULL DEFAULT \'\', '
        . '`color_name` VARCHAR(60) NOT NULL DEFAULT \'\', '
        . '`movement_type` VARCHAR(16) NOT NULL, '
        . '`quantity_change` INT NOT NULL, '
        . '`before_stock` INT UNSIGNED NOT NULL, '
        . '`after_stock` INT UNSIGNED NOT NULL, '
        . '`reason` VARCHAR(100) NOT NULL, '
        . '`reference` VARCHAR(100) NOT NULL DEFAULT \'\', '
        . '`note` VARCHAR(500) NOT NULL DEFAULT \'\', '
        . '`actor_id` BIGINT UNSIGNED NOT NULL, '
        . '`actor_name` VARCHAR(100) NOT NULL, '
        . '`idempotency_key` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL, '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_inventory_movements_idempotency` (`idempotency_key`), '
        . 'KEY `idx_inventory_movements_created` (`created_at`, `id`), '
        . 'KEY `idx_inventory_movements_item` (`item_type`, `item_id`, `created_at`), '
        . 'KEY `idx_inventory_movements_product` (`product_id`, `created_at`), '
        . 'CONSTRAINT `chk_inventory_movement_item_type` CHECK '
        . '(`item_type` IN (\'product\', \'variant\')), '
        . 'CONSTRAINT `chk_inventory_movement_type` CHECK '
        . '(`movement_type` IN (\'IN\', \'OUT\', \'ADJUSTMENT\')), '
        . 'CONSTRAINT `chk_inventory_movement_change` CHECK '
        . '(`quantity_change` <> 0 AND `before_stock` <> `after_stock`), '
        . 'CONSTRAINT `fk_inventory_movement_product` FOREIGN KEY (`product_id`) '
        . 'REFERENCES `products` (`id`) ON DELETE SET NULL, '
        . 'CONSTRAINT `fk_inventory_movement_variant` FOREIGN KEY (`variant_id`) '
        . 'REFERENCES `product_variants` (`id`) ON DELETE SET NULL'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
