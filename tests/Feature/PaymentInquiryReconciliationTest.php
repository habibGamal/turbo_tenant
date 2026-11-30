<?php

declare(strict_types=1);

use App\Core\Plugins\Enums\PluginStatus;
use App\Models\TenantPlugin;
use App\Models\User;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Enums\OrderPosStatus;
use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\OrderType;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Events\OrderPaymentCompleted;
use App\Plugins\OrderManagement\src\Filament\Resources\Orders\Pages\ViewOrder;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\DTOs\PaymentProcessingConfig;
use App\Plugins\PaymentProcessing\src\Models\PaymentEvent;
use App\Plugins\PaymentProcessing\src\Services\GatewayRegistry;
use App\Plugins\PaymentProcessing\src\Services\PaymentInquiryService;
use App\Plugins\PaymentProcessing\src\Services\PaymobService;
use App\Plugins\PosIntegration\src\Jobs\SendOrderToPosJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

function configurePaymobForTest(
    string $publicKey = 'pk_test_123',
    string $secretKey = 'sk_test_123',
    string $hmacSecret = 'hmac_test_123',
    string $currency = 'EGP',
): void {
    app()->instance(PaymentProcessingConfig::class, new PaymentProcessingConfig(
        activeGateway: 'paymob',
        paymobBaseUrl: 'https://accept.paymob.com',
        paymobSecretKey: $secretKey,
        paymobPublicKey: $publicKey,
        paymobIntegrationIds: [12345],
        paymobHmacSecret: $hmacSecret,
        paymobCurrency: $currency,
    ));

    app()->forgetInstance(PaymobService::class);
    app()->forgetInstance(GatewayRegistry::class);
    app()->forgetInstance(PaymentInquiryService::class);
}

function createPendingPaymobOrder(array $overrides = []): Order
{
    $branch = Branch::factory()->create([
        'link' => 'https://pos.example.com',
    ]);

    return Order::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'type' => OrderType::WEB_DELIVERY,
        'status' => OrderStatus::PENDING,
        'payment_method' => PaymentMethod::CARD,
        'payment_status' => PaymentStatus::PENDING,
        'pos_status' => OrderPosStatus::NOT_READY,
        'merchant_order_id' => 'ORD_TEST_'.uniqid(),
        'paymob_order_id' => 'pi_test_'.uniqid(),
        'total' => 150.00,
        'payment_data' => [
            'gateway' => 'paymob',
            'intention_id' => 'pi_test_1',
            'intention_order_id' => 900001,
            'client_secret' => 'cs_test_'.uniqid(),
        ],
    ], $overrides));
}

function paymobIntentionResponse(Order $order, array $overrides = []): array
{
    return array_merge([
        'id' => $order->payment_data['intention_id'] ?? 'pi_test_1',
        'order_id' => $order->payment_data['intention_order_id'] ?? 900001,
        'special_reference' => $order->merchant_order_id,
        'status' => 'intended',
        'confirmed' => false,
        'paid' => false,
        'intention_detail' => [
            'amount' => (int) round(((float) $order->total) * 100),
            'currency' => 'EGP',
        ],
    ], $overrides);
}

beforeEach(function () {
    configurePaymobForTest();
});

it('marks order paid once, dispatches POS delivery, and records inquiry payment event when Paymob confirms payment', function () {
    Queue::fake();
    $order = createPendingPaymobOrder();
    $clientSecret = $order->payment_data['client_secret'];

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$clientSecret}/" => Http::response(
            paymobIntentionResponse($order, [
                'status' => 'paid',
                'confirmed' => true,
                'paid' => true,
                'transaction_id' => 445566,
            ]),
            200
        ),
    ]);

    $outcome = app(PaymentInquiryService::class)->inquireOrder($order);

    expect($outcome->status)->toBe('confirmed');

    $fresh = $order->fresh();
    expect($fresh->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($fresh->transaction_id)->toBe('445566')
        ->and($fresh->pos_status)->toBe(OrderPosStatus::QUEUED)
        ->and($fresh->payment_data['confirmation_source'] ?? null)->toBe('inquiry');

    Queue::assertPushed(SendOrderToPosJob::class, 1);

    $event = PaymentEvent::where('gateway', 'paymob')
        ->where('transaction_id', '445566')
        ->first();

    expect($event)->not->toBeNull()
        ->and($event->event_type)->toBe('INQUIRY')
        ->and($event->result)->toBe('completed');
});

