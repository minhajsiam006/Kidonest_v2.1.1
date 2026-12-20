<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

final class CouponPreview
{
    public static function calculate(
        ?Coupon $coupon,
        string $code,
        int $subtotalCents,
        ?int $deliveryCents,
        DateTimeImmutable $now
    ): array {
        if ($subtotalCents < 0 || ($deliveryCents !== null && $deliveryCents < 0)) {
            throw new InvalidArgumentException('Order amounts are invalid.');
        }
        $discountCents = 0;
        $valid = false;
        $error = 'The coupon is invalid or not available for this order.';
        if ($coupon !== null) {
            try {
                $discountCents = CouponEligibility::discountCents($coupon, $subtotalCents, $now);
                $valid = true;
                $error = null;
            } catch (DomainException) {
                $discountCents = 0;
            }
        }
        return [
            'valid' => $valid,
            'couponCode' => $code,
            'productSubtotal' => CouponMoney::fromMinorUnits($subtotalCents),
            'deliveryCharge' => $deliveryCents === null ? null : CouponMoney::fromMinorUnits($deliveryCents),
            'discountAmount' => CouponMoney::fromMinorUnits($discountCents),
            'payableTotal' => $deliveryCents === null
                ? null
                : CouponMoney::fromMinorUnits($subtotalCents + $deliveryCents - $discountCents),
            'error' => $error,
        ];
    }
}
