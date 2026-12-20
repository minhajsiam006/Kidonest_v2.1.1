<?php
declare(strict_types=1);

return static function (\PDO $connection): void {
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `admin_users` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`name` VARCHAR(120) NOT NULL, '
        . '`email` VARCHAR(254) NOT NULL, '
        . '`password_hash` VARCHAR(255) NOT NULL, '
        . '`role` VARCHAR(32) NOT NULL, '
        . '`status` VARCHAR(16) NOT NULL DEFAULT \'active\', '
        . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
        . 'PRIMARY KEY (`id`), '
        . 'UNIQUE KEY `uq_admin_users_email` (`email`), '
        . 'KEY `idx_admin_users_role_status` (`role`, `status`), '
        . 'CONSTRAINT `chk_admin_users_role` CHECK (`role` IN (\'owner\', \'admin\')), '
        . 'CONSTRAINT `chk_admin_users_status` CHECK (`status` IN (\'active\', \'inactive\'))'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $connection->exec(
        'CREATE TABLE IF NOT EXISTS `admin_login_attempts` ('
        . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
        . '`ip_address` VARBINARY(16) NOT NULL, '
        . '`attempted_at` DATETIME NOT NULL, '
        . 'PRIMARY KEY (`id`), '
        . 'KEY `idx_admin_login_attempts_ip_time` (`ip_address`, `attempted_at`), '
        . 'KEY `idx_admin_login_attempts_time` (`attempted_at`)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
