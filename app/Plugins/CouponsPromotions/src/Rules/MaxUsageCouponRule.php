<?php

declare(strict_types=1);

namespace App\Plugins\CouponsPromotions\src\Rules;

use App\Plugins\CouponsPromotions\src\DTOs\CouponContext;
use App\Plugins\CouponsPromotions\src\Models\Coupon;

final class MaxUsageCouponRule implements CouponRule
{
    public function check(Coupon $coupon, CouponContext $context): ?string
    {
        if ($coupon->max_usage !== null && $coupon->usage_count >= $coupon->max_usage) {
            return (string) __('coupons-promotions::messages.max_usage_reached');
        }

        return null;
    }
}
