<?php
declare(strict_types=1);

use Kidonest\Customer\CustomerIdentity;

return static function (PDO $connection): void {
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `customers` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`name` VARCHAR(100) NOT NULL, '
        . '`name_normalized` VARCHAR(100) NOT NULL, '
        . '`phone` VARCHAR(32) NOT NULL, '
        . '`phone_normalized` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`email` VARCHAR(190) NOT NULL DEFAULT \'\', '
        . '`address_line1` VARCHAR(255) NOT NULL, '
        . '`district` VARCHAR(100) NOT NULL, '
        . '`area` VARCHAR(100) NOT NULL, '
        . '`status` VARCHAR(16) NOT NULL DEFAULT \'active\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_customers_phone_name` (`phone_normalized`, `name_normalized`), '
        . 'KEY `idx_customers_name` (`name_normalized`), '
        . 'KEY `idx_customers_email` (`email`), '
        . 'KEY `idx_customers_status_created` (`status`, `created_at`), '
        . 'CONSTRAINT `chk_customers_status` CHECK (`status` IN (\'active\', \'inactive\'))'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $hasColumn = static function (string $table, string $column) use ($connection): bool {
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table '
            . 'AND `COLUMN_NAME` = :column'
        );
        $statement->execute(['table' => $table, 'column' => $column]);
        return (int) $statement->fetchColumn() > 0;
    };

    if (!$hasColumn('orders', 'customer_id')) {
        $connection->exec('ALTER TABLE `orders` ADD COLUMN `customer_id` BIGINT UNSIGNED NULL AFTER `id`');
    }

    $index = $connection->prepare(
        'SELECT COUNT(*) FROM `information_schema`.`STATISTICS` '
        . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'orders\' '
        . 'AND `INDEX_NAME` = \'idx_orders_customer_id\''
    );
    $index->execute();
    if ((int) $index->fetchColumn() === 0) {
        $connection->exec('ALTER TABLE `orders` ADD KEY `idx_orders_customer_id` (`customer_id`)');
    }

    $foreignKey = $connection->prepare(
        'SELECT COUNT(*) FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` '
        . 'WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'orders\' '
        . 'AND `CONSTRAINT_NAME` = \'fk_orders_customer\''
    );
    $foreignKey->execute();
    if ((int) $foreignKey->fetchColumn() === 0) {
        $connection->exec(
            'ALTER TABLE `orders` ADD CONSTRAINT `fk_orders_customer` '
            . 'FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL'
        );
    }

    $addressColumn = $hasColumn('orders', 'shipping_address')
        ? '`shipping_address`'
        : ($hasColumn('orders', 'address_line1') ? '`address_line1`' : '\'\'');
    $districtColumn = $hasColumn('orders', 'shipping_district')
        ? '`shipping_district`'
        : ($hasColumn('orders', 'district') ? '`district`' : '\'\'');
    $areaColumn = $hasColumn('orders', 'shipping_area')
        ? '`shipping_area`'
        : ($hasColumn('orders', 'area') ? '`area`' : '\'\'');
    $orders = $connection->query(
        'SELECT `id`, `customer_name`, `customer_phone`, `customer_email`, '
        . $addressColumn . ' AS `shipping_address`, '
        . $districtColumn . ' AS `shipping_district`, '
        . $areaColumn . ' AS `shipping_area`, `created_at`, `updated_at` '
        . 'FROM `orders` WHERE `customer_id` IS NULL ORDER BY `created_at`, `id`'
    );
    $saveCustomer = $connection->prepare(
        'INSERT INTO `customers` ('
        . '`name`, `name_normalized`, `phone`, `phone_normalized`, `email`, '
        . '`address_line1`, `district`, `area`, `status`, `created_at`, `updated_at`'
        . ') VALUES ('
        . ':name, :name_normalized, :phone, :phone_normalized, :email, '
        . ':address, :district, :area, \'active\', :created_at, :updated_at'
        . ') ON DUPLICATE KEY UPDATE '
        . '`id` = LAST_INSERT_ID(`id`), `name` = VALUES(`name`), `phone` = VALUES(`phone`), '
        . '`email` = IF(VALUES(`email`) = \'\', `email`, VALUES(`email`)), '
        . '`address_line1` = VALUES(`address_line1`), `district` = VALUES(`district`), '
        . '`area` = VALUES(`area`), `updated_at` = GREATEST(`updated_at`, VALUES(`updated_at`))'
    );
    $linkOrder = $connection->prepare(
        'UPDATE `orders` SET `customer_id` = :customer_id '
        . 'WHERE `id` = :order_id AND `customer_id` IS NULL'
    );
    while ($order = $orders->fetch(PDO::FETCH_ASSOC)) {
        $name = (string) $order['customer_name'];
        $phone = (string) $order['customer_phone'];
        $saveCustomer->execute([
            'name' => $name,
            'name_normalized' => CustomerIdentity::nameKey($name),
            'phone' => $phone,
            'phone_normalized' => CustomerIdentity::phoneKey($phone),
            'email' => (string) $order['customer_email'],
            'address' => (string) $order['shipping_address'],
            'district' => (string) $order['shipping_district'],
            'area' => (string) $order['shipping_area'],
            'created_at' => $order['created_at'],
            'updated_at' => $order['updated_at'],
        ]);
        $linkOrder->execute([
            'customer_id' => (int) $connection->lastInsertId(),
            'order_id' => (int) $order['id'],
        ]);
    }

    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `coupons` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`discount_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
        . '`discount_value` DECIMAL(10,2) UNSIGNED NOT NULL, '
        . '`minimum_subtotal` DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0, '
        . '`usage_limit` INT UNSIGNED NULL, '
        . '`usage_count` INT UNSIGNED NOT NULL DEFAULT 0, '
        . '`starts_at` DATETIME NOT NULL, '
        . '`expires_at` DATETIME NOT NULL, '
        . '`status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'inactive\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_coupons_code` (`code`), '
        . 'KEY `idx_coupons_status_validity` (`status`, `starts_at`, `expires_at`), '
        . 'CONSTRAINT `chk_coupons_discount_type` CHECK (`discount_type` IN (\'fixed\', \'percentage\')), '
        . 'CONSTRAINT `chk_coupons_discount_value` CHECK ('
        . '(`discount_type` = \'fixed\' AND `discount_value` > 0) OR '
        . '(`discount_type` = \'percentage\' AND `discount_value` > 0 AND `discount_value` <= 100)), '
        . 'CONSTRAINT `chk_coupons_status` CHECK (`status` IN (\'active\', \'inactive\')), '
        . 'CONSTRAINT `chk_coupons_validity` CHECK (`expires_at` >= `starts_at`), '
        . 'CONSTRAINT `chk_coupons_usage` CHECK (`usage_limit` IS NULL OR `usage_limit` >= `usage_count`)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    if (!$hasColumn('orders', 'delivery_charge')) {
        $connection->exec(
            'ALTER TABLE `orders` ADD COLUMN `delivery_charge` '
            . 'DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0 AFTER `subtotal`'
        );
        if ($hasColumn('orders', 'delivery_total')) {
            $connection->exec('UPDATE `orders` SET `delivery_charge` = `delivery_total`');
        }
    }

    foreach ([
        'discount_total' => 'DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0 AFTER `delivery_charge`',
        'coupon_id' => 'BIGINT UNSIGNED NULL AFTER `discount_total`',
        'coupon_code_snapshot' => 'VARCHAR(32) NOT NULL DEFAULT \'\' AFTER `coupon_id`',
    ] as $column => $definition) {
        if (!$hasColumn('orders', $column)) {
            $connection->exec('ALTER TABLE `orders` ADD COLUMN `' . $column . '` ' . $definition);
        }
    }

    $couponForeignKey = $connection->prepare(
        'SELECT COUNT(*) FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` '
        . 'WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'orders\' '
        . 'AND `CONSTRAINT_NAME` = \'fk_orders_coupon\''
    );
    $couponForeignKey->execute();
    if ((int) $couponForeignKey->fetchColumn() === 0) {
        $connection->exec(
            'ALTER TABLE `orders` ADD CONSTRAINT `fk_orders_coupon` '
            . 'FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE RESTRICT'
        );
    }

    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `coupon_redemptions` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`coupon_id` BIGINT UNSIGNED NOT NULL, '
        . '`order_id` BIGINT UNSIGNED NOT NULL, '
        . '`discount_amount` DECIMAL(10,2) UNSIGNED NOT NULL, '
        . '`status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'redeemed\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`released_at` TIMESTAMP NULL DEFAULT NULL, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_coupon_redemptions_order` (`order_id`), '
        . 'KEY `idx_coupon_redemptions_coupon_status` (`coupon_id`, `status`), '
        . 'CONSTRAINT `fk_coupon_redemptions_coupon` FOREIGN KEY (`coupon_id`) '
        . 'REFERENCES `coupons` (`id`) ON DELETE RESTRICT, '
        . 'CONSTRAINT `fk_coupon_redemptions_order` FOREIGN KEY (`order_id`) '
        . 'REFERENCES `orders` (`id`) ON DELETE RESTRICT, '
        . 'CONSTRAINT `chk_coupon_redemptions_status` CHECK (`status` IN (\'redeemed\', \'released\'))'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
