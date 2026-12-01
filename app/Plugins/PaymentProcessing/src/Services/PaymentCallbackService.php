<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Services;

use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentCallbackServiceInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PaymentCallbackService implements PaymentCallbackServiceInterface
{
    public function __construct(
        private PaymentInquiryService $inquiryService,
    ) {}

    /**
     * Read the order payment status from the database and map to SPA status.
     * If still pending and Paymob inquiry is configured for this order, triggers one
     * synchronous server-to-server inquiry. NEVER trusts redirect query parameters.
     *
     * @return string 'success'|'failed'|'pending'
     */
    public function handleCallback(int $orderId): string
    {
        $order = Order::findOrFail($orderId);

        $status = $this->mapOrderStatus($order);

        if ($status === 'pending' && $this->inquiryService->canInquire($order)) {
            try {
                $this->inquiryService->inquireOrder($order, respectCooldown: false);
                $order->refresh();
                $status = $this->mapOrderStatus($order);
            } catch (Throwable $e) {
                Log::warning('Payment callback server inquiry failed', [
                    'order_id' => $order->id,
                    'merchant_order_id' => $order->merchant_order_id,
                    'source' => 'callback',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $status;
    }

    private function mapOrderStatus(Order $order): string
    {
        $dbStatus = $order->payment_status instanceof PaymentStatus
            ? $order->payment_status->value
            : (string) ($order->payment_status ?? '');

        return match ($dbStatus) {
            PaymentStatus::COMPLETED->value => 'success',
            PaymentStatus::FAILED->value => 'failed',
            default => 'pending',
        };
    }
}
