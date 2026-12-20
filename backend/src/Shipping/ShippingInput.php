<?php
declare(strict_types=1);

namespace Kidonest\Shipping;

use InvalidArgumentException;

final class ShippingInput
{
    public static function fromPayload(array $payload): array
    {
        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        if ($name === '' || mb_strlen($name) > 50) throw new InvalidArgumentException('Zone name must contain 1 to 50 characters.');
        $areasValue = $payload['areas'] ?? null;
        if (!is_array($areasValue) || $areasValue === []) throw new InvalidArgumentException('Enter at least one service area.');
        $areas = [];
        foreach ($areasValue as $area) {
            if (!is_string($area)) throw new InvalidArgumentException('Each service area must be text.');
            $area = trim($area);
            if ($area === '' || mb_strlen($area) > 50) throw new InvalidArgumentException('Each service area must contain 1 to 50 characters.');
            $key = mb_strtolower($area);
            $areas[$key] = $area;
        }
        $charge = self::money($payload['charge'] ?? null, 'Delivery charge');
        $threshold = self::money($payload['threshold'] ?? 0, 'Free-shipping threshold');
        $minDays = filter_var($payload['minDays'] ?? null, FILTER_VALIDATE_INT);
        $maxDays = filter_var($payload['maxDays'] ?? null, FILTER_VALIDATE_INT);
        if ($minDays === false || $minDays < 1 || $maxDays === false || $maxDays < $minDays) {
            throw new InvalidArgumentException('Delivery time must use a valid whole-day range.');
        }
        $status = $payload['status'] ?? null;
        if (!is_string($status) || !in_array(strtolower($status), ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Choose a valid zone status.');
        }
        return [
            'name' => $name,
            'areas' => array_values($areas),
            'charge' => number_format($charge, 2, '.', ''),
            'threshold' => number_format($threshold, 2, '.', ''),
            'minDays' => (int) $minDays,
            'maxDays' => (int) $maxDays,
            'status' => strtolower($status),
        ];
    }

    private static function money(mixed $value, string $label): float
    {
        if (!is_int($value) && !is_float($value) && !is_string($value)) throw new InvalidArgumentException($label . ' must be zero or greater.');
        $text = trim((string) $value);
        if (!preg_match('/^(?:0|[0-9]+)(?:\.[0-9]{1,2})?$/D', $text)) throw new InvalidArgumentException($label . ' must be zero or greater, with up to two decimal places.');
        $amount = (float) $text;
        if (!is_finite($amount) || $amount < 0 || $amount > 99999999.99) throw new InvalidArgumentException($label . ' is outside the allowed range.');
        return $amount;
    }
}
