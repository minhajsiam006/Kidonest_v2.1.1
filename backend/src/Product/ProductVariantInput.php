<?php
declare(strict_types=1);

namespace Kidonest\Product;

use InvalidArgumentException;

final class ProductVariantInput
{
    public static function validate(
        array $payload,
        ?array $existing = null,
        ?float $basePrice = null,
        ?float $baseSalePrice = null
    ): array
    {
        $allowed = [
            'sku',
            'sizeLabel',
            'colorName',
            'optionValues',
            'price',
            'salePrice',
            'stock',
            'lowStockThreshold',
            'status',
        ];
        foreach (array_keys($payload) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The variant contains an unsupported field.');
            }
        }
        if ($existing !== null
            && (array_key_exists('stock', $payload)
                || array_key_exists('lowStockThreshold', $payload))
        ) {
            throw new InvalidArgumentException(
                'Use Inventory Management to update stock or its low-stock threshold.'
            );
        }

        $values = $existing === null ? [
            'sku' => null,
            'sizeLabel' => '',
            'colorName' => '',
            'optionValues' => [],
            'price' => null,
            'salePrice' => null,
            'stock' => 0,
            'lowStockThreshold' => 10,
            'status' => 'active',
        ] : $existing;
        $values = array_replace($values, $payload);

        $sku = strtoupper(self::text($values['sku'] ?? null, 'SKU', 32, true));
        if (preg_match('/^[A-Z0-9][A-Z0-9._-]{1,31}$/D', $sku) !== 1) {
            throw new InvalidArgumentException('SKU must contain 2-32 letters, numbers, dots, underscores, or hyphens.');
        }

        $sizeLabel = self::text($values['sizeLabel'] ?? '', 'Size', 40, false);
        $colorName = self::text($values['colorName'] ?? '', 'Color', 60, false);
        $optionValues = self::options($values['optionValues'] ?? []);
        if ($sizeLabel === '' && $colorName === '' && $optionValues === []) {
            throw new InvalidArgumentException('Provide at least one size, color, or option value.');
        }

        $price = self::optionalPrice($values['price'] ?? null, 'Variant price');
        $salePrice = self::optionalPrice($values['salePrice'] ?? null, 'Variant sale price');
        $effectivePrice = $price === null ? $basePrice : (float) $price;
        $effectiveSalePrice = $salePrice === null ? $baseSalePrice : (float) $salePrice;
        if ($effectiveSalePrice !== null
            && $effectivePrice !== null
            && $effectiveSalePrice >= $effectivePrice
        ) {
            throw new InvalidArgumentException('Variant sale price must be lower than its price.');
        }

        $stock = self::wholeNumber($values['stock'] ?? null, 'Stock');
        $threshold = self::wholeNumber(
            $values['lowStockThreshold'] ?? null,
            'Low-stock threshold'
        );
        $status = $values['status'] ?? null;
        if (!is_string($status) || !in_array($status, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Variant status must be active or inactive.');
        }

        return [
            'sku' => $sku,
            'size_label' => $sizeLabel,
            'color_name' => $colorName,
            'option_values' => json_encode($optionValues, JSON_THROW_ON_ERROR),
            'price' => $price,
            'sale_price' => $salePrice,
            'stock' => $stock,
            'low_stock_threshold' => $threshold,
            'status' => $status,
        ];
    }

    private static function options(mixed $value): array
    {
        if (!is_array($value) || count($value) > 8) {
            throw new InvalidArgumentException('Variant options must be an object with no more than eight values.');
        }

        $options = [];
        foreach ($value as $key => $optionValue) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Variant option names must be text.');
            }
            $name = self::text($key, 'Option name', 40, true);
            if (in_array(strtolower($name), ['size', 'color'], true)) {
                throw new InvalidArgumentException('Use the dedicated size and color fields for those options.');
            }
            $option = self::text($optionValue, 'Option value', 60, true);
            $options[$name] = $option;
        }
        ksort($options, SORT_STRING);

        return $options;
    }

    private static function text(mixed $value, string $label, int $maximum, bool $required): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException($label . ' must be text.');
        }
        $value = trim($value);
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value);
        if ($length === false || $length > $maximum || ($required && $length === 0)) {
            throw new InvalidArgumentException($label . ' is required and must be within its length limit.');
        }

        return $value;
    }

    private static function optionalPrice(mixed $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new InvalidArgumentException($label . ' must be a valid amount.');
        }
        $amount = (string) $value;
        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) !== 1
            || (float) $amount <= 0
        ) {
            throw new InvalidArgumentException($label . ' must be greater than zero with up to two decimal places.');
        }

        return number_format((float) $amount, 2, '.', '');
    }

    private static function wholeNumber(mixed $value, string $label): int
    {
        if (!is_int($value) || $value < 0 || $value > 2147483647) {
            throw new InvalidArgumentException($label . ' must be a non-negative whole number.');
        }

        return $value;
    }
}
