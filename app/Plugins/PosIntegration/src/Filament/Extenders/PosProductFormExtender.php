<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Extenders;

use App\Plugins\CatalogProducts\src\Contracts\ProductFormExtender;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosItemSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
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
                    Repeater::make('posMappings')
                        ->relationship()
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [
                            ...$data,
                            'linkable_type' => PosLinkType::Product->value,
                        ])
                        ->schema([
                            Select::make('branch_id')
                                ->label('الفرع (اختياري)')
                                ->helperText('اتركه فارغاً لجميع الفروع')
                                ->relationship('branch', 'name')
                                ->searchable()
                                ->preload()
                                ->distinct(),
                            PosItemSelect::make('pos_item_id')
                                ->required(),
                        ])
                        ->columns(2)
                        ->collapsible()
                        ->defaultItems(0)
                        ->addActionLabel('إضافة ربط جديد مع فرع POS'),
                ]),
        ];
    }
}
