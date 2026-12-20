<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DomainException;

final class CouponEligibility
{
    public static function discountCents(Coupon $coupon, int $subtotalCents, DateTimeImmutable $now): int
    {
        if ($subtotalCents < $coupon->minimumSubtotalCents
            || $coupon->status !== 'active'
            || $now < $coupon->startsAt
            || $now > $coupon->expiresAt
            || ($coupon->usageLimit !== null && $coupon->usageCount >= $coupon->usageLimit)
        ) {
            throw new DomainException('The coupon is invalid or not available for this order.');
        }
        $discount = $coupon->discountType === 'fixed'
            ? $coupon->discountValueCents
            : intdiv(($subtotalCents * $coupon->discountValueCents) + 5000, 10000);

        return min($discount, $subtotalCents);
    }
}
