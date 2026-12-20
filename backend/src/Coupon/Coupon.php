<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;

final class Coupon implements JsonSerializable
{
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $discountType,
        public readonly int $discountValueCents,
        public readonly int $minimumSubtotalCents,
        public readonly ?int $usageLimit,
        public readonly int $usageCount,
        public readonly DateTimeImmutable $startsAt,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $status
    ) {
        if ($id < 1
            || preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D', $code) !== 1
            || !in_array($discountType, ['fixed', 'percentage'], true)
            || $discountValueCents < 1
            || ($discountType === 'percentage' && $discountValueCents > 10000)
            || $minimumSubtotalCents < 0
            || ($usageLimit !== null && ($usageLimit < 1 || $usageCount > $usageLimit))
            || $usageCount < 0
            || !in_array($status, ['active', 'inactive'], true)
        ) {
            throw new InvalidArgumentException('Coupon data is invalid.');
        }
        if ($expiresAt < $startsAt) {
            throw new InvalidArgumentException('Coupon expiry must not be before its start time.');
        }
    }

    public static function fromRow(array $row): self
    {
        $timezone = new DateTimeZone('Asia/Dhaka');

        return new self(
            (int) $row['id'],
            (string) $row['code'],
            (string) $row['discount_type'],
            (string) $row['discount_type'] === 'percentage'
                ? (int) round((float) $row['discount_value'] * 100)
                : CouponMoney::toMinorUnits($row['discount_value'], 'Coupon discount'),
            CouponMoney::toMinorUnits($row['minimum_subtotal'], 'Minimum subtotal'),
            $row['usage_limit'] === null ? null : (int) $row['usage_limit'],
            (int) $row['usage_count'],
            new DateTimeImmutable((string) $row['starts_at'], $timezone),
            new DateTimeImmutable((string) $row['expires_at'], $timezone),
            (string) $row['status']
        );
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'discountType' => $this->discountType,
            'discountValue' => $this->discountType === 'percentage'
                ? $this->discountValueCents / 100
                : CouponMoney::fromMinorUnits($this->discountValueCents),
            'minimumSubtotal' => CouponMoney::fromMinorUnits($this->minimumSubtotalCents),
            'usageLimit' => $this->usageLimit,
            'usageCount' => $this->usageCount,
            'startsAt' => $this->startsAt->setTimezone(new DateTimeZone('Asia/Dhaka'))->format('Y-m-d H:i:s'),
            'expiresAt' => $this->expiresAt->setTimezone(new DateTimeZone('Asia/Dhaka'))->format('Y-m-d H:i:s'),
            'status' => $this->status,
        ];
    }
}
