<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Catalog;

use App\Plugins\CatalogProducts\src\Contracts\SectionProductSource;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Sections\SectionPick;
use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Products ranked by units sold on the website. Uses the last 90 days, or all orders
 * when there were none in that window. Cancelled and returned orders, and online
 * payments that never completed, do not count.
 */
final class BestSellingProductsSource implements SectionProductSource
{
    public const int RECENT_DAYS = 90;

    public const int CACHE_SECONDS = 600;

    public function pluginId(): string
    {
        return 'order-management';
    }

    public function sectionType(): SectionType
    {
        return SectionType::BestSellers;
    }

    public function picks(int $limit): array
    {
        /** @var list<array{0: int, 1: float}> $rows */
        $rows = Cache::remember(
            "catalog-sections:best-sellers:{$limit}",
            self::CACHE_SECONDS,
            function () use ($limit): array {
                $recent = $this->ranking($limit, now()->subDays(self::RECENT_DAYS));

                return $recent !== [] ? $recent : $this->ranking($limit, null);
            },
        );

        return array_map(fn (array $row): SectionPick => new SectionPick($row[0], $row[1]), $rows);
    }

    /**
     * @return list<array{0: int, 1: float}> [product id, units sold]
     */
    private function ranking(int $limit, ?DateTimeInterface $since): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('products.is_active', true)
            ->whereNotIn('orders.status', [OrderStatus::CANCELLED->value, OrderStatus::RETURNED->value])
            ->where(function (Builder $query): void {
                $query->whereNull('orders.payment_status')
                    ->orWhereNotIn('orders.payment_status', [PaymentStatus::FAILED->value, PaymentStatus::REFUNDED->value]);
            })
            ->where(function (Builder $query): void {
                $query->whereNotIn('orders.payment_method', [PaymentMethod::CARD->value, PaymentMethod::WALLET->value])
                    ->orWhere('orders.payment_status', PaymentStatus::COMPLETED->value);
            })
            ->when($since !== null, fn (Builder $query) => $query->where('orders.created_at', '>=', $since))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id as product_id, SUM(order_items.quantity) as units')
            ->orderByDesc('units')
            ->orderBy('order_items.product_id')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => [(int) $row->product_id, (float) $row->units])
            ->all();
    }
}
