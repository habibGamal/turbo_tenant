<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Sections;

use App\Plugins\CatalogProducts\src\Contracts\SectionProductSource;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Models\Product;

/**
 * The most recently added active products.
 */
final class NewestProductsSource implements SectionProductSource
{
    public function pluginId(): string
    {
        return 'catalog-products';
    }

    public function sectionType(): SectionType
    {
        return SectionType::Newest;
    }

    public function picks(int $limit): array
    {
        return Product::query()
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->values()
            ->map(fn (int $id, int $index): SectionPick => new SectionPick($id, (float) ($limit - $index)))
            ->all();
    }
}