it('leaves pending order unchanged when Paymob reports it is still pending, then completes on later paid inquiry', function () {
    Event::fake([OrderPaymentCompleted::class]);
    $order = createPendingPaymobOrder();
    $clientSecret = $order->payment_data['client_secret'];

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$clientSecret}/" => Http::sequence()
            ->push(paymobIntentionResponse($order, ['status' => 'intended', 'paid' => false, 'confirmed' => false]), 200)
            ->push(paymobIntentionResponse($order, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 777111]), 200),
    ]);

    $first = app(PaymentInquiryService::class)->inquireOrder($order);

    expect($first->status)->toBe('pending')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and(PaymentEvent::count())->toBe(0);
    Event::assertNotDispatched(OrderPaymentCompleted::class);

    $second = app(PaymentInquiryService::class)->inquireOrder($order->fresh());

    expect($second->status)->toBe('confirmed')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED);
    Event::assertDispatchedTimes(OrderPaymentCompleted::class, 1);
});

it('marks order failed when Paymob inquiry reports failed or declined', function () {
    Event::fake([OrderPaymentCompleted::class]);
    $order = createPendingPaymobOrder();
    $clientSecret = $order->payment_data['client_secret'];

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$clientSecret}/" => Http::response(
            paymobIntentionResponse($order, [
                'status' => 'declined',
                'confirmed' => false,
                'paid' => false,
                'transaction_id' => 888222,
            ]),
            200
        ),
    ]);

    $outcome = app(PaymentInquiryService::class)->inquireOrder($order);

    expect($outcome->status)->toBe('failed')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::FAILED)
        ->and(PaymentEvent::where('transaction_id', '888222')->where('event_type', 'INQUIRY')->where('result', 'failed')->exists())->toBeTrue();

    Event::assertNotDispatched(OrderPaymentCompleted::class);
});

it('leaves already completed, failed, or refunded orders alone with no double processing', function (PaymentStatus $finalStatus) {
    Event::fake([OrderPaymentCompleted::class]);
    Http::fake();

    $order = createPendingPaymobOrder([
        'payment_status' => $finalStatus,
        'transaction_id' => 'TXN-EXISTING-1',
    ]);

    $outcome = app(PaymentInquiryService::class)->inquireOrder($order);

    expect($outcome->status)->toBe('already_final')
        ->and($order->fresh()->payment_status)->toBe($finalStatus)
        ->and($order->fresh()->transaction_id)->toBe('TXN-EXISTING-1');

    Http::assertNothingSent();
    Event::assertNotDispatched(OrderPaymentCompleted::class);
})->with([
    PaymentStatus::COMPLETED,
    PaymentStatus::FAILED,
    PaymentStatus::REFUNDED,
]);

it('leaves order unchanged on network error and allows later scheduled retry', function () {
    Event::fake([OrderPaymentCompleted::class]);
    $order = createPendingPaymobOrder([
        'created_at' => now()->subMinutes(15),
    ]);
    $clientSecret = $order->payment_data['client_secret'];

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$clientSecret}/" => Http::sequence()
            ->pushFailedConnection('Connection refused')
            ->push(paymobIntentionResponse($order, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 999333]), 200),
    ]);

    $this->artisan('payments:reconcile')->assertSuccessful();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
    Event::assertNotDispatched(OrderPaymentCompleted::class);

    // Within 5 minutes: cooldown skips inquiry
    $this->artisan('payments:reconcile')->assertSuccessful();
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PENDING);

    // After 5 minutes: retried and confirmed
    $this->travel(5)->minutes();
    $this->artisan('payments:reconcile')->assertSuccessful();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($order->fresh()->transaction_id)->toBe('999333');
    Event::assertDispatchedTimes(OrderPaymentCompleted::class, 1);
});

