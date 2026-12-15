<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Extenders;

use App\Plugins\CatalogProducts\src\Contracts\ExtraOptionFormExtender;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use Filament\Forms\Components\Radio;

final class PosExtraOptionFormExtender implements ExtraOptionFormExtender
{
    public function pluginId(): string
    {
        return 'pos-integration';
    }

    /**
     * @return array<\Filament\Schemas\Components\Component>
     */
    public function itemComponents(): array
    {
        return [
            Radio::make('pos_mapping_type')
                ->options([
                    'pos_item' => 'عنصر POS',
                    'notes' => 'ملاحظات',
                ])
                ->default('pos_item')
                ->inline()
                ->required()
                ->label('نوع ربط POS')
                ->live(),
            PosLinksGrid::forType(PosLinkType::ExtraItem)
                ->visible(fn (callable $get): bool => $get('pos_mapping_type') === 'pos_item'),
        ];
    }
}
