<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Filament\Extenders;

use App\Plugins\CatalogProducts\src\Contracts\ProductFormExtender;
use App\Plugins\ProductOffers\src\Enums\OfferDiscountType;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;

final class ProductOffersFormExtender implements ProductFormExtender
{
    public function pluginId(): string
    {
        return 'product-offers';
    }

    /**
     * @return array<Tab>
     */
    public function tabs(): array
    {
        return [
            Tab::make('العروض')
                ->icon('heroicon-o-tag')
                ->schema([
                    Text::make('تُطبَّق العروض تلقائياً في السلة وعند إتمام الطلب. إذا انطبق أكثر من عرض على المنتج في وقت واحد فيُطبَّق العرض الأكبر خصماً فقط، ولا تُجمع العروض.'),
                    Repeater::make('offerRules')
                        ->label('قواعد العروض')
                        ->relationship()
                        ->schema([
                            TextInput::make('label')
                                ->label('نص العرض (اختياري)')
                                ->maxLength(120)
                                ->placeholder('يُولَّد تلقائياً إن تُرك فارغاً'),
                            Select::make('discount_type')
                                ->label('نوع الخصم')
                                ->options(collect(OfferDiscountType::cases())->mapWithKeys(fn (OfferDiscountType $type): array => [$type->value => $type->label()])->all())
                                ->default(OfferDiscountType::Percent->value)
                                ->required()
                                ->live(),
                            TextInput::make('discount_value')
                                ->label('قيمة الخصم')
                                ->numeric()
                                ->minValue(0.01)
                                ->maxValue(fn (callable $get) => $get('discount_type') === OfferDiscountType::Percent->value ? 100 : 99999.99)
                                ->suffix(fn (callable $get) => $get('discount_type') === OfferDiscountType::Percent->value ? '%' : 'لكل وحدة')
                                ->required(),
                            TextInput::make('min_quantity')
                                ->label('الحد الأدنى للكمية لتفعيل العرض')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(99)
                                ->default(1)
                                ->required()
                                ->helperText('1 = العرض ساري على أي كمية. 2 = يسري عند طلب وحدتين أو أكثر.'),
                            DateTimePicker::make('starts_at')
                                ->label('يبدأ في (اختياري)')
                                ->seconds(false),
                            DateTimePicker::make('ends_at')
                                ->label('ينتهي في (اختياري)')
                                ->seconds(false)
                                ->after('starts_at'),
                            Toggle::make('is_active')
                                ->label('مفعّل')
                                ->default(true),
                        ])
                        ->columns(2)
                        ->collapsible()
                        ->defaultItems(0)
                        ->addActionLabel('إضافة عرض'),
                ]),
        ];
    }
}
