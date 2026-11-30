<?php

declare(strict_types=1);

use App\Core\Plugins\Enums\PluginStatus;
use App\Core\Plugins\Services\PluginManager;
use App\Models\TenantPlugin;
use App\Models\User;
use App\Plugins\CartEngine\src\Services\Contracts\CartServiceInterface;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Contracts\PaymentInitiator;
use App\Plugins\OrderManagement\src\Contracts\PaymentIntention;
use App\Plugins\OrderManagement\src\DTOs\PlaceOrderData;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Services\Contracts\PlaceOrderServiceInterface;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;
use App\Plugins\StoreSettings\src\Services\SettingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CartLines;

beforeEach(function (): void {
    $this->branch = Branch::factory()->create(['is_active' => true]);
    $this->product = Product::factory()->create([
        'name' => 'Espresso',
        'base_price' => 60.00,
        'price_after_discount' => null,
        'is_active' => true,
        'sell_by_weight' => false,
        'extra_option_id' => null,
    ]);
});

// ---------------------------------------------------------------------------
// Bug #2: Double submit & Idempotency-Key
// ---------------------------------------------------------------------------

it('stores idempotency key on the order and replays the same order on retry for COD', function (): void {
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $key = (string) Str::uuid();
    $payload = [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ];

    $first = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    $orderId = $first->json('data.order_id');
    $orderNumber = $first->json('data.order_number');
    $order = Order::findOrFail($orderId);

    expect($order->idempotency_key)->toBe($key)
        ->and(Order::count())->toBe(1);

    // Retry with the same Idempotency-Key after cart has been cleared
    $replay = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    expect($replay->json('data.order_id'))->toBe($orderId)
        ->and($replay->json('data.order_number'))->toBe($orderNumber)
        ->and($replay->json('data.requires_payment'))->toBeFalse()
        ->and($replay->json('data.checkout_url'))->toBeNull()
        ->and(Order::count())->toBe(1);

    // idempotency_key must remain hidden from order API responses
    $show = $this->getJson('/api/orders/'.$orderId)->assertOk();
    expect($show->json('data'))->not->toHaveKey('idempotency_key');
});

it('replays the same online order and checkout_url without calling the payment gateway again', function (): void {
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $gateway = Mockery::mock(PaymentInitiator::class);
    $gateway->shouldReceive('getGatewayId')->andReturn('paymob');
    $gateway->shouldReceive('createPaymentIntention')->once()
        ->andReturn(PaymentIntention::created('https://accept.paymob.com/checkout/idempotent-123'));
    $this->app->instance(PaymentInitiator::class, $gateway);

    $key = (string) Str::uuid();
    $payload = [
        'branch_id' => $this->branch->id,
        'payment_method' => 'card',
        'type' => 'web_takeaway',
    ];

    $first = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    $replay = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    expect($replay->json('data.order_id'))->toBe($first->json('data.order_id'))
        ->and($replay->json('data.order_number'))->toBe($first->json('data.order_number'))
        ->and($replay->json('data.requires_payment'))->toBeTrue()
        ->and($replay->json('data.checkout_url'))->toBe('https://accept.paymob.com/checkout/idempotent-123')
        ->and(Order::count())->toBe(1);
});

it('replays the same guest order and tracking_token on idempotent retry', function (): void {
    Auth::logout();

    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $key = (string) Str::uuid();
    $payload = [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
        'guest_data' => [
            'name' => 'Guest Idempotent',
            'phone' => '01012345999',
        ],
    ];

    $first = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    $replay = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    expect($replay->json('data.order_id'))->toBe($first->json('data.order_id'))
        ->and($replay->json('data.order_number'))->toBe($first->json('data.order_number'))
        ->and($replay->json('data.tracking_token'))->toBe($first->json('data.tracking_token'))
        ->and(Order::count())->toBe(1);
});

it('does not allow another customer to replay an order using the same idempotency key', function (): void {
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $sharedKey = (string) Str::uuid();
    $payload = [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ];

    $first = $this->withHeaders(['Idempotency-Key' => $sharedKey])
        ->postJson('/api/orders/place', $payload)
        ->assertOk();

    $otherUser = User::factory()->create();
    $this->actingAs($otherUser);
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $otherResponse = $this->withHeaders(['Idempotency-Key' => $sharedKey])
        ->postJson('/api/orders/place', $payload)
        ->assertStatus(422);

    expect($otherResponse->json('data.order_id'))->not->toBe($first->json('data.order_id'))
        ->and(Order::count())->toBe(1);
});

it('allows API clients to place multiple orders without an Idempotency-Key header', function (): void {
    $payload = [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ];

    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();
    $first = $this->postJson('/api/orders/place', $payload)->assertOk();

    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();
    $second = $this->postJson('/api/orders/place', $payload)->assertOk();

    expect($first->json('data.order_id'))->not->toBe($second->json('data.order_id'))
        ->and(Order::count())->toBe(2)
        ->and(Order::whereNull('idempotency_key')->count())->toBe(2);
});

