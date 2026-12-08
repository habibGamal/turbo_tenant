<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Settings;

use App\Core\Contracts\SettingDefinition;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\StoreSettings\src\Contracts\SettingsSection;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

final class PosSettingsSection implements SettingsSection
{
    public function pluginId(): string
    {
        return 'pos-integration';
    }

    public function sort(): int
    {
        return 40;
    }

    public function tab(): Tab
    {
        return Tab::make('نظام نقاط البيع (POS)')
            ->icon('heroicon-o-calculator')
            ->schema([
                Section::make('إعدادات الربط مع POS')->schema([
                    Select::make(PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID->value)
                        ->label('فرع مصدر المنتجات')
                        ->options(fn (): array => Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->native(false)
                        ->live()
                        ->helperText('يُستورد منه الكتالوج وتُقارن معه الأسعار، ويُستخدم رابطه ومفتاحه المحفوظان في الفرع'),
                    Section::make('رابط ومفتاح المستودع (قديم)')
                        ->description('إعداد قديم: اختر فرع مصدر المنتجات بدلاً منه')
                        ->visible(fn (Get $get): bool => blank($get(PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID->value)))
                        ->schema([
                            TextInput::make(PosSettingKey::PRODUCTS_REPO_LINK->value)
                                ->label('رابط مستودع المنتجات')
                                ->url()
                                ->maxLength(255)
                                ->helperText('الرابط الأساسي لنقطة البيع التي يُستورد منها الكتالوج'),
                            TextInput::make(PosSettingKey::PRODUCTS_REPO_API_KEY->value)
                                ->label('مفتاح API لمستودع المنتجات')
                                ->password()
                                ->revealable()
                                ->maxLength(255)
                                ->helperText('انسخه من نقطة البيع الرئيسية: الإعدادات › إدارة الفروع › مفتاح الربط (API) › «مفتاح API للموقع والفروع». يُرسل في ترويسة X-Api-Key'),
                        ]),
                ]),
            ]);
    }

    /**
     * @return list<SettingDefinition>
     */
    public function keys(): array
    {
        return [
            PosSettingKey::PRODUCTS_REPO_LINK,
            PosSettingKey::PRODUCTS_REPO_API_KEY,
            PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID,
        ];
    }
}
