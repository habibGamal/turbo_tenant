<?php

declare(strict_types=1);

namespace App\Plugins\StoreSettings\src\Settings;

use App\Core\Contracts\SettingDefinition;
use App\Enums\SettingKey;
use App\Plugins\StoreSettings\src\Contracts\SettingsSection;
use App\Plugins\StoreSettings\src\Theme\SeasonalTheme;
use App\Plugins\StoreSettings\src\Theme\ThemePresets;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

final class StoreAppearanceSettingsSection implements SettingsSection
{
    public function pluginId(): string
    {
        return 'store-settings';
    }

    public function sort(): int
    {
        return 15;
    }

    public function tab(): Tab
    {
        return Tab::make('المظهر والألوان')
            ->icon('heroicon-o-swatch')
            ->schema([
                Section::make('السمة الجاهزة')
                    ->schema([
                        Select::make('theme.preset')
                            ->label('اختر سمة جاهزة')
                            ->options(ThemePresets::options())
                            ->placeholder('اختر سمة لتعبئة الألوان تلقائياً')
                            ->default('default')
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if (! $state) {
                                    return;
                                }

                                $preset = ThemePresets::get($state);
                                if ($preset !== null) {
                                    $set('theme.primary', $preset['primary']);
                                    $set('theme.secondary', $preset['secondary']);
                                    $set('theme.radius', $preset['radius']);
                                }
                            })
                            ->helperText('يمكنك اختيار سمة جاهزة لتعبئة الألوان ودرجة الحواف تلقائياً أو تعديلها يدوياً أدناه.'),
                    ]),

                Section::make('تخصيص الألوان والحواف')
                    ->schema([
                        Grid::make(3)->schema([
                            ColorPicker::make('theme.primary')
                                ->label('اللون الأساسي (Primary)')
                                ->nullable()
                                ->regex('/^#[0-9a-fA-F]{6}$/')
                                ->helperText('اللون الرئيسي للأزرار والعناصر التفاعلية البارزة.'),
                            ColorPicker::make('theme.secondary')
                                ->label('اللون الثانوي (Secondary)')
                                ->nullable()
                                ->regex('/^#[0-9a-fA-F]{6}$/')
                                ->helperText('اللون الثانوي للخلفيات الهادئة والبطاقات المميزة.'),
                            Select::make('theme.radius')
                                ->label('درجة انحناء الحواف (Border Radius)')
                                ->options(ThemePresets::radiusOptions())
                                ->nullable()
                                ->helperText('درجة استدارة حواف الأزرار والبطاقات وحقول الإدخال.'),
                        ]),
                    ]),

                Section::make('الثيم الموسمي')
                    ->description('زينة مؤقتة تظهر على واجهة المتجر في المواسم والأعياد، دون تغيير ألوان المتجر.')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('seasonal_theme.season')
                                ->label('الموسم')
                                ->options(SeasonalTheme::options())
                                ->default(SeasonalTheme::NONE)
                                ->selectablePlaceholder(false)
                                ->live()
                                ->helperText('اختر «عيد الميلاد ورأس السنة» لتفعيل الزينة، أو «بدون» لإيقافها.'),
                            DatePicker::make('seasonal_theme.ends_on')
                                ->label('إيقاف تلقائي بعد تاريخ')
                                ->native(false)
                                ->displayFormat('Y-m-d')
                                ->nullable()
                                ->visible(fn (Get $get): bool => ($get('seasonal_theme.season') ?? SeasonalTheme::NONE) !== SeasonalTheme::NONE)
                                ->helperText('اختياري: تختفي الزينة تلقائياً بعد نهاية هذا اليوم.'),
                        ]),
                        Grid::make(2)
                            ->visible(fn (Get $get): bool => ($get('seasonal_theme.season') ?? SeasonalTheme::NONE) !== SeasonalTheme::NONE)
                            ->schema([
                                Toggle::make('seasonal_theme.snow')
                                    ->label('تساقط الثلج')
                                    ->default(true)
                                    ->helperText('ندف ثلج خفيفة تتساقط على الصفحة، ولا تظهر لمن فعّل خيار تقليل الحركة في جهازه.'),
                                Toggle::make('seasonal_theme.greeting')
                                    ->label('شريط التهنئة')
                                    ->default(true)
                                    ->helperText('شريط تهنئة أعلى الصفحة يستطيع العميل إغلاقه.'),
                            ]),
                    ]),
            ]);
    }

    /**
     * @return list<SettingDefinition>
     */
    public function keys(): array
    {
        return [SettingKey::THEME, SettingKey::SEASONAL_THEME];
    }
}
