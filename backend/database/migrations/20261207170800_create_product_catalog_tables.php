<?php
declare(strict_types=1);

return static function (\PDO $connection): void {
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `products` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`name` VARCHAR(120) NOT NULL, '
        . '`slug` VARCHAR(160) NOT NULL, '
        . '`sku` VARCHAR(32) NOT NULL, '
        . '`category_slug` VARCHAR(32) NOT NULL, '
        . '`regular_price` DECIMAL(10,2) UNSIGNED NOT NULL, '
        . '`sale_price` DECIMAL(10,2) UNSIGNED NULL, '
        . '`stock` INT UNSIGNED NOT NULL DEFAULT 0, '
        . '`status` VARCHAR(16) NOT NULL DEFAULT \'draft\', '
        . '`featured` TINYINT(1) NOT NULL DEFAULT 0, '
        . '`short_description` VARCHAR(150) NOT NULL, '
        . '`description` TEXT NOT NULL, '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_products_slug` (`slug`), '
        . 'UNIQUE KEY `uq_products_sku` (`sku`), '
        . 'KEY `idx_products_status_created` (`status`, `created_at`), '
        . 'KEY `idx_products_category_status` (`category_slug`, `status`), '
        . 'CONSTRAINT `chk_products_status` CHECK (`status` IN (\'draft\', \'published\')), '
        . 'CONSTRAINT `chk_products_price` CHECK (`regular_price` > 0 AND (`sale_price` IS NULL OR `sale_price` < `regular_price`)), '
        . 'CONSTRAINT `chk_products_featured` CHECK (`featured` IN (0, 1))'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `product_images` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`product_id` BIGINT UNSIGNED NOT NULL, '
        . '`public_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`storage_name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`mime_type` VARCHAR(32) CHARACTER SET ascii NOT NULL, '
        . '`alt_text` VARCHAR(180) NOT NULL, '
        . '`sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0, '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_product_images_public_id` (`public_id`), '
        . 'UNIQUE KEY `uq_product_images_storage_name` (`storage_name`), '
        . 'KEY `idx_product_images_product_order` (`product_id`, `sort_order`), '
        . 'CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`) '
        . 'REFERENCES `products` (`id`) ON DELETE CASCADE'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
