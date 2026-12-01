<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Payment;

use App\Plugins\OrderManagement\src\Contracts\PaymentIntention;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\DTOs\GatewayWebhookData;
use App\Plugins\PaymentProcessing\src\DTOs\PaymentProcessingConfig;
use App\Plugins\PaymentProcessing\src\DTOs\RefundResult;
use App\Plugins\PaymentProcessing\src\Services\PaymobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaymobServiceTest extends TestCase
{
    use RefreshDatabase;

    private const string HMAC_SECRET = 'test_paymob_hmac_secret';

    private PaymobService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $config = new PaymentProcessingConfig(
            paymobSecretKey: 'test_secret_key',
            paymobPublicKey: 'test_public_key',
            paymobBaseUrl: 'https://accept.paymob.com',
            paymobIntegrationIds: [12345],
            paymobHmacSecret: self::HMAC_SECRET,
            paymobCurrency: 'EGP',
        );

        $this->service = new PaymobService($config);
    }

    public function test_create_payment_intention_returns_payment_intention_on_success(): void
    {
        $order = Order::factory()->create([
            'total' => 150.00,
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/' => Http::response([
                'id' => 'intent_999',
                'client_secret' => 'cs_secret_123',
            ], 200),
        ]);

        $result = $this->service->createPaymentIntention(
            $order,
            ['email' => 'buyer@example.com'],
            'https://store.test/callback',
            'https://store.test/webhook'
        );

        $this->assertInstanceOf(PaymentIntention::class, $result);
        $this->assertTrue($result->successful);
        $this->assertNotNull($result->checkoutUrl);
        $this->assertStringContainsString('cs_secret_123', $result->checkoutUrl);
        $this->assertSame('intent_999', $result->data['id'] ?? null);
        $this->assertNull($result->error);
    }

    public function test_create_payment_intention_returns_payment_intention_on_failure(): void
    {
        $order = Order::factory()->create([
            'total' => 150.00,
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/' => Http::response([
                'detail' => 'Invalid integration ID',
            ], 400),
        ]);

        $result = $this->service->createPaymentIntention(
            $order,
            ['email' => 'buyer@example.com'],
            'https://store.test/callback',
            'https://store.test/webhook'
        );

        $this->assertInstanceOf(PaymentIntention::class, $result);
        $this->assertFalse($result->successful);
        $this->assertSame('Invalid integration ID', $result->error);
        $this->assertNull($result->checkoutUrl);
    }

    public function test_refund_transaction_returns_refund_result_on_success(): void
    {
        Http::fake([
            'https://accept.paymob.com/api/acceptance/void_refund/refund' => Http::response([
                'id' => 'ref_555',
                'success' => true,
            ], 200),
        ]);

        $result = $this->service->refundTransaction('12345', 50.00);

        $this->assertInstanceOf(RefundResult::class, $result);
        $this->assertTrue($result->successful);
        $this->assertSame('ref_555', $result->data['id'] ?? null);
        $this->assertNull($result->error);
    }

    public function test_refund_transaction_returns_refund_result_on_failure(): void
    {
        Http::fake([
            'https://accept.paymob.com/api/acceptance/void_refund/refund' => Http::response([
                'detail' => 'Transaction not found',
            ], 400),
        ]);

        $result = $this->service->refundTransaction('12345', 50.00);

        $this->assertInstanceOf(RefundResult::class, $result);
        $this->assertFalse($result->successful);
        $this->assertSame('Transaction not found', $result->error);
    }

    public function test_process_webhook_returns_gateway_webhook_data_and_unwraps_nested_obj(): void
    {
        $rawPayload = [
            'type' => 'TRANSACTION',
            'obj' => [
                'id' => 98765,
                'success' => true,
                'pending' => false,
                'amount_cents' => 15000,
                'currency' => 'EGP',
                'order' => [
                    'merchant_order_id' => 'ORD-PAYMOB-1',
                ],
                'source_data' => [
                    'type' => 'card',
                ],
            ],
        ];

        $result = $this->service->processWebhook($rawPayload);

        $this->assertInstanceOf(GatewayWebhookData::class, $result);
        $this->assertSame('98765', $result->transactionId);
        $this->assertSame('ORD-PAYMOB-1', $result->merchantOrderId);
        $this->assertSame(15000, $result->amountCents);
        $this->assertSame('EGP', $result->currency);
        $this->assertTrue($result->successful);
        $this->assertSame('completed', $result->paymentStatus);
    }

    public function test_validate_hmac_unwraps_nested_obj_payload_and_validates_signature(): void
    {
        $transaction = [
            'amount_cents' => 10000,
            'created_at' => '2026-10-30T10:00:00.000000',
            'currency' => 'EGP',
            'error_occured' => false,
            'has_parent_transaction' => false,
            'id' => 112233,
            'integration_id' => 12345,
            'is_3d_secure' => true,
            'is_auth' => false,
            'is_capture' => false,
            'is_refunded' => false,
            'is_standalone_payment' => true,
            'is_voided' => false,
            'order' => [
                'id' => 8888,
            ],
            'owner' => 1,
            'pending' => false,
            'source_data' => [
                'pan' => '1234',
                'sub_type' => 'Visa',
                'type' => 'card',
            ],
            'success' => true,
        ];

        // Compute expected HMAC from transaction object
        $keys = [
            'amount_cents',
            'created_at',
            'currency',
            'error_occured',
            'has_parent_transaction',
            'id',
            'integration_id',
            'is_3d_secure',
            'is_auth',
            'is_capture',
            'is_refunded',
            'is_standalone_payment',
            'is_voided',
            'order.id',
            'owner',
            'pending',
            'source_data.pan',
            'source_data.sub_type',
            'source_data.type',
            'success',
        ];

        $concatenated = '';
        foreach ($keys as $key) {
            $parts = explode('.', $key);
            $val = $transaction;
            foreach ($parts as $p) {
                $val = $val[$p] ?? '';
            }
            if (is_bool($val)) {
                $concatenated .= $val ? 'true' : 'false';
            } else {
                $concatenated .= (string) $val;
            }
        }

        $validHmac = hash_hmac('sha512', $concatenated, self::HMAC_SECRET);

        // Nested payload as sent by Paymob
        $wrappedPayload = [
            'type' => 'TRANSACTION',
            'obj' => $transaction,
        ];

        $this->assertTrue($this->service->validateHmac($wrappedPayload, $validHmac));
        $this->assertFalse($this->service->validateHmac($wrappedPayload, 'invalid_hmac'));
    }

    public function test_create_payment_intention_stores_client_secret_and_intention_metadata_in_payment_data(): void
    {
        $order = Order::factory()->create([
            'total' => 150.00,
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/' => Http::response([
                'id' => 'pi_test_123',
                'intention_order_id' => 987654,
                'client_secret' => 'egy_csk_test_abc',
            ], 201),
        ]);

        $result = $this->service->createPaymentIntention(
            $order,
            ['email' => 'buyer@example.com'],
            'https://store.test/callback',
            'https://store.test/webhook'
        );

        $this->assertTrue($result->successful);

        $fresh = $order->fresh();
        $this->assertSame('pi_test_123', $fresh->paymob_order_id);
        $this->assertIsArray($fresh->payment_data);
        $this->assertSame('paymob', $fresh->payment_data['gateway'] ?? null);
        $this->assertSame('pi_test_123', $fresh->payment_data['intention_id'] ?? null);
        $this->assertSame(987654, $fresh->payment_data['intention_order_id'] ?? null);
        $this->assertSame('egy_csk_test_abc', $fresh->payment_data['client_secret'] ?? null);
    }

    public function test_inquire_maps_paid_intention_response_to_gateway_webhook_data(): void
    {
        $order = Order::factory()->create([
            'merchant_order_id' => 'ORD_100_1',
            'total' => 250.00,
            'payment_data' => [
                'gateway' => 'paymob',
                'intention_id' => 'pi_test_paid',
                'intention_order_id' => 555001,
                'client_secret' => 'cs_paid_123',
            ],
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/element/test_public_key/cs_paid_123/' => Http::response([
                'id' => 'pi_test_paid',
                'order_id' => 555001,
                'special_reference' => 'ORD_100_1',
                'status' => 'paid',
                'confirmed' => true,
                'paid' => true,
                'transaction_id' => 778899,
                'intention_detail' => [
                    'amount' => 25000,
                    'currency' => 'EGP',
                ],
            ], 200),
        ]);

        $result = $this->service->inquire($order);

        $this->assertInstanceOf(GatewayWebhookData::class, $result);
        $this->assertSame('778899', $result->transactionId);
        $this->assertSame('ORD_100_1', $result->merchantOrderId);
        $this->assertSame(25000, $result->amountCents);
        $this->assertSame('EGP', $result->currency);
        $this->assertTrue($result->successful);
        $this->assertSame('completed', $result->paymentStatus);
    }

    public function test_inquire_maps_intended_unpaid_response_to_pending(): void
    {
        $order = Order::factory()->create([
            'merchant_order_id' => 'ORD_101_1',
            'total' => 100.00,
            'payment_data' => [
                'gateway' => 'paymob',
                'client_secret' => 'cs_pending_123',
            ],
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/element/test_public_key/cs_pending_123/' => Http::response([
                'id' => 'pi_test_pending',
                'order_id' => 555002,
                'special_reference' => 'ORD_101_1',
                'status' => 'intended',
                'confirmed' => false,
                'paid' => false,
                'intention_detail' => [
                    'amount' => 10000,
                    'currency' => 'EGP',
                ],
            ], 200),
        ]);

        $result = $this->service->inquire($order);

        $this->assertInstanceOf(GatewayWebhookData::class, $result);
        $this->assertFalse($result->successful);
        $this->assertSame('pending', $result->paymentStatus);
    }

    public function test_inquire_maps_failed_intention_response_to_failed(): void
    {
        $order = Order::factory()->create([
            'merchant_order_id' => 'ORD_102_1',
            'total' => 100.00,
            'payment_data' => [
                'gateway' => 'paymob',
                'client_secret' => 'cs_failed_123',
            ],
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/element/test_public_key/cs_failed_123/' => Http::response([
                'id' => 'pi_test_failed',
                'order_id' => 555003,
                'special_reference' => 'ORD_102_1',
                'status' => 'failed',
                'confirmed' => false,
                'paid' => false,
                'intention_detail' => [
                    'amount' => 10000,
                    'currency' => 'EGP',
                ],
            ], 200),
        ]);

        $result = $this->service->inquire($order);

        $this->assertInstanceOf(GatewayWebhookData::class, $result);
        $this->assertFalse($result->successful);
        $this->assertSame('failed', $result->paymentStatus);
    }

    public function test_inquire_returns_null_on_http_error_network_error_or_missing_client_secret(): void
    {
        $orderWithoutSecret = Order::factory()->create([
            'merchant_order_id' => 'ORD_NO_CS',
            'payment_data' => ['gateway' => 'paymob'],
        ]);

        $this->assertNull($this->service->inquire($orderWithoutSecret));

        $order = Order::factory()->create([
            'merchant_order_id' => 'ORD_ERR',
            'payment_data' => ['gateway' => 'paymob', 'client_secret' => 'cs_err'],
        ]);

        Http::fake([
            'https://accept.paymob.com/v1/intention/element/test_public_key/cs_err/' => Http::response([
                'detail' => 'Server Error',
            ], 500),
        ]);
        $this->assertNull($this->service->inquire($order));

        Http::fake([
            'https://accept.paymob.com/v1/intention/element/test_public_key/cs_err/' => Http::failedConnection('Connection timed out'),
        ]);
        $this->assertNull($this->service->inquire($order));
    }
}