it('enforces the 10-minute to 48-hour selection window, online-only filter, per-run cap, and 5-minute cooldown in payments:reconcile', function () {
    Event::fake([OrderPaymentCompleted::class]);

    $tooRecent = createPendingPaymobOrder([
        'created_at' => now()->subMinutes(9),
        'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_recent'],
    ]);
    $tooOld = createPendingPaymobOrder([
        'created_at' => now()->subHours(49),
        'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_old'],
    ]);
    $codOrder = createPendingPaymobOrder([
        'payment_method' => PaymentMethod::COD,
        'created_at' => now()->subMinutes(30),
        'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_cod'],
    ]);
    $eligible1 = createPendingPaymobOrder([
        'created_at' => now()->subMinutes(40),
        'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_elig_1', 'intention_order_id' => 910001],
    ]);
    $eligible2 = createPendingPaymobOrder([
        'created_at' => now()->subMinutes(20),
        'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_elig_2', 'intention_order_id' => 910002],
    ]);

    Http::fake([
        'https://accept.paymob.com/v1/intention/element/pk_test_123/cs_elig_1/' => Http::response(
            paymobIntentionResponse($eligible1, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 111001]),
            200
        ),
        'https://accept.paymob.com/v1/intention/element/pk_test_123/cs_elig_2/' => Http::response(
            paymobIntentionResponse($eligible2, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 111002]),
            200
        ),
    ]);

    // Cap of 1 processes only the oldest eligible order (eligible1)
    $this->artisan('payments:reconcile', ['--limit' => 1])->assertSuccessful();

    expect($tooRecent->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($tooOld->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($codOrder->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($eligible1->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($eligible2->fresh()->payment_status)->toBe(PaymentStatus::PENDING);

    // Next run processes eligible2, and never hits cs_recent, cs_old, cs_cod
    $this->artisan('payments:reconcile', ['--limit' => 1])->assertSuccessful();

    expect($eligible2->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED);

    Http::assertSentCount(2);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cs_recent')
        || str_contains($request->url(), 'cs_old')
        || str_contains($request->url(), 'cs_cod'));
});

it('skips tenants without active payment-processing plugin during reconciliation', function () {
    TenantPlugin::where('tenant_id', (string) self::$testTenant->id)
        ->where('plugin_id', 'payment-processing')
        ->update(['status' => PluginStatus::DEACTIVATED]);

    app(App\Core\Plugins\Services\PluginManager::class)->resetTenant(self::$testTenant);

    $order = createPendingPaymobOrder([
        'created_at' => now()->subMinutes(20),
    ]);

    Http::fake();

    $this->artisan('payments:reconcile')->assertSuccessful();

    Http::assertNothingSent();
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
});

it('registers payments:reconcile in the Laravel schedule every five minutes', function () {
    $events = collect(app(Schedule::class)->events());

    $matching = $events->first(fn ($event) => str_contains((string) $event->command, 'payments:reconcile'));

    expect($matching)->not->toBeNull()
        ->and($matching->expression)->toBe('*/5 * * * *');
});

it('shows and runs the admin check payment action on ViewOrder for pending online orders', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $paidOrder = createPendingPaymobOrder();
    $paidSecret = $paidOrder->payment_data['client_secret'];

    $pendingOrder = createPendingPaymobOrder();
    $pendingSecret = $pendingOrder->payment_data['client_secret'];

    $errorOrder = createPendingPaymobOrder();
    $errorSecret = $errorOrder->payment_data['client_secret'];

    $codOrder = createPendingPaymobOrder([
        'payment_method' => PaymentMethod::COD,
    ]);
    $completedOrder = createPendingPaymobOrder([
        'payment_status' => PaymentStatus::COMPLETED,
    ]);

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$paidSecret}/" => Http::response(
            paymobIntentionResponse($paidOrder, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 654321]),
            200
        ),
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$pendingSecret}/" => Http::response(
            paymobIntentionResponse($pendingOrder, ['status' => 'intended', 'paid' => false, 'confirmed' => false]),
            200
        ),
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$errorSecret}/" => Http::response(['detail' => 'Upstream error'], 503),
    ]);

    livewire(ViewOrder::class, ['record' => $codOrder->id])
        ->assertActionHidden('check_payment');

    livewire(ViewOrder::class, ['record' => $completedOrder->id])
        ->assertActionHidden('check_payment');

    livewire(ViewOrder::class, ['record' => $paidOrder->id])
        ->assertActionVisible('check_payment')
        ->callAction('check_payment')
        ->assertNotified('تم تأكيد الدفع وإرسال الطلب.');

    expect($paidOrder->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($paidOrder->fresh()->pos_status)->toBe(OrderPosStatus::QUEUED);

    livewire(ViewOrder::class, ['record' => $pendingOrder->id])
        ->assertActionVisible('check_payment')
        ->callAction('check_payment')
        ->assertNotified('لم يكتمل الدفع بعد لدى Paymob.');

    expect($pendingOrder->fresh()->payment_status)->toBe(PaymentStatus::PENDING);

    livewire(ViewOrder::class, ['record' => $errorOrder->id])
        ->assertActionVisible('check_payment')
        ->callAction('check_payment')
        ->assertNotified('تعذر الاستعلام من Paymob، حاول لاحقاً.');

    expect($errorOrder->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
});

