<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Sections\SectionPick;

/**
 * Feeds products into automatic storefront sections (tag `catalog.section-sources`).
 * Several active sources may serve one section type; their picks are merged, the best
 * score per product kept, and the result ranked by score.
 */
interface SectionProductSource extends PluginContribution
{
    public function sectionType(): SectionType;

    /**
     * @return list<SectionPick> active products only, at most about $limit of them
     */
    public function picks(int $limit): array;
}
