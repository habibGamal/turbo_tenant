<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Catalog;

use App\Plugins\CatalogProducts\src\Contracts\ProductDetailsContributor;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\ProductOffers\src\Models\ProductOfferRule;
use App\Plugins\ProductOffers\src\Services\ProductOfferResolver;

/**
 * Puts the offers valid right now on the product API so the storefront can show them.
 */
final class ProductOffersContributor implements ProductDetailsContributor
{
    public function __construct(private readonly ProductOfferResolver $resolver) {}

    public function pluginId(): string
    {
        return 'product-offers';
    }

    public function contribute(Product $product): array
    {
        return [
            'offers' => $this->resolver->validRules((int) $product->id)
                ->map(fn (ProductOfferRule $rule): array => [
                    'id' => $rule->id,
                    'label' => $rule->displayLabel(),
                    'discount_type' => $rule->discount_type->value,
                    'discount_value' => $rule->discount_value,
                    'min_quantity' => $rule->minimumQuantity(),
                    'ends_at' => $rule->ends_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }
}
