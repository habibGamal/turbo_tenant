<?php

declare(strict_types=1);

use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderPosChange;
use App\Plugins\OrderManagement\src\Models\OrderStatusEvent;
use App\Plugins\OrderManagement\src\Support\OrderManagementSettings;
use App\Plugins\StoreSettings\src\Services\SettingService;

beforeEach(function (): void {
    app(SettingService::class)->set(OrderManagementSettings::INTEGRATION_TOKEN_KEY, 'pos-token');
});

function posPost(string $uri, array $body): Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer pos-token')->postJson($uri, $body);
}

function completedCodOrder(array $overrides = []): Order
{
    return Order::factory()->create(array_merge([
        'status' => OrderStatus::DELIVERED,
        'payment_method' => PaymentMethod::COD,
        'payment_status' => PaymentStatus::COMPLETED,
        'sub_total' => 150,
        'discount' => 0,
        'total' => 150,
    ], $overrides));
}

it('turns a fully returned order into «مرتجع» with a refunded payment, once', function (): void {
    $order = completedCodOrder();
    $body = [
        'orderNumber' => $order->order_number,
        'returnId' => 'R-1',
        'type' => 'full',
        'refundAmount' => 150,
        'lines' => [['name' => 'إسبريسو', 'productRef' => 'ESP', 'quantity' => 2, 'amount' => 150]],
    ];

    posPost('/api/order-return', $body)->assertOk()->assertJsonPath('already_received', false);
    posPost('/api/order-return', $body)->assertOk()->assertJsonPath('already_received', true);

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::RETURNED)
        ->and($order->status->getLabel())->toBe('مرتجع')
        ->and($order->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and(OrderPosChange::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(OrderStatusEvent::query()->where('order_id', $order->id)->where('to_status', OrderStatus::RETURNED->value)->count())->toBe(1);
});

it('keeps a partly returned order «مكتمل» and records the returned lines and amount', function (): void {
    $order = completedCodOrder();

    posPost('/api/order-return', [
        'orderNumber' => $order->order_number,
        'returnId' => 'R-2',
        'type' => 'partial',
        'refundAmount' => 50,
        'lines' => [['name' => 'مياه', 'quantity' => 1, 'amount' => 50]],
    ])->assertOk();

    $order->refresh();
    $change = OrderPosChange::query()->where('order_id', $order->id)->sole();
    expect($order->status)->toBe(OrderStatus::DELIVERED)
        ->and($order->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and((float) $change->amount)->toBe(50.0)
        ->and($change->payload['type'])->toBe('partial')
        ->and($change->payload['lines'][0]['name'])->toBe('مياه');
});

it('refuses a return for an order that is not completed', function (): void {
    $order = completedCodOrder(['status' => OrderStatus::PREPARING, 'payment_status' => PaymentStatus::PENDING]);

    posPost('/api/order-return', [
        'orderNumber' => $order->order_number,
        'returnId' => 'R-3',
        'type' => 'full',
        'refundAmount' => 150,
    ])->assertStatus(409)->assertJsonPath('message', 'لا يمكن إرجاع طلب غير مكتمل.');

    expect($order->refresh()->status)->toBe(OrderStatus::PREPARING);
});

it('answers 404 in JSON for an unknown order and 401 without the token', function (): void {
    posPost('/api/order-return', [
        'orderNumber' => 'NOPE-1',
        'returnId' => 'R-4',
        'type' => 'full',
        'refundAmount' => 1,
    ])->assertNotFound()->assertJsonPath('message', 'الطلب غير موجود');

    $this->flushHeaders()->postJson('/api/order-return', ['orderNumber' => 'X'])->assertUnauthorized();
});

it('takes the POS totals when the cashier edits an accepted cash order, once', function (): void {
    $order = completedCodOrder(['status' => OrderStatus::PREPARING, 'payment_status' => PaymentStatus::PENDING]);
    $body = [
        'orderNumber' => $order->order_number,
        'updateId' => 'U-1',
        'subTotal' => 200,
        'discount' => 20,
        'total' => 180,
        'lines' => [['name' => 'لاتيه', 'productRef' => 'LAT', 'quantity' => 2, 'price' => 100, 'total' => 200]],
    ];

    posPost('/api/order-update', $body)->assertOk()->assertJsonPath('already_received', false);
    posPost('/api/order-update', $body)->assertOk()->assertJsonPath('already_received', true);

    $order->refresh();
    $change = OrderPosChange::query()->where('order_id', $order->id)->sole();
    expect((float) $order->total)->toBe(180.0)
        ->and((float) $order->discount)->toBe(20.0)
        ->and((float) $order->sub_total)->toBe(200.0)
        ->and($change->payload['before']['total'])->toEqual(150)
        ->and($change->payload['lines'][0]['name'])->toBe('لاتيه');
});

it('refuses an edit of a card-paid order or of a finished order', function (): void {
    $card = completedCodOrder([
        'status' => OrderStatus::PREPARING,
        'payment_method' => PaymentMethod::CARD,
        'payment_status' => PaymentStatus::COMPLETED,
    ]);
    $done = completedCodOrder();

    foreach ([[$card, 'لا يمكن تعديل طلب مدفوع إلكترونياً.'], [$done, 'لا يمكن تعديل طلب مكتمل أو ملغي أو مرتجع.']] as [$order, $message]) {
        posPost('/api/order-update', [
            'orderNumber' => $order->order_number,
            'updateId' => 'U-'.$order->id,
            'subTotal' => 1,
            'discount' => 0,
            'total' => 1,
        ])->assertStatus(409)->assertJsonPath('message', $message);

        expect((float) $order->refresh()->total)->toBe(150.0);
    }
});

it('never lets the status endpoint move an order to returned', function (): void {
    $order = completedCodOrder();

    posPost('/api/order-status', [
        'orderNumber' => $order->order_number,
        'status' => 'returned',
    ])->assertStatus(409);

    expect($order->refresh()->status)->toBe(OrderStatus::DELIVERED);
});
