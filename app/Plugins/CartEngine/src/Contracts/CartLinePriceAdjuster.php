<?php

declare(strict_types=1);

namespace App\Plugins\CartEngine\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;
use App\Plugins\CartEngine\src\DTOs\CartLineAdjustment;
use App\Plugins\CartEngine\src\Models\CartItem;

/**
 * Lets another plugin reduce the price of a product line (e.g. product-offers applies
 * time-limited and quantity-tier offers) without CartEngine depending on it.
 *
 * Collected through PluginContributions under the tag 'cart-engine.price-adjusters'.
 * Runs on every cart read, so the price always reflects the rules active right now.
 * The first adjuster that returns an adjustment wins; adjusters do not stack.
 */
interface CartLinePriceAdjuster extends PluginContribution
{
    /**
     * @param  float  $listSubtotal  the line price before any adjustment, extras included
     * @param  float  $unitPrice  the product (or variant) unit price, extras excluded
     * @param  float  $finalQuantity  units sold (weight x multiplier for weighed items)
     */
    public function adjust(CartItem $item, float $listSubtotal, float $unitPrice, float $finalQuantity): ?CartLineAdjustment;
}
