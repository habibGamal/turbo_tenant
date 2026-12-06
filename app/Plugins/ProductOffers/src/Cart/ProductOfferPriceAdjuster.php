<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Cart;

use App\Plugins\CartEngine\src\Contracts\CartLinePriceAdjuster;
use App\Plugins\CartEngine\src\DTOs\CartLineAdjustment;
use App\Plugins\CartEngine\src\Models\CartItem;
use App\Plugins\ProductOffers\src\Services\ProductOfferResolver;

final class ProductOfferPriceAdjuster implements CartLinePriceAdjuster
{
    public function __construct(private readonly ProductOfferResolver $resolver) {}

    public function pluginId(): string
    {
        return 'product-offers';
    }

    public function adjust(CartItem $item, float $listSubtotal, float $unitPrice, float $finalQuantity): ?CartLineAdjustment
    {
        if (! $item->isProductLine() || $item->product_id === null) {
            return null;
        }

        // Weighed items are counted in packs (the weight multiplier), everything else in units.
        $quantity = $item->product?->sell_by_weight
            ? (int) $item->weight_multiplier
            : (int) floor((float) $item->quantity);

        $best = $this->resolver->bestFor((int) $item->product_id, $quantity, $unitPrice, $finalQuantity);

        return $best === null
            ? null
            : new CartLineAdjustment($best['discount'], $best['rule']->displayLabel());
    }
}
