<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Services;

use App\Plugins\CatalogProducts\src\Contracts\ProductCatalogUpdater;
use App\Plugins\CatalogProducts\src\Models\Product;

final class ProductCatalogUpdaterService implements ProductCatalogUpdater
{
    public function apply(int $productId, ?float $basePrice, ?bool $isActive): bool
    {
        $product = Product::query()->find($productId);
        if ($product === null) {
            return false;
        }

        $changes = [];

        if ($basePrice !== null && (float) $product->base_price !== $basePrice) {
            // No website discount (price after discount = old base price): follow the new price.
            // A website discount stays as it is.
            if ((float) $product->price_after_discount === (float) $product->base_price
                || $product->price_after_discount === null) {
                $changes['price_after_discount'] = $basePrice;
            }
            $changes['base_price'] = $basePrice;
        }

        if ($isActive !== null && (bool) $product->is_active !== $isActive) {
            $changes['is_active'] = $isActive;
        }

        if ($changes === []) {
            return false;
        }

        $product->update($changes);

        return true;
    }
}
