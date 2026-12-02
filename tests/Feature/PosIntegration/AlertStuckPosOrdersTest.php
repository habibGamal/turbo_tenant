<?php

declare(strict_types=1);

use App\Core\Plugins\Enums\PluginStatus;
use App\Core\Plugins\Services\PluginManager;
use App\Models\PosStuckOrderAlert;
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
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;

function createAlertCandidateOrder(array $overrides = []): Order
{
    $branch = $overrides['branch_id'] ?? Branch::factory()->create([
        'name' => 'فرع المعادي',
        'link' => 'https://pos.example.com',
    ])->id;

    unset($overrides['branch_id']);

    $createdAt = $overrides['created_at'] ?? now()->subMinutes(45);
    unset($overrides['created_at']);

    $order = Order::factory()->create(array_merge([
        'branch_id' => $branch,
        'type' => OrderType::WEB_DELIVERY,
        'status' => OrderStatus::PENDING,
        'payment_method' => PaymentMethod::COD,
        'payment_status' => PaymentStatus::PENDING,
        'pos_status' => OrderPosStatus::RETRY_WAIT,
        'customer_name' => 'أحمد محمد',
        'customer_phone' => '01012345678',
        'total' => 245.50,
    ], $overrides));

    $order->timestamps = false;
    $order->forceFill([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ])->saveQuietly();
    $order->timestamps = true;

    return $order->fresh();
}

beforeEach(function (): void {
    config([
        'pos_alerts.email' => 'ops@example.com',
        'pos_alerts.threshold_minutes' => 30,
        'pos_alerts.max_age_hours' => 48,
    ]);
});

it('emails once for stuck paid online and COD orders older than 30 minutes and records alert rows', function (): void {
    Mail::fake();

    $codOrder = createAlertCandidateOrder([
        'order_number' => 'ORD-STUCK-COD',
        'type' => OrderType::WEB_DELIVERY,
        'payment_method' => PaymentMethod::COD,
        'payment_status' => PaymentStatus::PENDING,
        'pos_status' => null,
        'created_at' => now()->subMinutes(40),
    ]);

    $paidOnlineOrder = createAlertCandidateOrder([
        'order_number' => 'ORD-STUCK-CARD',
        'type' => OrderType::WEB_TAKEAWAY,
        'payment_method' => PaymentMethod::CARD,
        'payment_status' => PaymentStatus::COMPLETED,
        'pos_status' => OrderPosStatus::FAILED,
        'pos_failure_reason' => 'POS timeout',
        'created_at' => now()->subMinutes(65),
    ]);

    OrderPosDelivery::query()->create([
        'order_id' => $paidOnlineOrder->id,
        'generation' => 'gen-1',
        'status' => OrderPosStatus::FAILED,
        'trigger' => 'auto',
        'last_error' => 'Connection refused to branch POS',
    ]);

    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    Mail::assertSentCount(1);
    Mail::assertSent(StuckPosOrdersAlert::class, function (StuckPosOrdersAlert $mail): bool {
        return $mail->hasTo('ops@example.com')
            && $mail->hasSubject('تنبيه: 2 طلب لم يصل إلى نقطة البيع منذ أكثر من 30 دقيقة');
    });

    expect(PosStuckOrderAlert::query()->count())->toBe(2)
        ->and(PosStuckOrderAlert::query()->where('tenant_id', (string) self::$testTenant->id)->where('order_id', $codOrder->id)->exists())->toBeTrue()
        ->and(PosStuckOrderAlert::query()->where('tenant_id', (string) self::$testTenant->id)->where('order_id', $paidOnlineOrder->id)->exists())->toBeTrue();

    // Second run: already alerted orders must not trigger another email
    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    Mail::assertSentCount(1);
});

it('ignores orders that are too recent, already sent, terminal, unpaid online, refunded, POS-origin, or older than max age', function (): void {
    Mail::fake();

    // Younger than 30 min
    createAlertCandidateOrder(['created_at' => now()->subMinutes(20)]);
    // Already sent
    createAlertCandidateOrder(['pos_status' => OrderPosStatus::SENT]);
    // Cancelled
    createAlertCandidateOrder(['status' => OrderStatus::CANCELLED]);
    // Delivered (completed)
    createAlertCandidateOrder(['status' => OrderStatus::DELIVERED]);
    // Returned
    createAlertCandidateOrder(['status' => OrderStatus::RETURNED]);
    // Unpaid online order (abandoned checkout)
    createAlertCandidateOrder([
        'payment_method' => PaymentMethod::CARD,
        'payment_status' => PaymentStatus::PENDING,
    ]);
    // Refunded order
    createAlertCandidateOrder([
        'payment_method' => PaymentMethod::CARD,
        'payment_status' => PaymentStatus::REFUNDED,
    ]);
    // POS-origin order
    createAlertCandidateOrder(['type' => OrderType::POS]);
    // Older than max age (48h)
    createAlertCandidateOrder(['created_at' => now()->subHours(49)]);

    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    Mail::assertNothingSent();
    expect(PosStuckOrderAlert::query()->count())->toBe(0);
});

