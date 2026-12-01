<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services;

use App\Plugins\CatalogProducts\src\Contracts\ProductCatalogUpdater;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;

/**
 * Receives the catalog push from the products-source POS (ADR 0003): a change of
 * base price or on/off for one POS item updates EVERY website product linked to it.
 * Variant and add-on links are left alone (their price lives on the variant/add-on).
 */
final readonly class PosCatalogPushReceiver
{
    public function __construct(private ProductCatalogUpdater $updater) {}

    /**
     * @param  list<array{productRef: string, price?: float|int|string|null, isActive?: bool|null}>  $items
     * @return array{updated: int, unchanged: int, unlinked: list<string>}
     */
    public function apply(array $items): array
    {
        $updated = 0;
        $unchanged = 0;
        $unlinked = [];

        foreach ($items as $item) {
            $productIds = ProductPosMapping::query()
                ->where('pos_item_id', $item['productRef'])
                ->whereNotNull('product_id')
                ->whereNull('variant_id')
                ->whereNull('extra_option_item_id')
                ->distinct()
                ->pluck('product_id');

            if ($productIds->isEmpty()) {
                $unlinked[] = $item['productRef'];

                continue;
            }

            $price = array_key_exists('price', $item) && $item['price'] !== null ? (float) $item['price'] : null;
            $active = array_key_exists('isActive', $item) && $item['isActive'] !== null ? (bool) $item['isActive'] : null;

            foreach ($productIds as $productId) {
                $this->updater->apply((int) $productId, $price, $active) ? $updated++ : $unchanged++;
            }
        }

        return ['updated' => $updated, 'unchanged' => $unchanged, 'unlinked' => $unlinked];
    }
}
