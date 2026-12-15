<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Extenders;

use App\Plugins\CatalogProducts\src\Contracts\ProductVariantFormExtender;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use Filament\Schemas\Components\Section;

final class PosProductVariantFormExtender implements ProductVariantFormExtender
{
    public function pluginId(): string
    {
        return 'pos-integration';
    }

    /**
     * @return array<\Filament\Schemas\Components\Component>
     */
    public function components(): array
    {
        return [
            Section::make('الربط مع نقطة البيع')
                ->schema([
                    PosLinksGrid::forType(PosLinkType::Variant)
                        ->note('إذا تُرك فارغاً يُرسل رقم المنتج ويُكتب الحجم في الملاحظات'),
                ])
                ->columnSpanFull(),
        ];
    }
}
