<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class CouponInput
{
    public static function normalizeCode(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Coupon code is required.');
        }
        $code = strtoupper(trim($value));
        if (preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D', $code) !== 1) {
            throw new InvalidArgumentException('Coupon code must contain 3 to 32 letters, numbers, hyphens, or underscores.');
        }

        return $code;
    }

    public static function fromPayload(array $payload): array
    {
        $allowed = ['code', 'discountType', 'discountValue', 'minimumSubtotal', 'usageLimit', 'startsAt', 'expiresAt', 'status'];
        foreach (array_keys($payload) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The coupon contains an unsupported field.');
            }
        }

        $code = self::normalizeCode($payload['code'] ?? null);
        $type = $payload['discountType'] ?? null;
        if (!is_string($type) || !in_array($type, ['fixed', 'percentage'], true)) {
            throw new InvalidArgumentException('Choose a valid discount type.');
        }
        $value = CouponMoney::toMinorUnits($payload['discountValue'] ?? null, 'Discount value');
        if ($value < 1 || ($type === 'percentage' && $value > 10000)) {
            throw new InvalidArgumentException('Discount value is invalid.');
        }
        $minimum = CouponMoney::toMinorUnits($payload['minimumSubtotal'] ?? 0, 'Minimum subtotal');
        $limit = $payload['usageLimit'] ?? null;
        if ($limit === null || $limit === '' || $limit === 0 || $limit === '0') {
            $limit = null;
        } elseif ((!is_int($limit) && !is_string($limit))
            || preg_match('/^[1-9]\d{0,9}$/D', (string) $limit) !== 1
        ) {
            throw new InvalidArgumentException('Usage limit must be a positive whole number or unlimited.');
        } else {
            $limit = (int) $limit;
        }

        $timezone = new DateTimeZone('Asia/Dhaka');
        $startsAt = self::dateTime($payload['startsAt'] ?? null, $timezone, false);
        $expiresAt = self::dateTime($payload['expiresAt'] ?? null, $timezone, true);
        if ($expiresAt < $startsAt) {
            throw new InvalidArgumentException('Coupon expiry must not be before its start time.');
        }
        $status = $payload['status'] ?? null;
        if (!is_string($status) || !in_array(strtolower(trim($status)), ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Choose a valid coupon status.');
        }
        $status = strtolower(trim($status));
        if ($status === 'active'
            && $expiresAt < new DateTimeImmutable('now', $timezone)
        ) {
            throw new InvalidArgumentException('An expired coupon cannot be activated.');
        }

        return [
            'code' => $code,
            'discountType' => $type,
            'discountValueCents' => $value,
            'minimumSubtotalCents' => $minimum,
            'usageLimit' => $limit,
            'startsAt' => $startsAt,
            'expiresAt' => $expiresAt,
            'status' => $status,
        ];
    }

    private static function dateTime(mixed $value, DateTimeZone $timezone, bool $expiry): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Coupon start and expiry dates are required.');
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            $value .= $expiry ? ' 23:59:59' : ' 00:00:00';
        } else {
            $value = str_replace('T', ' ', $value);
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value) === 1) {
                $value .= ':00';
            }
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            throw new InvalidArgumentException('Coupon start and expiry must be valid Dhaka dates or date-times.');
        }

        return $date;
    }
}
