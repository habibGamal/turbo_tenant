<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;
use Filament\Schemas\Components\Component;

/**
 * Adds components to the variant (size) create/edit modal of the product's variants relation
 * manager. Tag: `catalog.product-variant.form`.
 *
 * Components that save to their own tables do so through `saveRelationshipsUsing`, which runs
 * after the variant is created or updated.
 */
interface ProductVariantFormExtender extends PluginContribution
{
    /**
     * @return array<Component>
     */
    public function components(): array;
}
