<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Enums;

enum OfferDiscountType: string
{
    case Percent = 'percent';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::Percent => 'نسبة مئوية',
            self::Fixed => 'مبلغ ثابت',
        };
    }
}
