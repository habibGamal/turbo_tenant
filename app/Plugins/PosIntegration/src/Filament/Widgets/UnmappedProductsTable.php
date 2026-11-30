<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Widgets;

use App\Plugins\CatalogProducts\src\Filament\Resources\Products\ProductResource;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\PosIntegration\src\Filament\Actions\OrderDeliveryActions;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;
use App\Plugins\PosIntegration\src\Services\PosLinkChecker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Active products with no POS link (ADR 0003). Customers cannot order them
 * while the store maps products to the POS, so staff should link them.
 */
final class UnmappedProductsTable extends BaseWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return OrderDeliveryActions::authorized()
            && app(PosLinkChecker::class)->isEnforced()
            && self::unmappedQuery()->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('منتجات غير مربوطة بنقطة البيع')
            ->description('لا يمكن للعملاء طلب هذه المنتجات حتى يتم ربطها بصنف في نقطة البيع.')
            ->query(self::unmappedQuery()->orderBy('name'))
            ->recordUrl(
                fn (Product $record): ?string => class_exists(ProductResource::class)
                    ? ProductResource::getUrl('edit', ['record' => $record])
                    : null
            )
            ->columns([
                TextColumn::make('name_ar')
                    ->label('المنتج')
                    ->state(fn (Product $record): string => (string) ($record->name_ar ?: $record->name))
                    ->searchable(['name', 'name_ar']),
                TextColumn::make('base_price')
                    ->label('السعر')
                    ->numeric(2),
            ]);
    }

    /**
     * @return Builder<Product>
     */
    private static function unmappedQuery(): Builder
    {
        return Product::query()
            ->where('is_active', true)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from((new ProductPosMapping())->getTable())
                ->whereColumn('product_pos_mappings.product_id', 'products.id')
                ->whereNull('product_pos_mappings.extra_option_item_id'));
    }
}
