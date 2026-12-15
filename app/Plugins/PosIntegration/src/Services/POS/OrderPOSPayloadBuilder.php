<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services\POS;

use App\Plugins\OrderManagement\src\Enums\OrderType;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\OrderPOSPayloadBuilderInterface;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\POSProductResolverInterface;
use InvalidArgumentException;

final class OrderPOSPayloadBuilder implements OrderPOSPayloadBuilderInterface
{
    public function __construct(
        private readonly POSProductResolverInterface $productResolver,
        private readonly POSCustomerDataFormatter $customerFormatter,
    ) {}

    /**
     * Build the order payload for the POS system conforming to docs/dev/pos-website-link.md.
     *
     * @return array{
     *     user: array{name: string, phone: string, area: string, address: string},
     *     order: array<string, mixed>
     * }
     */
    public function build(Order $order): array
    {
        $userData = $this->customerFormatter->format($order);
        $orderItems = [];

        // Preload every POS link of the order in a fixed number of queries
        $resolver = $this->productResolver->withLinksForOrder($order);

        foreach ($order->items as $item) {
            $resolvedItem = $resolver->resolveOrderItem($item, $order->branch_id);

            if ($resolvedItem !== null) {
                $orderItems[] = $resolvedItem;

                array_push($orderItems, ...$resolver->resolveExtraLines($item, $order->branch_id));
            }
        }

        $orderData = [
            'type' => $this->mapOrderType($order->type),
            'shiftId' => (int) $order->shift_id,
            'orderNumber' => (string) $order->order_number,
            'idempotencyKey' => $this->idempotencyKey($order),
            'subTotal' => (float) $order->sub_total,
            'tax' => (float) $order->tax,
            'service' => (float) ($order->delivery_fee + $order->service),
            // Order discounts (coupon) plus what product offers already took off the lines:
            // the POS prices the items at its own list prices, so it needs the total discount
            // to tell an intended offer from a price gap between the website and the POS.
            'discount' => round((float) $order->discount + (float) $order->items->sum('offer_discount'), 2),
            'total' => (float) $order->total,
            'items' => $orderItems,
        ];

        if (! empty($order->note)) {
            $orderData['note'] = $order->note;
        }

        $webPreferences = $this->buildWebPreferences($order);

        if ($webPreferences !== null) {
            $orderData['webPreferences'] = $webPreferences;
        }

        return [
            'user' => $userData,
            'order' => $orderData,
        ];
    }

    /**
     * A key that stays the same for every send of this order (retries and
     * manual resends), so the POS can tell a repeat of an order it already
     * saved from a different order reusing the number.
     */
    public function idempotencyKey(Order $order): string
    {
        $tenantKey = tenant() ? (string) tenant()->getTenantKey() : 'central';

        return hash('sha256', implode('|', ['web-order', $tenantKey, (string) $order->id, (string) $order->order_number]));
    }

    /**
     * Map order type to POS expected type enum ('web_delivery' or 'web_takeaway').
     */
    private function mapOrderType(OrderType $type): string
    {
        return match ($type) {
            OrderType::WEB_DELIVERY => 'web_delivery',
            OrderType::WEB_TAKEAWAY => 'web_takeaway',
            OrderType::POS => throw new InvalidArgumentException('نوع الطلب غير مدعوم في نقطة البيع: pos'),
        };
    }

    /**
     * Map payment method to POS expected method ('cash' or 'card').
     */
    private function mapPaymentMethod(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::COD => 'cash',
            default => 'card',
        };
    }

    /**
     * Build web preferences (online payment metadata) if payment method exists.
     *
     * @return array{payment_method: string, transaction_id?: string}|null
     */
    private function buildWebPreferences(Order $order): ?array
    {
        if (! $order->payment_method) {
            return null;
        }

        $paymentMethod = $order->payment_method instanceof PaymentMethod
            ? $order->payment_method
            : PaymentMethod::from((string) $order->payment_method);

        $preferences = [
            'payment_method' => $this->mapPaymentMethod($paymentMethod),
        ];

        if (! empty($order->transaction_id)) {
            $preferences['transaction_id'] = (string) $order->transaction_id;
        }

        return $preferences;
    }
}
