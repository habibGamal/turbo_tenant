<?php

declare(strict_types=1);

namespace App\Plugins\CartEngine\src\DTOs;

/**
 * Money a plugin takes off a product line (e.g. a product offer).
 */
final readonly class CartLineAdjustment
{
    public function __construct(
        public float $discount,
        public string $label,
    ) {}
}