it('inquires Paymob synchronously once on customer return page without trusting query parameters', function () {
    Queue::fake();

    // Case 1: query params say success=true, Paymob server says still intended/pending -> stays pending
    $pendingOrder = createPendingPaymobOrder();
    $pendingSecret = $pendingOrder->payment_data['client_secret'];

    // Case 2: query params say success=false, Paymob server says paid=true -> confirmed paid!
    $paidOrder = createPendingPaymobOrder();
    $paidSecret = $paidOrder->payment_data['client_secret'];

    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$pendingSecret}/" => Http::response(
            paymobIntentionResponse($pendingOrder, ['status' => 'intended', 'paid' => false, 'confirmed' => false]),
            200
        ),
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$paidSecret}/" => Http::response(
            paymobIntentionResponse($paidOrder, ['status' => 'paid', 'paid' => true, 'confirmed' => true, 'transaction_id' => 321987]),
            200
        ),
    ]);

    $this->get("/orders/{$pendingOrder->id}/payment/callback?success=true&pending=false")
        ->assertRedirect("/orders/{$pendingOrder->id}/payment/callback?status=pending");
    expect($pendingOrder->fresh()->payment_status)->toBe(PaymentStatus::PENDING);

    $this->get("/orders/{$paidOrder->id}/payment/callback?success=false")
        ->assertRedirect("/orders/{$paidOrder->id}/payment/callback?status=success");

    expect($paidOrder->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($paidOrder->fresh()->transaction_id)->toBe('321987')
        ->and($paidOrder->fresh()->pos_status)->toBe(OrderPosStatus::QUEUED);

    Queue::assertPushed(SendOrderToPosJob::class, 1);

    // Case 3: network error on callback leaves order pending
    $errorOrder = createPendingPaymobOrder();
    $errorSecret = $errorOrder->payment_data['client_secret'];
    Http::fake([
        "https://accept.paymob.com/v1/intention/element/pk_test_123/{$errorSecret}/" => Http::failedConnection('Timeout'),
    ]);

    $this->get("/orders/{$errorOrder->id}/payment/callback?success=true")
        ->assertRedirect("/orders/{$errorOrder->id}/payment/callback?status=pending");

    expect($errorOrder->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
});

it('does not double-process an order when inquiry runs after a signed webhook already confirmed payment', function () {
    Queue::fake();
    $order = createPendingPaymobOrder();

    $transaction = [
        'amount_cents' => (int) round(((float) $order->total) * 100),
        'created_at' => '2026-11-30T10:00:00.000000',
        'currency' => 'EGP',
        'error_occured' => false,
        'has_parent_transaction' => false,
        'id' => '998877',
        'integration_id' => 12345,
        'is_3d_secure' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_refunded' => false,
        'is_standalone_payment' => true,
        'is_voided' => false,
        'order' => [
            'id' => 900001,
            'merchant_order_id' => $order->merchant_order_id,
        ],
        'owner' => 1,
        'pending' => false,
        'source_data' => [
            'pan' => '2346',
            'sub_type' => 'MasterCard',
            'type' => 'card',
        ],
        'success' => true,
    ];

    $hmacKeys = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction',
        'id', 'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded',
        'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending',
        'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];
    $concat = '';
    foreach ($hmacKeys as $key) {
        $val = data_get($transaction, $key, '');
        $concat .= is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
    }
    $hmac = hash_hmac('sha512', $concat, 'hmac_test_123');

    $this->postJson("/api/webhooks/paymob?hmac={$hmac}", ['type' => 'TRANSACTION', 'obj' => $transaction])
        ->assertOk();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::COMPLETED)
        ->and($order->fresh()->transaction_id)->toBe('998877');
    Queue::assertPushed(SendOrderToPosJob::class, 1);

    Http::fake();
    $outcome = app(PaymentInquiryService::class)->inquireOrder($order->fresh());

    expect($outcome->status)->toBe('already_final')
        ->and($order->fresh()->transaction_id)->toBe('998877');
    Http::assertNothingSent();
    Queue::assertPushed(SendOrderToPosJob::class, 1);
    expect(PaymentEvent::where('merchant_order_id', $order->merchant_order_id)->count())->toBe(1);
});
