<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Contributors;

use App\Core\Plugins\Contracts\FormComponentContributor;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use Filament\Schemas\Components\Section;

final class PosPackageMappingFormContributor implements FormComponentContributor
{
    public function pluginId(): string
    {
        return 'pos-integration';
    }

    /**
     * @return array<Section>
     */
    public function components(): array
    {
        return [
            Section::make('ربط نقطة البيع (POS)')
                ->schema([
                    PosLinksGrid::forType(PosLinkType::Package),
                ]),
        ];
    }
}
