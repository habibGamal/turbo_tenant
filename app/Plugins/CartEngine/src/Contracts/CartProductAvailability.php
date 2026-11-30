<?php

declare(strict_types=1);

namespace App\Plugins\CartEngine\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;

/**
 * Lets another plugin refuse a product at add-to-cart time without CartEngine
 * depending on it (e.g. pos-integration refuses products with no POS link).
 *
 * Collected through PluginContributions under the tag 'cart-engine.product-availability'.
 */
interface CartProductAvailability extends PluginContribution
{
    /**
     * Null when the product (and variant) may be added; otherwise the reason shown to the customer.
     */
    public function unavailableReason(int $productId, ?int $variantId): ?string;
}