it('exits 0 without sending when no alert email is configured', function (): void {
    Mail::fake();
    config(['pos_alerts.email' => '']);

    createAlertCandidateOrder(['created_at' => now()->subMinutes(45)]);

    $this->artisan('pos:alert-stuck-orders')
        ->expectsOutputToContain('not configured')
        ->assertSuccessful();

    Mail::assertNothingSent();
    expect(PosStuckOrderAlert::query()->count())->toBe(0);
});

it('prints candidates without sending mail or recording rows during --dry-run', function (): void {
    Mail::fake();

    createAlertCandidateOrder([
        'order_number' => 'ORD-DRY-RUN-1',
        'created_at' => now()->subMinutes(50),
    ]);

    $this->artisan('pos:alert-stuck-orders', ['--dry-run' => true])
        ->expectsOutputToContain('ORD-DRY-RUN-1')
        ->assertSuccessful();

    Mail::assertNothingSent();
    expect(PosStuckOrderAlert::query()->count())->toBe(0);
});

it('records nothing and exits with failure when sending the alert email throws', function (): void {
    createAlertCandidateOrder([
        'order_number' => 'ORD-MAIL-FAIL',
        'created_at' => now()->subMinutes(45),
    ]);

    Mail::shouldReceive('to')
        ->once()
        ->with('ops@example.com')
        ->andThrow(new RuntimeException('SMTP connection failed'));

    $this->artisan('pos:alert-stuck-orders')->assertFailed();

    expect(PosStuckOrderAlert::query()->count())->toBe(0);
});

it('renders Arabic subject, order number, store domain, and RTL footer in the email body', function (): void {
    Mail::fake();

    $order = createAlertCandidateOrder([
        'order_number' => 'ORD-BODY-9001',
        'pos_status' => null,
        'pos_failure_reason' => 'Branch POS unreachable',
        'created_at' => now()->subMinutes(55),
    ]);

    self::$testTenant->save();
    tenancy()->end();

    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    Mail::assertSent(StuckPosOrdersAlert::class, function (StuckPosOrdersAlert $mail) use ($order): bool {
        $html = $mail->render();

        return $mail->hasSubject('تنبيه: 1 طلب لم يصل إلى نقطة البيع منذ أكثر من 30 دقيقة')
            && str_contains($html, 'dir="rtl"')
            && str_contains($html, 'lang="ar"')
            && str_contains($html, 'ORD-BODY-9001')
            && str_contains($html, 'localhost')
            && str_contains($html, "https://localhost/admin/orders/{$order->id}")
            && str_contains($html, 'لم يبدأ الإرسال')
            && str_contains($html, 'Branch POS unreachable')
            && str_contains($html, 'لن يصلك تنبيه آخر عن هذه الطلبات.');
    });
});

it('skips tenants where pos-integration is not active and enforces the 50-order per-tenant cap oldest first', function (): void {
    Mail::fake();

    for ($i = 1; $i <= 52; $i++) {
        createAlertCandidateOrder([
            'order_number' => sprintf('ORD-CAP-%02d', $i),
            'created_at' => now()->subMinutes(100 - $i),
        ]);
    }

    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    expect(PosStuckOrderAlert::query()->count())->toBe(50)
        ->and(PosStuckOrderAlert::query()->where('order_number', 'ORD-CAP-01')->exists())->toBeTrue()
        ->and(PosStuckOrderAlert::query()->where('order_number', 'ORD-CAP-50')->exists())->toBeTrue()
        ->and(PosStuckOrderAlert::query()->where('order_number', 'ORD-CAP-51')->exists())->toBeFalse();

    // Next run picks up the remaining 2 orders
    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    expect(PosStuckOrderAlert::query()->count())->toBe(52)
        ->and(PosStuckOrderAlert::query()->where('order_number', 'ORD-CAP-51')->exists())->toBeTrue()
        ->and(PosStuckOrderAlert::query()->where('order_number', 'ORD-CAP-52')->exists())->toBeTrue();

    // Deactivate plugin -> skipped
    TenantPlugin::query()
        ->where('tenant_id', (string) self::$testTenant->id)
        ->where('plugin_id', 'pos-integration')
        ->update(['status' => PluginStatus::DEACTIVATED]);

    app(PluginManager::class)->resetTenant(self::$testTenant);

    createAlertCandidateOrder([
        'order_number' => 'ORD-INACTIVE-SKIP',
        'created_at' => now()->subMinutes(45),
    ]);

    $this->artisan('pos:alert-stuck-orders')->assertSuccessful();

    expect(PosStuckOrderAlert::query()->where('order_number', 'ORD-INACTIVE-SKIP')->exists())->toBeFalse();
});

it('registers pos:alert-stuck-orders in the Laravel schedule every five minutes without overlapping', function (): void {
    $events = collect(app(Schedule::class)->events());

    $matching = $events->first(fn ($event): bool => str_contains((string) $event->command, 'pos:alert-stuck-orders'));

    expect($matching)->not->toBeNull()
        ->and($matching->expression)->toBe('*/5 * * * *')
        ->and($matching->withoutOverlapping)->toBeTrue();
});
