<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services;

use App\Plugins\PosIntegration\src\Enums\PosLinkType;

/**
 * Decides whether a website product can reach the POS (ADR 0003): a product is
 * linked when it has a general POS link or one for the branch serving the
 * order. A variant without its own link uses the product's link.
 *
 * Blocking only applies once the store maps products to the POS at all, so a
 * store that does not use the POS link is never blocked.
 */
final class PosLinkChecker
{
    public const UNAVAILABLE = 'هذا المنتج غير متاح حالياً.';

    private ?bool $enforced = null;

    public function __construct(private readonly PosLinkRepository $links) {}

    public function isEnforced(): bool
    {
        return $this->enforced ??= $this->links->hasAny(PosLinkType::Product);
    }

    /**
     * With no branch (add to cart, before a branch is chosen) any link counts;
     * with a branch, only a general link or that branch's link counts.
     */
    public function isProductLinked(int $productId, ?int $variantId = null, ?int $branchId = null): bool
    {
        // The product's own link covers every variant; a variant link covers that variant.
        return $this->links->hasLink(PosLinkType::Product, $productId, $branchId)
            || ($variantId !== null && $this->links->hasLink(PosLinkType::Variant, $variantId, $branchId));
    }

    public function isLineMapped(string $lineType, int $referenceId, ?int $branchId = null): bool
    {
        return $this->links->hasLink($lineType, $referenceId, $branchId);
    }
}
