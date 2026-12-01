<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Services;

use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderPosChange;
use App\Plugins\OrderManagement\src\Models\OrderStatusEvent;
use Illuminate\Support\Facades\DB;

/**
 * Applies the changes the POS makes to a web order after accept (ADR 0001, ADR 0002).
 *
 * Every change carries the POS's own id, so a resent update is applied once.
 */
final class OrderPosChangeService
{
    public const NOT_COMPLETED = 'لا يمكن إرجاع طلب غير مكتمل.';

    public const PAID_ONLINE = 'لا يمكن تعديل طلب مدفوع إلكترونياً.';

    public const CLOSED = 'لا يمكن تعديل طلب مكتمل أو ملغي أو مرتجع.';

    /**
     * A full return moves the order to «مرتجع» and its payment to «مسترجع».
     * A partial return keeps the order «مكتمل» and records the returned lines and amount.
     *
     * @param  array{returnId: string, type: string, refundAmount: float|int|string, lines?: list<array<string, mixed>>}  $data
     * @return array{applied: bool, error: ?string}
     */
    public function applyReturn(Order $order, array $data, ?string $ip = null): array
    {
        return DB::transaction(function () use ($order, $data, $ip): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($this->alreadyApplied($order, OrderPosChange::KIND_RETURN, $data['returnId'])) {
                return ['applied' => false, 'error' => null];
            }

            $full = $data['type'] === 'full';
            $allowed = $full
                ? [OrderStatus::DELIVERED, OrderStatus::RETURNED]
                : [OrderStatus::DELIVERED];

            if (! in_array($order->status, $allowed, true)) {
                return ['applied' => false, 'error' => self::NOT_COMPLETED];
            }

            OrderPosChange::query()->create([
                'order_id' => $order->id,
                'kind' => OrderPosChange::KIND_RETURN,
                'pos_change_id' => $data['returnId'],
                'amount' => (float) $data['refundAmount'],
                'payload' => [
                    'type' => $data['type'],
                    'lines' => $data['lines'] ?? [],
                ],
            ]);

            if ($full && $order->status !== OrderStatus::RETURNED) {
                $from = $order->status;
                $order->status = OrderStatus::RETURNED;
                if ($order->payment_status === PaymentStatus::COMPLETED) {
                    $order->payment_status = PaymentStatus::REFUNDED;
                }
                $order->save();

                OrderStatusEvent::query()->create([
                    'order_id' => $order->id,
                    'from_status' => $from,
                    'to_status' => OrderStatus::RETURNED,
                    'source' => 'integration',
                    'ip' => $ip,
                ]);
            }

            return ['applied' => true, 'error' => null];
        });
    }

    /**
     * The cashier changed the lines or totals of an accepted cash order: the website
     * order takes the POS totals and keeps the POS lines for the customer and admin.
     *
     * @param  array{updateId: string, subTotal: float|int|string, discount: float|int|string, total: float|int|string, lines?: list<array<string, mixed>>}  $data
     * @return array{applied: bool, error: ?string}
     */
    public function applyUpdate(Order $order, array $data): array
    {
        return DB::transaction(function () use ($order, $data): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($this->alreadyApplied($order, OrderPosChange::KIND_UPDATE, $data['updateId'])) {
                return ['applied' => false, 'error' => null];
            }

            if ($order->payment_method !== PaymentMethod::COD) {
                return ['applied' => false, 'error' => self::PAID_ONLINE];
            }

            if (in_array($order->status, [OrderStatus::DELIVERED, OrderStatus::CANCELLED, OrderStatus::RETURNED], true)) {
                return ['applied' => false, 'error' => self::CLOSED];
            }

            OrderPosChange::query()->create([
                'order_id' => $order->id,
                'kind' => OrderPosChange::KIND_UPDATE,
                'pos_change_id' => $data['updateId'],
                'amount' => (float) $data['total'],
                'payload' => [
                    'before' => [
                        'sub_total' => (float) $order->sub_total,
                        'discount' => (float) $order->discount,
                        'total' => (float) $order->total,
                    ],
                    'lines' => $data['lines'] ?? [],
                ],
            ]);

            $order->update([
                'sub_total' => (float) $data['subTotal'],
                'discount' => (float) $data['discount'],
                'total' => (float) $data['total'],
            ]);

            return ['applied' => true, 'error' => null];
        });
    }

    private function alreadyApplied(Order $order, string $kind, string $posChangeId): bool
    {
        return OrderPosChange::query()
            ->where('order_id', $order->id)
            ->where('kind', $kind)
            ->where('pos_change_id', $posChangeId)
            ->exists();
    }
}
