<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Console\Commands;

use App\Core\Plugins\Enums\PluginStatus;
use App\Core\Plugins\Services\PluginManager;
use App\Models\Tenant;
use App\Models\TenantPlugin;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\Services\PaymentInquiryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ReconcilePendingPaymentsCommand extends Command
{
    public const int DEFAULT_LIMIT = 25;

    public const int MIN_AGE_MINUTES = 10;

    public const int MAX_AGE_HOURS = 48;

    protected $signature = 'payments:reconcile
                            {--tenant= : Run reconciliation for a specific tenant ID}
                            {--limit=25 : Maximum orders to inquire per tenant per run}';

    protected $description = 'Reconcile pending online-payment orders with Paymob server-to-server';

    public function handle(PluginManager $pluginManager): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $targetTenantId = $this->option('tenant') ? (string) $this->option('tenant') : null;

        if ($targetTenantId !== null) {
            $tenant = Tenant::find($targetTenantId);
            if (! $tenant) {
                $this->error("Tenant '{$targetTenantId}' not found.");

                return self::FAILURE;
            }

            if (! $this->isPluginActiveInDatabase($tenant)) {
                $this->line("Payment processing plugin is not active for tenant '{$targetTenantId}'. Skipping.");

                return self::SUCCESS;
            }

            $tenant->run(fn (): int => $this->reconcileCurrentTenant($limit));

            return self::SUCCESS;
        }

        if (tenancy()->initialized && tenant() !== null) {
            /** @var Tenant $currentTenant */
            $currentTenant = tenant();
            if (! $pluginManager->isPluginActive('payment-processing', $currentTenant)) {
                $this->line('Payment processing plugin is not active for the current tenant. Skipping.');

                return self::SUCCESS;
            }

            return $this->reconcileCurrentTenant($limit);
        }

        $activeTenantIds = TenantPlugin::query()
            ->where('plugin_id', 'payment-processing')
            ->where('status', PluginStatus::ACTIVE)
            ->pluck('tenant_id')
            ->all();

        if ($activeTenantIds === []) {
            $this->info('No tenants with active payment-processing plugin.');

            return self::SUCCESS;
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Tenant> $tenants */
        $tenants = Tenant::query()->whereIn('id', $activeTenantIds)->get();

        foreach ($tenants as $tenant) {
            try {
                $tenant->run(fn (): int => $this->reconcileCurrentTenant($limit));
            } catch (Throwable $e) {
                Log::error('Payment reconciliation failed for tenant', [
                    'tenant_id' => (string) $tenant->id,
                    'error' => $e->getMessage(),
                ]);
                $this->error("Tenant {$tenant->id} reconciliation failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function isPluginActiveInDatabase(Tenant $tenant): bool
    {
        return TenantPlugin::query()
            ->where('tenant_id', (string) $tenant->id)
            ->where('plugin_id', 'payment-processing')
            ->where('status', PluginStatus::ACTIVE)
            ->exists();
    }

    private function reconcileCurrentTenant(int $limit): int
    {
        $now = now();
        $onlineMethods = array_values(array_map(
            static fn (PaymentMethod $method): string => $method->value,
            array_filter(PaymentMethod::cases(), static fn (PaymentMethod $method): bool => $method->requiresOnlinePayment())
        ));

        $candidates = Order::query()
            ->whereIn('payment_method', $onlineMethods)
            ->whereIn('payment_status', [PaymentStatus::PENDING->value, PaymentStatus::PROCESSING->value])
            ->where('created_at', '<=', $now->copy()->subMinutes(self::MIN_AGE_MINUTES))
            ->where('created_at', '>=', $now->copy()->subHours(self::MAX_AGE_HOURS))
            ->orderBy('created_at')
            ->limit($limit * 4)
            ->get();

        if ($candidates->isEmpty()) {
            return self::SUCCESS;
        }

        $inquiryService = app(PaymentInquiryService::class);
        $processed = 0;

        foreach ($candidates as $order) {
            if ($processed >= $limit) {
                break;
            }

            if (! $inquiryService->shouldReconcile($order)) {
                continue;
            }

            $inquiryService->inquireOrder($order, respectCooldown: true);
            $processed++;
        }

        $this->info("Reconciled {$processed} pending payment order(s).");

        return self::SUCCESS;
    }
}
