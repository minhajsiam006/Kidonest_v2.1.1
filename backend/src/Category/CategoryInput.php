<?php
declare(strict_types=1);

namespace Kidonest\Category;

use InvalidArgumentException;
use PDO;

final class CategoryInput
{
    public static function validate(
        array $payload,
        PDO $connection,
        ?array $existing = null
    ): array {
        $allowed = ['name', 'slug', 'description', 'status', 'parentId'];
        foreach (array_keys($payload) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The category contains an unsupported field.');
            }
        }

        $values = $existing === null ? [] : [
            'name' => $existing['name'],
            'slug' => $existing['slug'],
            'description' => $existing['description'],
            'status' => $existing['status'],
            'parentId' => $existing['parentId'],
        ];
        $values = array_replace($values, $payload);

        $name = self::text($values['name'] ?? null, 'Category name', 60, true);
        $slug = $values['slug'] ?? null;
        if (!is_string($slug)) {
            throw new InvalidArgumentException('Category slug must be text.');
        }
        $slug = strtolower(trim($slug));
        if (strlen($slug) > 70
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1
        ) {
            throw new InvalidArgumentException(
                'Slug must use lowercase letters, numbers, and single hyphens only.'
            );
        }

        $description = self::text(
            $values['description'] ?? '',
            'Category description',
            5000,
            false
        );
        $status = $values['status'] ?? null;
        if (!is_string($status)
            || !in_array(strtolower(trim($status)), ['active', 'inactive'], true)
        ) {
            throw new InvalidArgumentException('Category status must be Active or Inactive.');
        }
        $status = strtolower(trim($status));

        $parentId = $values['parentId'] ?? null;
        if ($parentId === '') {
            $parentId = null;
        }
        if ($parentId !== null && (!is_int($parentId) || $parentId < 1)) {
            throw new InvalidArgumentException('Parent category is invalid.');
        }
        if ($parentId !== null) {
            if ($existing !== null && $parentId === (int) $existing['id']) {
                throw new InvalidArgumentException('A category cannot be its own parent.');
            }
            if ($existing !== null
                && $existing['parentId'] === null
                && $parentId !== null
            ) {
                $childrenStatement = $connection->prepare(
                    'SELECT COUNT(*) FROM `categories` WHERE `parent_id` = :id'
                );
                $childrenStatement->execute(['id' => (int) $existing['id']]);
                if ((int) $childrenStatement->fetchColumn() > 0) {
                    throw new InvalidArgumentException(
                        'Move or delete this category\'s subcategories before making it a subcategory.'
                    );
                }
            }
            $parentStatement = $connection->prepare(
                'SELECT `parent_id`, `status` FROM `categories` WHERE `id` = :id LIMIT 1'
            );
            $parentStatement->execute(['id' => $parentId]);
            $parent = $parentStatement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($parent) || $parent['parent_id'] !== null) {
                throw new InvalidArgumentException(
                    'Choose an existing main category as the parent.'
                );
            }
            if ($status === 'active' && $parent['status'] !== 'active') {
                throw new InvalidArgumentException(
                    'Activate the parent category before activating this subcategory.'
                );
            }
        }

        return [
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'status' => $status,
            'parent_id' => $parentId,
        ];
    }

    private static function text(
        mixed $value,
        string $label,
        int $maxLength,
        bool $required
    ): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException($label . ' must be text.');
        }

        $value = trim($value);
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value);
        if ($length === false
            || ($required && $length === 0)
            || $length > $maxLength
        ) {
            throw new InvalidArgumentException(
                $label . ' is required and must be within its length limit.'
            );
        }

        return $value;
    }
}
