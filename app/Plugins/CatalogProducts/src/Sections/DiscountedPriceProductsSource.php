<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Sections;

use App\Plugins\CatalogProducts\src\Contracts\SectionProductSource;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Models\Product;

/**
 * Active products whose price after discount is below their base price,
 * scored by the discount percentage.
 */
final class DiscountedPriceProductsSource implements SectionProductSource
{
    public function pluginId(): string
    {
        return 'catalog-products';
    }

    public function sectionType(): SectionType
    {
        return SectionType::Discounted;
    }

    public function picks(int $limit): array
    {
        return Product::query()
            ->where('is_active', true)
            ->whereNotNull('price_after_discount')
            ->where('base_price', '>', 0)
            ->whereColumn('price_after_discount', '<', 'base_price')
            ->orderByRaw('(base_price - price_after_discount) / base_price DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'base_price', 'price_after_discount'])
            ->map(fn (Product $product): SectionPick => new SectionPick(
                (int) $product->id,
                round(($product->base_price - (float) $product->price_after_discount) / $product->base_price * 100, 4),
            ))
            ->values()
            ->all();
    }
}
