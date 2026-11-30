<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services;

use App\Plugins\PosIntegration\src\Models\PosLineMapping;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;

/**
 * Decides whether a website product can reach the POS (ADR 0003): a product is
 * linked when it has a general POS mapping or one for the branch serving the
 * order. A variant without its own mapping uses the product's mapping.
 *
 * Blocking only applies once the store maps products to the POS at all, so a
 * store that does not use the POS link is never blocked.
 */
final class PosLinkChecker
{
    public const UNAVAILABLE = 'هذا المنتج غير متاح حالياً.';

    private ?bool $enforced = null;

    public function isEnforced(): bool
    {
        return $this->enforced ??= ProductPosMapping::query()->whereNotNull('product_id')->exists();
    }

    /**
     * With no branch (add to cart, before a branch is chosen) any link counts;
     * with a branch, only a general link or that branch's link counts.
     */
    public function isProductLinked(int $productId, ?int $variantId = null, ?int $branchId = null): bool
    {
        $query = ProductPosMapping::query()
            ->where('product_id', $productId)
            ->whereNull('extra_option_item_id')
            ->when($branchId !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId)));

        // The product's own mapping covers every variant; a variant mapping covers that variant.
        $query->where(fn ($q) => $q->whereNull('variant_id')->when($variantId !== null, fn ($q) => $q->orWhere('variant_id', $variantId)));

        return $query->exists();
    }

    public function isLineMapped(string $lineType, int $referenceId, ?int $branchId = null): bool
    {
        return PosLineMapping::query()
            ->where('line_type', $lineType)
            ->where('line_reference_id', $referenceId)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId !== null, fn ($q) => $q->orWhere('branch_id', $branchId)))
            ->exists();
    }
}
