<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Extenders;

use App\Plugins\CatalogProducts\src\Contracts\ProductFormExtender;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;

final class PosProductFormExtender implements ProductFormExtender
{
    public function pluginId(): string
    {
        return 'pos-integration';
    }

    /**
     * @return array<Tab>
     */
    public function tabs(): array
    {
        return [
            Tab::make('ربط نقطة البيع (POS)')
                ->icon('heroicon-o-computer-desktop')
                ->schema([
                    Section::make('الربط مع نقطة البيع')
                        ->schema([PosLinksGrid::forType(PosLinkType::Product)]),
                ]),
        ];
    }
}
