<?php
declare(strict_types=1);

namespace Kidonest\Product;

use InvalidArgumentException;

final class InventoryInput
{
    public static function adjustment(array $payload, mixed $idempotencyKey): array
    {
        $allowed = [
            'itemType',
            'itemId',
            'type',
            'quantity',
            'reason',
            'reference',
            'note',
            'lowStockThreshold',
        ];
        foreach (array_keys($payload) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The adjustment contains an unsupported field.');
            }
        }

        $itemType = $payload['itemType'] ?? null;
        if (!is_string($itemType) || !in_array($itemType, ['product', 'variant'], true)) {
            throw new InvalidArgumentException('Choose a valid inventory item.');
        }
        $itemId = $payload['itemId'] ?? null;
        if (!is_int($itemId) || $itemId < 1) {
            throw new InvalidArgumentException('The inventory item is invalid.');
        }
        $type = $payload['type'] ?? null;
        if (!is_string($type) || !in_array($type, ['IN', 'OUT', 'ADJUSTMENT'], true)) {
            throw new InvalidArgumentException('Choose a valid stock movement type.');
        }
        $quantity = self::integer($payload['quantity'] ?? null, 'Quantity');
        if ($type !== 'ADJUSTMENT' && $quantity < 1) {
            throw new InvalidArgumentException('Stock in and out quantities must be greater than zero.');
        }
        $reason = self::text($payload['reason'] ?? null, 'Reason', 100, true);
        $reference = self::text($payload['reference'] ?? '', 'Reference', 100, false);
        $note = self::text($payload['note'] ?? '', 'Note', 500, false);
        $threshold = array_key_exists('lowStockThreshold', $payload)
            ? self::integer($payload['lowStockThreshold'], 'Low-stock threshold')
            : null;

        if (!is_string($idempotencyKey)
            || preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',
                $idempotencyKey
            ) !== 1
        ) {
            throw new InvalidArgumentException('A valid Idempotency-Key header is required.');
        }

        return [
            'itemType' => $itemType,
            'itemId' => $itemId,
            'type' => $type,
            'quantity' => $quantity,
            'reason' => $reason,
            'reference' => $reference,
            'note' => $note,
            'lowStockThreshold' => $threshold,
            'idempotencyKey' => strtolower($idempotencyKey),
        ];
    }

    private static function integer(mixed $value, string $label): int
    {
        if (!is_int($value) || $value < 0 || $value > 2147483647) {
            throw new InvalidArgumentException($label . ' must be a non-negative whole number.');
        }

        return $value;
    }

    private static function text(
        mixed $value,
        string $label,
        int $maximum,
        bool $required
    ): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException($label . ' must be text.');
        }
        $value = trim($value);
        if (strlen($value) > $maximum || ($required && $value === '')) {
            throw new InvalidArgumentException($label . ' is required and must be within its length limit.');
        }

        return $value;
    }
}
