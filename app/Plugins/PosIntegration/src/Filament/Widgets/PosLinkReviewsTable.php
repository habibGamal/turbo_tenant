<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Widgets;

use App\Core\Plugins\Contracts\LineReferenceCatalog;
use App\Core\Plugins\Services\PluginContributions;
use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\ProductVariant;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Actions\OrderDeliveryActions;
use App\Plugins\PosIntegration\src\Models\PosLinkReview;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Old POS mappings the move to pos_links could not carry over safely (a size that does not
 * belong to its product, two different links for the same add-on and branch, an item that no
 * longer exists). Staff check each one and mark it «تم». Hidden when nothing is left.
 */
final class PosLinkReviewsTable extends BaseWidget
{
    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return OrderDeliveryActions::authorized() && self::pendingQuery()->exists();
    }

    /**
     * Name of the linked thing, or a note that it no longer exists.
     */
    public static function itemName(PosLinkReview $review): string
    {
        $id = $review->linkable_id;
        $name = null;

        if ($id !== null) {
            $name = match ($review->linkable_type) {
                PosLinkType::Product->value => self::productName(Product::query()->find($id)),
                PosLinkType::Variant->value => self::variantName(ProductVariant::query()->with('product')->find($id)),
                PosLinkType::ExtraItem->value => self::displayName(ExtraOptionItem::query()->find($id)),
                default => self::lineReferenceName((string) $review->linkable_type, $id),
            };
        }

        return $name ?? 'عنصر محذوف (#'.($id ?? '—').')';
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('روابط تحتاج مراجعة')
            ->description('روابط قديمة لنقطة البيع لم يتم نقلها تلقائياً لأن بياناتها غير متسقة. راجعها ثم اضغط «تم».')
            ->query(self::pendingQuery()->latest('id'))
            ->columns([
                TextColumn::make('item')
                    ->label('العنصر')
                    ->state(fn (PosLinkReview $record): string => self::itemName($record)),
                TextColumn::make('reason')
                    ->label('السبب')
                    ->state(fn (PosLinkReview $record): string => PosLinkReview::reasonLabel($record->reason))
                    ->wrap(),
                TextColumn::make('branch')
                    ->label('الفرع')
                    ->state(fn (PosLinkReview $record): string => $record->branch->name ?? 'جميع الفروع'),
                TextColumn::make('pos_item_id')
                    ->label('رقم نقطة البيع')
                    ->copyable(),
            ])
            ->recordActions([
                Action::make('resolve')
                    ->label('تم')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->action(fn (PosLinkReview $record) => $record->forceFill(['resolved_at' => now()])->save()),
            ]);
    }

    /**
     * @return Builder<PosLinkReview>
     */
    private static function pendingQuery(): Builder
    {
        return PosLinkReview::query()->whereNull('resolved_at');
    }

    private static function displayName(?object $model): ?string
    {
        if ($model === null) {
            return null;
        }

        foreach ([$model->name_ar ?? null, $model->name ?? null] as $name) {
            if (filled($name)) {
                return (string) $name;
            }
        }

        return null;
    }

    private static function productName(?Product $product): ?string
    {
        return self::displayName($product);
    }

    private static function variantName(?ProductVariant $variant): ?string
    {
        if ($variant === null) {
            return null;
        }

        $own = self::displayName($variant);
        $product = self::displayName($variant->product);

        return $product !== null && $own !== null ? $product.' - '.$own : ($own ?? $product);
    }

    private static function lineReferenceName(string $lineType, int $id): ?string
    {
        try {
            /** @var list<LineReferenceCatalog> $providers */
            $providers = app(PluginContributions::class)->active('catalog.line-references');
        } catch (Throwable) {
            return null;
        }

        foreach ($providers as $provider) {
            if ($provider->lineType() === $lineType) {
                return $provider->labelsFor([$id])[$id] ?? null;
            }
        }

        return null;
    }
}
