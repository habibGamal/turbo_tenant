<?php

declare(strict_types=1);

/*
 * The POS can cancel a web delivery order that is already out for delivery
 * (customer refused it or could not be reached); the website must follow.
 */

use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\OrderType;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Services\OrderStatusTransitions;
use App\Plugins\OrderManagement\src\Support\OrderManagementSettings;
use App\Plugins\StoreSettings\src\Services\SettingService;

beforeEach(function () {
    app(SettingService::class)->set(OrderManagementSettings::INTEGRATION_TOKEN_KEY, 'ofd-token');
});

it('allows out for delivery to cancelled', function () {
    expect(app(OrderStatusTransitions::class)->canTransition(OrderStatus::OUT_FOR_DELIVERY, OrderStatus::CANCELLED, OrderType::WEB_DELIVERY))->toBeTrue();
});

it('accepts the POS cancelling an order that is out for delivery', function () {
    $order = Order::factory()->create(['type' => OrderType::WEB_DELIVERY, 'status' => OrderStatus::OUT_FOR_DELIVERY]);

    $this->withToken('ofd-token')->postJson('/api/order-status', [
        'orderNumber' => $order->order_number,
        'status' => 'cancelled',
    ])->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::CANCELLED);
});
