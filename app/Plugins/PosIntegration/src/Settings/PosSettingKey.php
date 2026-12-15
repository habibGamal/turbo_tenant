<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Settings;

use App\Core\Contracts\SettingDefinition;
use App\Core\Contracts\SettingType;

enum PosSettingKey: string implements SettingDefinition
{
    case PRODUCTS_REPO_LINK = 'products_repo_link';
    case PRODUCTS_REPO_API_KEY = 'products_repo_api_key';
    case PRODUCTS_SOURCE_BRANCH_ID = 'products_source_branch_id';

    public function defaultValue(): mixed
    {
        return match ($this) {
            self::PRODUCTS_REPO_LINK => null,
            self::PRODUCTS_REPO_API_KEY => null,
            self::PRODUCTS_SOURCE_BRANCH_ID => null,
        };
    }

    public function type(): SettingType
    {
        return match ($this) {
            self::PRODUCTS_SOURCE_BRANCH_ID => SettingType::Number,
            default => SettingType::Text,
        };
    }
}
