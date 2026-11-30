<?php

declare(strict_types=1);

namespace App\Plugins\CouponsPromotions\src\Rules;

use App\Plugins\CouponsPromotions\src\DTOs\CouponContext;
use App\Plugins\CouponsPromotions\src\Models\Coupon;

final class MinOrderTotalCouponRule implements CouponRule
{
    public function check(Coupon $coupon, CouponContext $context): ?string
    {
        $conditions = $coupon->conditions;

        if (isset($conditions['min_order_total'])) {
            // Decision: Minimum order total checks against the full cart subtotal ($context->subtotal),
            // because the order total stays the order total regardless of line eligibility.
            if ($context->subtotal < (float) $conditions['min_order_total']) {
                return (string) __('coupons-promotions::messages.min_order_total', ['amount' => (string) $conditions['min_order_total']]);
            }
        }

        return null;
    }
}
