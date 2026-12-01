<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Contracts;

/**
 * Applies a catalog change pushed by the products-source POS (ADR 0003): the base
 * price and whether the product is on sale. A discount set on the website is kept.
 */
interface ProductCatalogUpdater
{
    /**
     * @return bool true when something changed
     */
    public function apply(int $productId, ?float $basePrice, ?bool $isActive): bool;
}
