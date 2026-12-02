<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Console\Commands;

use App\Core\Plugins\Enums\PluginStatus;
use App\Core\Plugins\Services\PluginManager;
use App\Models\PosStuckOrderAlert;
use App\Models\Tenant;
use App\Models\TenantPlugin;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Enums\OrderPosStatus;
use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\OrderType;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PosIntegration\src\Mail\StuckPosOrdersAlert;
use App\Plugins\PosIntegration\src\Models\OrderPosDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * @phpstan-import-type StuckOrderRow from StuckPosOrdersAlert
 * @phpstan-import-type StoreStuckGroup from StuckPosOrdersAlert
 */
final class AlertStuckPosOrdersCommand extends Command
{
    public const int PER_TENANT_LIMIT = 50;

    protected $signature = 'pos:alert-stuck-orders
                            {--tenant= : Check stuck orders for a specific tenant ID}
                            {--dry-run : Print what would be sent without sending mail or recording alerts}';

    protected $description = 'Email the platform owner a digest of website orders stuck before reaching branch POS';

    public function handle(PluginManager $pluginManager): int
    {
        $recipients = $this->parseRecipients((string) config('pos_alerts.email', ''));
        if ($recipients === []) {
            $this->line('POS stuck order alert email is not configured. Skipping.');

            return self::SUCCESS;
        }

        $thresholdMinutes = max(1, (int) config('pos_alerts.threshold_minutes', 30));
        $maxAgeHours = max(1, (int) config('pos_alerts.max_age_hours', 48));
        $now = now()->toImmutable();
        $stuckBefore = $now->subMinutes($thresholdMinutes);
        $oldestAllowed = $now->subHours($maxAgeHours);
        $dryRun = (bool) $this->option('dry-run');

        $centralMailConfig = config('mail');

        /** @var list<StoreStuckGroup> $groups */
        $groups = [];
        /** @var list<StuckOrderRow> $allOrders */
        $allOrders = [];

        $targetTenantId = $this->option('tenant') ? (string) $this->option('tenant') : null;

        if ($targetTenantId !== null) {
            $tenant = Tenant::query()->find($targetTenantId);
            if ($tenant === null) {
                $this->error("Tenant '{$targetTenantId}' not found.");

                return self::FAILURE;
            }

            if (! $this->isPluginActiveInDatabase($tenant)) {
                $this->line("POS integration plugin is not active for tenant '{$targetTenantId}'. Skipping.");

                return self::SUCCESS;
            }

            $this->collectInto($tenant, true, $now, $stuckBefore, $oldestAllowed, $groups, $allOrders);
        } elseif (tenancy()->initialized && tenant() !== null) {
            /** @var Tenant $currentTenant */
            $currentTenant = tenant();

            if (! $pluginManager->isPluginActive('pos-integration', $currentTenant)) {
                $this->line('POS integration plugin is not active for the current tenant. Skipping.');

                return self::SUCCESS;
            }

            $this->collectInto($currentTenant, false, $now, $stuckBefore, $oldestAllowed, $groups, $allOrders);
        } else {
            $activeTenantIds = TenantPlugin::query()
                ->where('plugin_id', 'pos-integration')
                ->where('status', PluginStatus::ACTIVE)
                ->pluck('tenant_id')
                ->all();

            if ($activeTenantIds === []) {
                return self::SUCCESS;
            }

            /** @var Collection<int, Tenant> $tenants */
            $tenants = Tenant::query()->whereIn('id', $activeTenantIds)->get();

            foreach ($tenants as $tenant) {
                $this->collectInto($tenant, true, $now, $stuckBefore, $oldestAllowed, $groups, $allOrders);
            }
        }

        if ($allOrders === []) {
            return self::SUCCESS;
        }

        $totalCount = count($allOrders);

        if ($dryRun) {
            $this->info("Dry run: {$totalCount} stuck order(s) would be emailed to ".implode(', ', $recipients).':');
            foreach ($groups as $group) {
                $this->line("Store: {$group['domain']} ({$group['tenant_id']})");
                foreach ($group['orders'] as $order) {
                    $errorSuffix = $order['last_error'] ? " | error: {$order['last_error']}" : '';
                    $this->line(
                        "  - {$order['order_number']} | {$order['branch_name']} | {$order['minutes_waiting']} min | {$order['pos_status_label']}{$errorSuffix}"
                    );
                }
            }

            return self::SUCCESS;
        }

        // Restore central mail settings in case a tenant listener overrode them during $tenant->run().
        if (config('mail') !== $centralMailConfig) {
            config(['mail' => $centralMailConfig]);
        }

        try {
            $to = count($recipients) === 1 ? $recipients[0] : $recipients;
            Mail::to($to)->send(new StuckPosOrdersAlert($groups, $thresholdMinutes, $totalCount));
        } catch (Throwable $e) {
            Log::error('Failed to send POS stuck orders alert email', [
                'recipients' => $recipients,
                'order_count' => $totalCount,
                'error' => $e->getMessage(),
            ]);
            $this->error("Failed to send POS stuck orders alert email: {$e->getMessage()}");

            return self::FAILURE;
        }

        $alertedAt = now()->toImmutable();
        $rows = array_map(
            static fn (array $order): array => [
                'tenant_id' => $order['tenant_id'],
                'order_id' => $order['order_id'],
                'order_number' => $order['order_number'],
                'alerted_at' => $alertedAt,
                'created_at' => $alertedAt,
                'updated_at' => $alertedAt,
            ],
            $allOrders
        );

        PosStuckOrderAlert::query()->insertOrIgnore($rows);

        $this->info("Sent stuck POS order alert for {$totalCount} order(s).");

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function parseRecipients(string $rawEmail): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $rawEmail)),
            static fn (string $address): bool => $address !== ''
        ));
    }

    private function isPluginActiveInDatabase(Tenant $tenant): bool
    {
        return TenantPlugin::query()
            ->where('tenant_id', (string) $tenant->id)
            ->where('plugin_id', 'pos-integration')
            ->where('status', PluginStatus::ACTIVE)
            ->exists();
    }

    /**
     * @param  list<StoreStuckGroup>  $groups
     * @param  list<StuckOrderRow>  $allOrders
     */
    private function collectInto(
        Tenant $tenant,
        bool $wrapInTenantContext,
        CarbonImmutable $now,
        CarbonImmutable $stuckBefore,
        CarbonImmutable $oldestAllowed,
        array &$groups,
        array &$allOrders,
    ): void {
        try {
            $firstDomain = $tenant->domains()->orderBy('id')->value('domain');
            $hasDomain = is_string($firstDomain) && $firstDomain !== '';
            $domain = $hasDomain ? $firstDomain : (string) $tenant->id;

            /** @var list<StuckOrderRow> $orders */
            $orders = $wrapInTenantContext
                ? $tenant->run(fn (): array => $this->collectStuckOrdersForTenant($tenant, $domain, $hasDomain, $now, $stuckBefore, $oldestAllowed))
                : $this->collectStuckOrdersForTenant($tenant, $domain, $hasDomain, $now, $stuckBefore, $oldestAllowed);

            if ($orders === []) {
                return;
            }

            $groups[] = [
                'tenant_id' => (string) $tenant->id,
                'domain' => $domain,
                'orders' => $orders,
            ];

            foreach ($orders as $order) {
                $allOrders[] = $order;
            }
        } catch (Throwable $e) {
            Log::error('POS stuck order check failed for tenant', [
                'tenant_id' => (string) $tenant->id,
                'error' => $e->getMessage(),
            ]);
            $this->error("Tenant {$tenant->id} stuck order check failed: {$e->getMessage()}");
        }
    }

    /**
     * @return list<StuckOrderRow>
     */
    private function collectStuckOrdersForTenant(
        Tenant $tenant,
        string $domain,
        bool $hasDomain,
        CarbonImmutable $now,
        CarbonImmutable $stuckBefore,
        CarbonImmutable $oldestAllowed,
    ): array {
        $onlineMethods = array_values(array_map(
            static fn (PaymentMethod $method): string => $method->value,
            array_filter(PaymentMethod::cases(), static fn (PaymentMethod $method): bool => $method->requiresOnlinePayment())
        ));

        /** @var list<StuckOrderRow> $collected */
        $collected = [];

        Order::query()
            ->with(['branch', 'user'])
            ->whereIn('type', [OrderType::WEB_DELIVERY->value, OrderType::WEB_TAKEAWAY->value])
            ->whereNotIn('status', [
                OrderStatus::CANCELLED->value,
                OrderStatus::DELIVERED->value,
                OrderStatus::RETURNED->value,
            ])
            ->where(function (Builder $query): void {
                $query->whereNull('pos_status')
                    ->orWhere('pos_status', '!=', OrderPosStatus::SENT->value);
            })
            ->where(function (Builder $query): void {
                $query->whereNull('payment_status')
                    ->orWhere('payment_status', '!=', PaymentStatus::REFUNDED->value);
            })
            ->where(function (Builder $query) use ($onlineMethods): void {
                $query->whereNull('payment_method')
                    ->orWhereNotIn('payment_method', $onlineMethods)
                    ->orWhere('payment_status', PaymentStatus::COMPLETED->value);
            })
            ->where('created_at', '<=', $stuckBefore)
            ->where('created_at', '>=', $oldestAllowed)
            ->orderBy('created_at')
            ->orderBy('id')
            ->chunk(100, function (Collection $orders) use ($tenant, $domain, $hasDomain, $now, &$collected): bool {
                /** @var list<int> $orderIds */
                $orderIds = $orders->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

                $alreadyAlerted = PosStuckOrderAlert::query()
                    ->where('tenant_id', (string) $tenant->id)
                    ->whereIn('order_id', $orderIds)
                    ->pluck('order_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip()
                    ->all();

                $deliveriesByOrderId = OrderPosDelivery::query()
                    ->whereIn('order_id', $orderIds)
                    ->get()
                    ->keyBy('order_id');

                foreach ($orders as $order) {
                    /** @var Order $order */
                    if (isset($alreadyAlerted[(int) $order->id])) {
                        continue;
                    }

                    /** @var OrderPosDelivery|null $delivery */
                    $delivery = $deliveriesByOrderId->get($order->id);

                    $collected[] = $this->formatOrderEntry(
                        $tenant,
                        $domain,
                        $hasDomain,
                        $order,
                        $delivery,
                        $now,
                    );

                    if (count($collected) >= self::PER_TENANT_LIMIT) {
                        return false;
                    }
                }

                return true;
            });

        return $collected;
    }

    /**
     * @return StuckOrderRow
     */
    private function formatOrderEntry(
        Tenant $tenant,
        string $domain,
        bool $hasDomain,
        Order $order,
        ?OrderPosDelivery $delivery,
        CarbonImmutable $now,
    ): array {
        $posStatus = $order->pos_status instanceof OrderPosStatus
            ? $order->pos_status
            : ($order->pos_status !== null ? OrderPosStatus::tryFrom((string) $order->pos_status) : null);

        $lastError = $delivery?->last_error;
        if ($lastError === null || $lastError === '') {
            $lastError = $order->pos_failure_reason ?: null;
        }

        $createdAt = $order->created_at?->toImmutable() ?? $now;

        /** @var Branch|null $branch */
        $branch = $order->branch;

        return [
            'tenant_id' => (string) $tenant->id,
            'domain' => $domain,
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'branch_name' => $branch?->name ?: 'بدون فرع',
            'customer_name' => $order->getCustomerName(),
            'customer_phone' => $order->getCustomerPhone(),
            'total' => (float) $order->total,
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'minutes_waiting' => (int) $createdAt->diffInMinutes($now),
            'pos_status_label' => $posStatus?->label() ?? 'لم يبدأ الإرسال',
            'last_error' => $lastError,
            'admin_url' => $hasDomain ? "https://{$domain}/admin/orders/{$order->id}" : null,
        ];
    }
}
