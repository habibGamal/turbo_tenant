<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services\POS\Contracts;

use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderItem;

interface POSProductResolverInterface
{
    /**
     * Return a new resolver with the POS links of the whole order preloaded.
     */
    public function withLinksForOrder(Order $order): static;

    /**
     * Resolve POS item structure for an order item according to posRefObj specifications.
     *
     * @return array{
     *     quantity: float|int,
     *     notes: string,
     *     posRefObj: array<int, array{productRef: string, quantity: float|int}>
     * }|null
     */
    public function resolveOrderItem(OrderItem $item, ?int $branchId): ?array;

    /**
     * POS lines for the mapped add-ons of a product line.
     *
     * @return list<array{quantity: float|int, notes: string, posRefObj: array<int, array{productRef: string, quantity: int}>}>
     */
    public function resolveExtraLines(OrderItem $item, ?int $branchId): array;
}
