<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Sections;

/**
 * One product an automatic section source suggests. A higher score ranks it earlier;
 * the badge, when given, is shown on the product card (for example an offer label).
 */
final readonly class SectionPick
{
    public function __construct(
        public int $productId,
        public float $score,
        public ?string $badge = null,
    ) {}
}
