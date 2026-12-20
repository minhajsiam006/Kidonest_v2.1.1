<?php
declare(strict_types=1);

return static function (\PDO $connection): void {
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `categories` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`name` VARCHAR(60) NOT NULL, '
        . '`slug` VARCHAR(70) NOT NULL, '
        . '`description` TEXT NOT NULL, '
        . '`parent_id` BIGINT UNSIGNED NULL, '
        . '`status` VARCHAR(16) NOT NULL DEFAULT \'active\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_categories_name` (`name`), '
        . 'UNIQUE KEY `uq_categories_slug` (`slug`), '
        . 'KEY `idx_categories_status_name` (`status`, `name`), '
        . 'KEY `idx_categories_parent` (`parent_id`), '
        . 'CONSTRAINT `chk_categories_status` CHECK (`status` IN (\'active\', \'inactive\')), '
        . 'CONSTRAINT `fk_categories_parent` FOREIGN KEY (`parent_id`) '
        . 'REFERENCES `categories` (`id`) ON DELETE RESTRICT'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $connection->exec(
        'INSERT IGNORE INTO `categories` (`name`, `slug`, `description`, `status`) VALUES '
        . '(\'Boys\', \'boys\', \'\', \'active\'), '
        . '(\'Girls\', \'girls\', \'\', \'active\'), '
        . '(\'Baby\', \'baby\', \'\', \'active\'), '
        . '(\'New In\', \'new-in\', \'\', \'active\')'
    );

    $connection->exec(
        'INSERT IGNORE INTO `categories` (`name`, `slug`, `description`, `status`) '
        . 'SELECT DISTINCT p.`category_slug`, p.`category_slug`, \'\', \'active\' '
        . 'FROM `products` p '
        . 'LEFT JOIN `categories` c ON c.`slug` = p.`category_slug` '
        . 'WHERE c.`id` IS NULL'
    );

    $connection->exec(
        'ALTER TABLE `products` '
        . 'MODIFY `category_slug` VARCHAR(70) NOT NULL, '
        . 'ADD CONSTRAINT `fk_products_category_slug` FOREIGN KEY (`category_slug`) '
        . 'REFERENCES `categories` (`slug`) ON UPDATE CASCADE ON DELETE RESTRICT'
    );
};
