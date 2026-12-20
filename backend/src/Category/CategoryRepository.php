<?php
declare(strict_types=1);

namespace Kidonest\Category;

use PDO;

final class CategoryRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function listAdmin(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        if ($filters['search'] !== '') {
            $where[] = '(c.`name` LIKE :search_name OR c.`slug` LIKE :search_slug)';
            $parameters['search_name'] = '%' . $filters['search'] . '%';
            $parameters['search_slug'] = '%' . $filters['search'] . '%';
        }
        if ($filters['status'] !== '') {
            $where[] = 'c.`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        if ($filters['parent'] === 'root') {
            $where[] = 'c.`parent_id` IS NULL';
        } elseif ($filters['parent'] !== '') {
            $where[] = 'c.`parent_id` = :parent_id';
            $parameters['parent_id'] = (int) $filters['parent'];
        }
        $whereSql = implode(' AND ', $where);

        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM `categories` c WHERE ' . $whereSql
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $sorts = [
            'name-asc' => 'c.`name` ASC, c.`id` ASC',
            'name-desc' => 'c.`name` DESC, c.`id` DESC',
            'products-desc' => '`product_count` DESC, c.`name` ASC',
            'products-asc' => '`product_count` ASC, c.`name` ASC',
            'status-asc' => 'c.`status` ASC, c.`name` ASC',
        ];
        $statement = $this->connection->prepare(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`description`, c.`parent_id`, '
            . 'c.`status`, c.`created_at`, c.`updated_at`, parent.`name` AS `parent_name`, '
            . '(SELECT COUNT(*) FROM `products` p WHERE p.`category_slug` = c.`slug`) '
            . 'AS `product_count` '
            . 'FROM `categories` c '
            . 'LEFT JOIN `categories` parent ON parent.`id` = c.`parent_id` '
            . 'WHERE ' . $whereSql . ' ORDER BY ' . $sorts[$filters['sort']]
            . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(
                ':' . $key,
                $value,
                is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
            );
        }
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(
            ':offset',
            ($filters['page'] - 1) * $filters['limit'],
            PDO::PARAM_INT
        );
        $statement->execute();

        $categories = array_map(
            [self::class, 'format'],
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
        $parentOptions = $this->connection->query(
            'SELECT `id`, `name` FROM `categories` '
            . 'WHERE `parent_id` IS NULL ORDER BY `name`'
        )->fetchAll(PDO::FETCH_ASSOC);
        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'SUM(CASE WHEN `status` = \'active\' THEN 1 ELSE 0 END) AS `active`, '
            . 'SUM(CASE WHEN `parent_id` IS NOT NULL THEN 1 ELSE 0 END) AS `subcategories`, '
            . '(SELECT COUNT(*) FROM `products`) AS `assigned_products` '
            . 'FROM `categories`'
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'categories' => $categories,
            'parentOptions' => array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                ],
                $parentOptions
            ),
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'active' => (int) ($summary['active'] ?? 0),
                'subcategories' => (int) ($summary['subcategories'] ?? 0),
                'assignedProducts' => (int) ($summary['assigned_products'] ?? 0),
            ],
        ];
    }

    public function listActive(): array
    {
        $statement = $this->connection->query(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`description`, c.`parent_id`, '
            . 'parent.`slug` AS `parent_slug` '
            . 'FROM `categories` c '
            . 'LEFT JOIN `categories` parent ON parent.`id` = c.`parent_id` '
            . 'WHERE c.`status` = \'active\' '
            . 'AND (c.`parent_id` IS NULL OR parent.`status` = \'active\') '
            . 'ORDER BY c.`parent_id` IS NOT NULL, parent.`name`, c.`name`'
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'description' => (string) $row['description'],
                'parentSlug' => $row['parent_slug'] === null
                    ? null
                    : (string) $row['parent_slug'],
            ],
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`description`, c.`parent_id`, '
            . 'c.`status`, c.`created_at`, c.`updated_at`, parent.`name` AS `parent_name`, '
            . '(SELECT COUNT(*) FROM `products` p WHERE p.`category_slug` = c.`slug`) '
            . 'AS `product_count` '
            . 'FROM `categories` c '
            . 'LEFT JOIN `categories` parent ON parent.`id` = c.`parent_id` '
            . 'WHERE c.`id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::format($row) : null;
    }

    public function create(array $values): array
    {
        $statement = $this->connection->prepare(
            'INSERT INTO `categories` '
            . '(`name`, `slug`, `description`, `parent_id`, `status`) '
            . 'VALUES (:name, :slug, :description, :parent_id, :status)'
        );
        $statement->execute($values);

        return $this->find((int) $this->connection->lastInsertId())
            ?? throw new \RuntimeException('Created category could not be loaded.');
    }

    public function update(int $id, array $values): ?array
    {
        $statement = $this->connection->prepare(
            'UPDATE `categories` SET `name` = :name, `slug` = :slug, '
            . '`description` = :description, `parent_id` = :parent_id, '
            . '`status` = :status WHERE `id` = :id'
        );
        $statement->execute($values + ['id' => $id]);

        return $this->find($id);
    }

    public function hasActiveChildren(int $id): bool
    {
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM `categories` '
            . 'WHERE `parent_id` = :id AND `status` = \'active\''
        );
        $statement->execute(['id' => $id]);

        return (int) $statement->fetchColumn() > 0;
    }

    public function delete(int $id): ?array
    {
        $category = $this->find($id);
        if ($category === null) {
            return null;
        }
        if ($category['productCount'] > 0) {
            return [
                'error' => 'products_assigned',
                'productCount' => $category['productCount'],
            ];
        }

        $children = $this->connection->prepare(
            'SELECT COUNT(*) FROM `categories` WHERE `parent_id` = :id'
        );
        $children->execute(['id' => $id]);
        $childCount = (int) $children->fetchColumn();
        if ($childCount > 0) {
            return [
                'error' => 'subcategories_assigned',
                'subcategoryCount' => $childCount,
            ];
        }

        $statement = $this->connection->prepare(
            'DELETE FROM `categories` WHERE `id` = :id'
        );
        $statement->execute(['id' => $id]);

        return ['deleted' => true];
    }

    private static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'description' => (string) $row['description'],
            'parentId' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
            'parentName' => $row['parent_name'] === null
                ? null
                : (string) $row['parent_name'],
            'productCount' => (int) $row['product_count'],
            'status' => (string) $row['status'],
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }
}