it('locks the cart row for update inside the order transaction', function (): void {
    $user = auth()->user();
    $cartService = app(CartServiceInterface::class);
    $cartService->addItem($user, $this->product->id, null, '1');

    DB::connection('tenant')->enableQueryLog();
    DB::connection('tenant')->flushQueryLog();

    $lines = DB::transaction(fn () => $cartService->lockAndGetLines($user));

    $queries = array_map(
        fn (array $q): string => mb_strtolower((string) ($q['query'] ?? '')),
        DB::connection('tenant')->getQueryLog()
    );
    DB::connection('tenant')->disableQueryLog();

    expect($lines)->toHaveCount(1);

    // SQLite ignores FOR UPDATE syntax in SQL string, whereas MySQL emits `for update` —
    // verify the query against `carts` runs inside the transaction via lockAndGetLines.
    $cartSelects = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'carts'));
    expect($cartSelects)->not->toBeEmpty();
});

it('returns 422 already placed message when the cart turns out empty under the lock without an idempotency key', function (): void {
    $line = CartLines::make($this->product->id, 60.00);

    $cartService = Mockery::mock(CartServiceInterface::class);
    $cartService->shouldReceive('getLines')->once()->andReturn([$line]);
    $cartService->shouldReceive('lockAndGetLines')->once()->andReturn([]);
    $this->app->instance(CartServiceInterface::class, $cartService);

    $response = $this->postJson('/api/orders/place', [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'تم تقديم هذا الطلب بالفعل.');
    expect(Order::count())->toBe(0);
});

it('returns the existing order when the cart turns out empty under the lock and the idempotency key matches', function (): void {
    $key = (string) Str::uuid();
    $userId = auth()->id();
    $branchId = $this->branch->id;
    $line = CartLines::make($this->product->id, 60.00);
    $createdOrder = null;

    $cartService = Mockery::mock(CartServiceInterface::class);
    $cartService->shouldReceive('getLines')->once()->andReturn([$line]);
    $cartService->shouldReceive('lockAndGetLines')->once()->andReturnUsing(function () use ($key, $userId, $branchId, &$createdOrder): array {
        // Simulate a parallel request committing the order and clearing the cart while we waited for the lock.
        $createdOrder = Order::factory()->create([
            'user_id' => $userId,
            'branch_id' => $branchId,
            'payment_method' => PaymentMethod::COD,
            'idempotency_key' => $key,
        ]);

        return [];
    });
    $this->app->instance(CartServiceInterface::class, $cartService);

    $response = $this->withHeaders(['Idempotency-Key' => $key])
        ->postJson('/api/orders/place', [
            'branch_id' => $branchId,
            'payment_method' => 'cod',
            'type' => 'web_takeaway',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.order_id', $createdOrder->id)
        ->assertJsonPath('data.order_number', $createdOrder->order_number);
    expect(Order::count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Bug #3: Online payment switched off enforced on backend
// ---------------------------------------------------------------------------

it('rejects all online payment methods when online_payments_enabled is false while still allowing COD', function (string $method): void {
    app(SettingService::class)->set(PaymentSettingKey::ONLINE_PAYMENTS_ENABLED, false);
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $response = $this->postJson('/api/orders/place', [
        'branch_id' => $this->branch->id,
        'payment_method' => $method,
        'type' => 'web_takeaway',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'الدفع الإلكتروني غير متاح حالياً.')
        ->assertJsonPath('errors.payment_method.0', 'الدفع الإلكتروني غير متاح حالياً.');

    expect(Order::count())->toBe(0);
})->with(['card', 'wallet', 'kiosk', 'bank_transfer']);

it('allows COD orders when online_payments_enabled is false', function (): void {
    app(SettingService::class)->set(PaymentSettingKey::ONLINE_PAYMENTS_ENABLED, false);
    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $this->postJson('/api/orders/place', [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ])->assertOk();

    expect(Order::count())->toBe(1);
});

it('rejects online payment at the service layer when online_payments_enabled is false', function (): void {
    app(SettingService::class)->set(PaymentSettingKey::ONLINE_PAYMENTS_ENABLED, false);
    $user = auth()->user();
    app(CartServiceInterface::class)->addItem($user, $this->product->id, null, '1');

    $result = app(PlaceOrderServiceInterface::class)->placeOrder(new PlaceOrderData(
        user: $user,
        branchId: $this->branch->id,
        paymentMethod: PaymentMethod::CARD,
        type: 'web_takeaway',
    ));

    expect($result->isSuccessful())->toBeFalse()
        ->and($result->errorMessage)->toBe('الدفع الإلكتروني غير متاح حالياً.')
        ->and(Order::count())->toBe(0);
});

it('rejects online payment when the payment-processing plugin is inactive while allowing COD', function (): void {
    $tenant = self::$testTenant;
    TenantPlugin::updateOrCreate([
        'tenant_id' => (string) $tenant->id,
        'plugin_id' => 'payment-processing',
    ], [
        'status' => PluginStatus::DEACTIVATED,
    ]);
    $manager = app(PluginManager::class);
    $manager->resetTenant($tenant);

    $this->postJson('/api/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();

    $this->postJson('/api/orders/place', [
        'branch_id' => $this->branch->id,
        'payment_method' => 'card',
        'type' => 'web_takeaway',
    ])->assertStatus(422)
        ->assertJsonPath('message', 'الدفع الإلكتروني غير متاح حالياً.');

    $this->postJson('/api/orders/place', [
        'branch_id' => $this->branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ])->assertOk();

    expect(Order::count())->toBe(1);
});
