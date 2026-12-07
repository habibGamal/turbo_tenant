<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Catalog;

use App\Plugins\CatalogProducts\src\Contracts\SectionProductSource;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Sections\SectionPick;
use App\Plugins\ProductOffers\src\Enums\OfferDiscountType;
use App\Plugins\ProductOffers\src\Models\ProductOfferRule;

/**
 * Active products with an offer valid right now, for the «خصومات» section.
 * Each product is scored by its biggest offer as a percentage of its price and
 * carries that offer's label as the card badge.
 */
final class OfferedProductsSource implements SectionProductSource
{
    public function pluginId(): string
    {
        return 'product-offers';
    }

    public function sectionType(): SectionType
    {
        return SectionType::Discounted;
    }

    public function picks(int $limit): array
    {
        $rules = ProductOfferRule::query()
            ->validAt(now())
            ->whereHas('product', fn ($query) => $query->where('is_active', true))
            ->with('product:id,base_price,price_after_discount')
            ->orderBy('min_quantity')
            ->orderBy('id')
            ->get();

        /** @var array<int, SectionPick> $best */
        $best = [];
        foreach ($rules as $rule) {
            $product = $rule->product;
            if (! $product instanceof Product) {
                continue;
            }

            $score = $this->percentOff($rule, (float) $product->price);
            if ($score <= 0) {
                continue;
            }

            $productId = (int) $product->id;
            if (! isset($best[$productId]) || $score > $best[$productId]->score) {
                $best[$productId] = new SectionPick($productId, $score, $rule->displayLabel());
            }
        }

        usort($best, fn (SectionPick $a, SectionPick $b): int => [$b->score, $a->productId] <=> [$a->score, $b->productId]);

        return array_slice($best, 0, $limit);
    }

    private function percentOff(ProductOfferRule $rule, float $price): float
    {
        if ($rule->discount_type === OfferDiscountType::Percent) {
            return min(100.0, (float) $rule->discount_value);
        }

        return $price > 0 ? round($rule->discountPerUnit($price) / $price * 100, 4) : 0.0;
    }
}
