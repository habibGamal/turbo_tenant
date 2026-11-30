<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Services;

use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentGatewayInterface;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentInquiryGatewayInterface;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentWebhookServiceInterface;
use App\Plugins\PaymentProcessing\src\DTOs\PaymentInquiryOutcome;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymentInquiryService
{
    public const int COOLDOWN_MINUTES = 5;

    public function __construct(
        private readonly GatewayRegistry $gatewayRegistry,
        private readonly PaymentWebhookServiceInterface $webhookService,
    ) {}

    public function canInquire(Order $order): bool
    {
        if (! $this->isOnlineOrder($order)) {
            return false;
        }

        if ($this->isFinalStatus($order)) {
            return false;
        }

        $gateway = $this->resolveGateway($order);

        return $gateway instanceof PaymentInquiryGatewayInterface && $gateway->canInquire($order);
    }

    public function shouldReconcile(Order $order, int $cooldownMinutes = self::COOLDOWN_MINUTES): bool
    {
        if (! $this->canInquire($order)) {
            return false;
        }

        return ! $this->inquiredRecently($order, $cooldownMinutes);
    }

    public function inquireOrder(Order $order, bool $respectCooldown = false): PaymentInquiryOutcome
    {
        if ($this->isFinalStatus($order)) {
            return new PaymentInquiryOutcome('already_final', $order);
        }

        if (! $this->isOnlineOrder($order)) {
            return new PaymentInquiryOutcome('already_final', $order);
        }

        if ($respectCooldown && $this->inquiredRecently($order, self::COOLDOWN_MINUTES)) {
            return new PaymentInquiryOutcome('skipped_cooldown', $order);
        }

        $gateway = $this->resolveGateway($order);
        if (! $gateway instanceof PaymentInquiryGatewayInterface || ! $gateway->canInquire($order)) {
            return new PaymentInquiryOutcome('inquiry_failed', $order);
        }

        $this->markInquiredNow($order);

        $processedData = $gateway->inquire($order);
        if ($processedData === null) {
            return new PaymentInquiryOutcome('inquiry_failed', $order->fresh() ?? $order);
        }

        $result = $this->webhookService->applyInquiry($order, $processedData, $gateway);
        $fresh = $order->fresh() ?? $order;

        if (! $result->successful) {
            return new PaymentInquiryOutcome('inquiry_failed', $fresh, $result);
        }

        $statusValue = $fresh->payment_status instanceof PaymentStatus
            ? $fresh->payment_status->value
            : (string) ($fresh->payment_status ?? PaymentStatus::PENDING->value);

        $outcomeStatus = match ($statusValue) {
            PaymentStatus::COMPLETED->value => 'confirmed',
            PaymentStatus::FAILED->value => 'failed',
            PaymentStatus::REFUNDED->value => 'already_final',
            default => 'pending',
        };

        return new PaymentInquiryOutcome($outcomeStatus, $fresh, $result);
    }

    private function isOnlineOrder(Order $order): bool
    {
        $paymentMethod = $order->payment_method;

        if ($paymentMethod instanceof PaymentMethod) {
            return $paymentMethod->requiresOnlinePayment();
        }

        return PaymentMethod::tryFrom((string) $paymentMethod)?->requiresOnlinePayment() ?? false;
    }

    private function isFinalStatus(Order $order): bool
    {
        $paymentStatus = $order->payment_status;

        if ($paymentStatus instanceof PaymentStatus) {
            return $paymentStatus->isFinal();
        }

        return PaymentStatus::tryFrom((string) $paymentStatus)?->isFinal() ?? false;
    }

    private function resolveGateway(Order $order): ?PaymentGatewayInterface
    {
        $paymentData = is_array($order->payment_data) ? $order->payment_data : [];
        $gatewayId = is_string($paymentData['gateway'] ?? null) && $paymentData['gateway'] !== ''
            ? $paymentData['gateway']
            : null;

        try {
            return $gatewayId !== null && $this->gatewayRegistry->has($gatewayId)
                ? $this->gatewayRegistry->get($gatewayId)
                : $this->gatewayRegistry->active();
        } catch (Throwable $e) {
            Log::warning('Unable to resolve payment gateway for inquiry', [
                'order_id' => $order->id,
                'gateway' => $gatewayId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function inquiredRecently(Order $order, int $cooldownMinutes): bool
    {
        $paymentData = is_array($order->payment_data) ? $order->payment_data : [];
        $lastInquiredAt = $paymentData['last_inquired_at'] ?? null;

        if (! is_string($lastInquiredAt) || $lastInquiredAt === '') {
            return false;
        }

        try {
            return Carbon::parse($lastInquiredAt)->gt(now()->subMinutes($cooldownMinutes));
        } catch (Throwable) {
            return false;
        }
    }

    private function markInquiredNow(Order $order): void
    {
        $existing = is_array($order->payment_data) ? $order->payment_data : [];
        $existing['last_inquired_at'] = now()->toIso8601String();

        $order->update(['payment_data' => $existing]);
    }
}
