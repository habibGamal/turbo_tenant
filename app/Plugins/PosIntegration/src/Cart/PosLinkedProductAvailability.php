<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Cart;

use App\Plugins\CartEngine\src\Contracts\CartProductAvailability;
use App\Plugins\PosIntegration\src\Services\PosLinkChecker;

/** Refuses products with no POS link at add-to-cart time (ADR 0003). */
final readonly class PosLinkedProductAvailability implements CartProductAvailability
{
    public function __construct(private PosLinkChecker $checker) {}

    public function pluginId(): string
    {
        return 'pos-integration';
    }

    public function unavailableReason(int $productId, ?int $variantId): ?string
    {
        if (! $this->checker->isEnforced()) {
            return null;
        }

        return $this->checker->isProductLinked($productId, $variantId) ? null : PosLinkChecker::UNAVAILABLE;
    }
}
