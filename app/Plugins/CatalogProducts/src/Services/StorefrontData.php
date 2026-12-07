<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Services;

use App\Core\Plugins\Services\PluginContributions;
use App\Plugins\CatalogProducts\src\Contracts\SectionProductSource;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Http\Resources\CategoryResource;
use App\Plugins\CatalogProducts\src\Http\Resources\SectionResource;
use App\Plugins\CatalogProducts\src\Models\Category;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\Section;
use App\Plugins\CatalogProducts\src\Sections\SectionPick;
use Illuminate\Database\Eloquent\Collection;

final class StorefrontData
{
    public const int PRODUCTS_PER_SECTION = 12;

    public function __construct(private readonly PluginContributions $pluginContributions) {}

    /**
     * Active sections with their products. Automatic sections are filled from the
     * active section sources; any section left without products is dropped, so the
     * storefront never shows an empty «الأكثر مبيعًا» or «خصومات» section.
     */
    public function sections(): array
    {
        $sections = Section::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $manual = $sections->filter(fn (Section $section): bool => ! $section->type->isAutomatic());
        $manual->load(['products' => function ($query) {
            $query->where('is_active', true)
                ->with(['category:id,name,name_ar'])
                ->withCount('variants')
                ->limit(self::PRODUCTS_PER_SECTION);
        }]);

        $automatic = [];
        foreach ($sections as $section) {
            if ($section->type->isAutomatic()) {
                $automatic[$section->type->value] ??= $this->automaticProducts($section->type);
                $section->setRelation('products', $automatic[$section->type->value]);
            }
        }

        $visible = $sections
            ->filter(fn (Section $section): bool => $section->products->isNotEmpty())
            ->values();

        return SectionResource::collection($visible)->resolve();
    }

    public function categories(): array
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'name_ar', 'description', 'image', 'sort_order']);

        return CategoryResource::collection($categories)->resolve();
    }

    /**
     * @return Collection<int, Product> ranked products, each with a `section_badge` attribute
     */
    private function automaticProducts(SectionType $type): Collection
    {
        /** @var array<int, SectionPick> $picks */
        $picks = [];
        foreach ($this->pluginContributions->active('catalog.section-sources') as $source) {
            if (! $source instanceof SectionProductSource || $source->sectionType() !== $type) {
                continue;
            }

            foreach ($source->picks(self::PRODUCTS_PER_SECTION) as $pick) {
                $current = $picks[$pick->productId] ?? null;
                if ($current === null || $pick->score > $current->score) {
                    $picks[$pick->productId] = new SectionPick($pick->productId, $pick->score, $pick->badge ?? $current?->badge);
                } elseif ($current->badge === null && $pick->badge !== null) {
                    $picks[$pick->productId] = new SectionPick($current->productId, $current->score, $pick->badge);
                }
            }
        }

        if ($picks === []) {
            return new Collection();
        }

        uasort($picks, fn (SectionPick $a, SectionPick $b): int => [$b->score, $a->productId] <=> [$a->score, $b->productId]);
        $picks = array_slice($picks, 0, self::PRODUCTS_PER_SECTION, true);

        $products = Product::query()
            ->whereIn('id', array_keys($picks))
            ->where('is_active', true)
            ->with(['category:id,name,name_ar'])
            ->withCount('variants')
            ->get()
            ->keyBy('id');

        $ranked = new Collection();
        foreach ($picks as $productId => $pick) {
            $product = $products->get($productId);
            if ($product instanceof Product) {
                $product->setAttribute('section_badge', $pick->badge);
                $ranked->push($product);
            }
        }

        return $ranked;
    }
}
