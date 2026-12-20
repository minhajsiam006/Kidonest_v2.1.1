<?php
declare(strict_types=1);

namespace Kidonest\Product;

use InvalidArgumentException;
use JsonException;
use PDO;

final class ProductInput
{
    public static function readRequest(): array
    {
        $contentType = strtolower(trim(explode(
            ';',
            (string) ($_SERVER['CONTENT_TYPE'] ?? '')
        )[0]));

        if ($contentType === 'application/json') {
            $body = file_get_contents('php://input', false, null, 0, 65537);
            if ($body === false || strlen($body) > 65536) {
                throw new InvalidArgumentException('The product request is too large.');
            }

            try {
                $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('The product request is invalid.');
            }

            return ['payload' => $payload, 'files' => null];
        }

        if ($contentType === 'multipart/form-data') {
            $encoded = $_POST['product'] ?? null;
            if (!is_string($encoded) || strlen($encoded) > 65536) {
                throw new InvalidArgumentException('Product details are required.');
            }

            try {
                $payload = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('The product request is invalid.');
            }

            return [
                'payload' => $payload,
                'files' => $_FILES['images'] ?? null,
            ];
        }

        throw new InvalidArgumentException(
            'Content-Type must be application/json or multipart/form-data.'
        );
    }

    public static function validate(
        array $payload,
        ?array $existing = null,
        ?PDO $connection = null
    ): array
    {
        $allowed = [
            'name',
            'sku',
            'category',
            'regularPrice',
            'salePrice',
            'stock',
            'status',
            'shortDescription',
            'description',
            'featured',
        ];
        foreach (array_keys($payload) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The product contains an unsupported field.');
            }
        }

        $values = $existing === null ? [] : [
            'name' => $existing['name'],
            'sku' => $existing['sku'],
            'category' => $existing['categorySlug'],
            'regularPrice' => $existing['regularPrice'],
            'salePrice' => $existing['salePrice'],
            'stock' => (int) ($existing['baseStock'] ?? $existing['stock']),
            'status' => $existing['status'],
            'shortDescription' => $existing['shortDescription'],
            'description' => $existing['description'],
            'featured' => (bool) $existing['featured'],
        ];
        $values = array_replace($values, $payload);

        $name = self::stringValue($values['name'] ?? null, 'Product name', 120, true);
        $sku = strtoupper(self::stringValue($values['sku'] ?? null, 'SKU', 32, true));
        if (preg_match('/^[A-Z0-9][A-Z0-9._-]{1,31}$/D', $sku) !== 1) {
            throw new InvalidArgumentException('SKU must contain 2-32 letters, numbers, dots, underscores, or hyphens.');
        }

        $category = $values['category'] ?? null;
        if (!is_string($category)
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $category) !== 1
            || strlen($category) > 70
        ) {
            throw new InvalidArgumentException('Choose a supported product category.');
        }
        if ($connection !== null
            && ($existing === null || $category !== ($existing['categorySlug'] ?? null))
        ) {
            $categoryStatement = $connection->prepare(
                'SELECT `status` FROM `categories` WHERE `slug` = :slug LIMIT 1'
            );
            $categoryStatement->execute(['slug' => $category]);
            if ($categoryStatement->fetchColumn() !== 'active') {
                throw new InvalidArgumentException('Choose an active product category.');
            }
        }

        $regularPrice = self::price($values['regularPrice'] ?? null, 'Regular price');
        $salePrice = ($values['salePrice'] ?? null) === null || ($values['salePrice'] ?? null) === ''
            ? null
            : self::price($values['salePrice'], 'Sale price');
        if ($salePrice !== null && (float) $salePrice >= (float) $regularPrice) {
            throw new InvalidArgumentException('Sale price must be lower than regular price.');
        }

        $stock = $values['stock'] ?? null;
        if (!is_int($stock) || $stock < 0 || $stock > 2147483647) {
            throw new InvalidArgumentException('Stock must be a non-negative whole number.');
        }

        $status = $values['status'] ?? null;
        if (!is_string($status) || !in_array($status, ['draft', 'published'], true)) {
            throw new InvalidArgumentException('Product status must be Draft or Published.');
        }

        $shortDescription = self::stringValue(
            $values['shortDescription'] ?? null,
            'Short description',
            150,
            true
        );
        $description = self::stringValue(
            $values['description'] ?? '',
            'Description',
            10000,
            false
        );
        $featured = $values['featured'] ?? null;
        if (!is_bool($featured)) {
            throw new InvalidArgumentException('Featured must be a boolean value.');
        }

        return [
            'name' => $name,
            'sku' => $sku,
            'category_slug' => $category,
            'regular_price' => $regularPrice,
            'sale_price' => $salePrice,
            'stock' => $stock,
            'status' => $status,
            'short_description' => $shortDescription,
            'description' => $description,
            'featured' => $featured ? 1 : 0,
        ];
    }

    private static function stringValue(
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
            throw new InvalidArgumentException($label . ' is required and must be within its length limit.');
        }

        return $value;
    }

    private static function price(mixed $value, string $label): string
    {
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new InvalidArgumentException($label . ' must be a valid amount.');
        }

        $stringValue = (string) $value;
        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $stringValue) !== 1) {
            throw new InvalidArgumentException($label . ' must be a positive amount with up to two decimal places.');
        }

        $amount = (float) $stringValue;
        if (!is_finite($amount) || $amount <= 0) {
            throw new InvalidArgumentException($label . ' must be greater than zero.');
        }

        return number_format($amount, 2, '.', '');
    }
}
