<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use InvalidArgumentException;

final class CouponMoney
{
    public static function toMinorUnits(mixed $value, string $label): int
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value))
            || (is_float($value) && !is_finite($value))
        ) {
            throw new InvalidArgumentException($label . ' must be a non-negative amount.');
        }

        $text = trim((string) $value);
        if (preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $text) !== 1) {
            throw new InvalidArgumentException(
                $label . ' must be a non-negative amount with up to two decimal places.'
            );
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 10 || (strlen($whole) === 10 && strcmp($whole, '9999999999') > 0)) {
            throw new InvalidArgumentException($label . ' is outside the supported range.');
        }

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
    }

    public static function fromMinorUnits(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }

        return intdiv($value, 100) . '.' . str_pad((string) ($value % 100), 2, '0', STR_PAD_LEFT);
    }
}
