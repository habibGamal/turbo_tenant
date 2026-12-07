<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Services;

use App\Plugins\ProductOffers\src\Models\ProductOfferRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Picks the offer a product line gets. Offers never stack: of all rules valid right now
 * whose minimum quantity the line reaches, the one that takes the most money off wins.
 */
final class ProductOfferResolver
{
    /**
     * @return Collection<int, ProductOfferRule> rules valid at $now, in a stable order
     */
    public function validRules(int $productId, ?CarbonInterface $now = null): Collection
    {
        return ProductOfferRule::query()
            ->where('product_id', $productId)
            ->validAt($now ?? now())
            ->orderBy('min_quantity')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  int  $quantity  units the customer orders (packs for weighed items)
     * @return array{rule: ProductOfferRule, discount: float}|null the winning rule and the money it takes off the line
     */
    public function bestFor(int $productId, int $quantity, float $unitPrice, float $finalQuantity, ?CarbonInterface $now = null): ?array
    {
        $best = null;

        foreach ($this->validRules($productId, $now) as $rule) {
            if ($quantity < $rule->minimumQuantity()) {
                continue;
            }

            $discount = round($rule->discountPerUnit($unitPrice) * $finalQuantity, 2);

            if ($discount > 0 && ($best === null || $discount > $best['discount'])) {
                $best = ['rule' => $rule, 'discount' => $discount];
            }
        }

        return $best;
    }
}
