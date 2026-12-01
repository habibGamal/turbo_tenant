<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Services;

use App\Plugins\OrderManagement\src\Contracts\PaymentIntention;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentGatewayInterface;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentInquiryGatewayInterface;
use App\Plugins\PaymentProcessing\src\DTOs\GatewayWebhookData;
use App\Plugins\PaymentProcessing\src\DTOs\PaymentProcessingConfig;
use App\Plugins\PaymentProcessing\src\DTOs\RefundResult;
use App\Plugins\PaymentProcessing\src\Exceptions\PaymentGatewayNotConfiguredException;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymobService implements PaymentGatewayInterface, PaymentInquiryGatewayInterface
{
    public const ID = 'paymob';

    private string $baseUrl;

    private string $secretKey;

    private string $publicKey;

    private array $integrationIds;

    private string $hmacSecret;

    private string $currency;

    public function __construct(
        PaymentProcessingConfig $config
    ) {
        $this->baseUrl = $config->paymobBaseUrl;
        $this->secretKey = $config->paymobSecretKey;
        $this->publicKey = $config->paymobPublicKey;
        $this->integrationIds = $config->paymobIntegrationIds;
        $this->hmacSecret = $config->paymobHmacSecret;
        $this->currency = $config->paymobCurrency ?? 'EGP';
    }

    /**
     * Get the unique identifier for this gateway.
     */
    public function getGatewayId(): string
    {
        return self::ID;
    }

    /**
     * Get the configured currency for this gateway.
     */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /**
     * Create a payment intention for an order
     */
    public function createPaymentIntention(Order $order, array $billingData, string $redirectionUrl, string $notificationUrl): PaymentIntention
    {
        $merchantOrderId = $this->generateMerchantOrderId($order);
        $payload = [
            'amount' => $this->convertToSmallestUnit($order->total),
            'currency' => $this->currency,
            'payment_methods' => $this->integrationIds,
            // 'payment_methods' => [4874920],
            'items' => [],
            'billing_data' => $this->prepareBillingData($billingData),
            'customer' => [
                'first_name' => $billingData['first_name'] ?? 'NA',
                'last_name' => $billingData['last_name'] ?? 'NA',
                'email' => $billingData['email'] ?? 'customer@example.com',
                'phone_number' => $billingData['phone_number'] ?? '+201000000000',
            ],
            'merchant_order_id' => $merchantOrderId,
            'special_reference' => $merchantOrderId,
            'extras' => [
                'order_id' => (string) $order->id,
            ],
            'redirection_url' => $redirectionUrl,
            'notification_url' => $notificationUrl,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->secretKey,
                'Content-Type' => 'application/json',
            ])->post($this->baseUrl.'/v1/intention/', $payload);

            if ($response->successful()) {
                $data = $response->json();
                $dataArray = is_array($data) ? $data : [];
                $existingPaymentData = is_array($order->payment_data) ? $order->payment_data : [];
                $intentionMetadata = array_filter([
                    'gateway' => self::ID,
                    'intention_id' => $dataArray['id'] ?? null,
                    'intention_order_id' => $dataArray['intention_order_id'] ?? null,
                    'client_secret' => $dataArray['client_secret'] ?? null,
                ], static fn (mixed $value): bool => $value !== null && $value !== '');

                // Update order with merchant_order_id, paymob_order_id, and intention metadata
                $order->update([
                    'merchant_order_id' => $merchantOrderId,
                    'paymob_order_id' => $dataArray['id'] ?? null,
                    'payment_status' => 'pending',
                    'payment_data' => array_merge($existingPaymentData, $intentionMetadata),
                ]);

                Log::info('Paymob payment intention created', [
                    'order_id' => $order->id,
                    'intention_id' => $data['id'] ?? null,
                    'merchant_order_id' => $merchantOrderId,
                ]);

                return PaymentIntention::created(
                    checkoutUrl: $this->buildCheckoutUrl($data['client_secret']),
                    data: $data,
                );
            }

            Log::error('Paymob payment intention failed', [
                'order_id' => $order->id,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return PaymentIntention::failed(
                $response->json()['detail'] ?? 'Failed to create payment intention'
            );
        } catch (Exception $e) {
            Log::error('Paymob payment intention exception', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return PaymentIntention::failed(
                'Payment service error: '.$e->getMessage()
            );
        }
    }

    /**
     * Build the unified checkout URL
     */
    public function buildCheckoutUrl(string $clientSecret): string
    {
        return $this->baseUrl.'/unifiedcheckout/?'.http_build_query([
            'publicKey' => $this->publicKey,
            'clientSecret' => $clientSecret,
        ]);
    }

    /**
     * Validate HMAC signature from webhook
     */
    public function validateHmac(array $data, string $receivedHmac): bool
    {
        $this->ensureConfigured();

        if ($receivedHmac === '') {
            return false;
        }

        $transactionData = $data['obj'] ?? $data;
        $concatenatedString = $this->buildHmacStringForWebhook($transactionData);
        $calculatedHmac = hash_hmac('sha512', $concatenatedString, $this->hmacSecret);

        return hash_equals($calculatedHmac, $receivedHmac);
    }

    /**
     * Validate HMAC signature from callback redirect
     */
    public function validateCallbackHmac(array $data, string $receivedHmac): bool
    {
        $this->ensureConfigured();

        if ($receivedHmac === '') {
            return false;
        }

        $concatenatedString = $this->buildHmacStringForCallback($data);
        $calculatedHmac = hash_hmac('sha512', $concatenatedString, $this->hmacSecret);

        return hash_equals($calculatedHmac, $receivedHmac);
    }

    /**
     * Process webhook callback
     */
    public function processWebhook(array $webhookData): GatewayWebhookData
    {
        try {
            $transaction = $webhookData['obj'] ?? $webhookData;

            $transactionId = $transaction['id'] ?? null;
            $success = $transaction['success'] ?? false;
            $pending = $transaction['pending'] ?? false;
            $amountCents = $transaction['amount_cents'] ?? 0;
            $merchantOrderId = $transaction['order']['merchant_order_id'] ?? null;
            $paymentMethod = $transaction['source_data']['type'] ?? 'unknown';
            $isRefunded = $transaction['is_refunded'] ?? false;
            $isVoided = $transaction['is_voided'] ?? false;
            $currency = $transaction['currency'] ?? $this->currency;

            // Determine payment status
            $paymentStatus = $this->determinePaymentStatus($success, $pending, $isRefunded, $isVoided);

            return new GatewayWebhookData(
                transactionId: (string) $transactionId,
                merchantOrderId: (string) $merchantOrderId,
                amountCents: (int) $amountCents,
                currency: (string) $currency,
                successful: (bool) $success,
                paymentStatus: $paymentStatus,
                raw: $transaction,
                paymentData: json_encode($transaction) ?: null,
            );
        } catch (Exception $e) {
            Log::error('Error processing Paymob webhook', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Determine whether this order can be inquired with Paymob's Retrieve Intention endpoint.
     */
    public function canInquire(Order $order): bool
    {
        return mb_trim($this->publicKey) !== ''
            && mb_trim($this->secretKey) !== ''
            && $this->extractClientSecret($order) !== null;
    }

    /**
     * Inquire Paymob server-to-server for the current state of an order's payment intention.
     */
    public function inquire(Order $order): ?GatewayWebhookData
    {
        if (mb_trim($this->publicKey) === '' || mb_trim($this->secretKey) === '') {
            Log::warning('Paymob inquiry skipped: credentials not configured', [
                'order_id' => $order->id,
                'merchant_order_id' => $order->merchant_order_id,
                'source' => 'inquiry',
                'result' => 'not_configured',
            ]);

            return null;
        }

        $clientSecret = $this->extractClientSecret($order);
        if ($clientSecret === null) {
            Log::warning('Paymob inquiry skipped: missing intention client_secret', [
                'order_id' => $order->id,
                'merchant_order_id' => $order->merchant_order_id,
                'source' => 'inquiry',
                'result' => 'missing_client_secret',
            ]);

            return null;
        }

        $endpoint = mb_rtrim($this->baseUrl, '/')
            .'/v1/intention/element/'
            .rawurlencode($this->publicKey)
            .'/'
            .rawurlencode($clientSecret)
            .'/';

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->secretKey,
                'Content-Type' => 'application/json',
            ])->timeout(5)->get($endpoint);

            if (! $response->successful()) {
                Log::warning('Paymob intention inquiry failed', [
                    'order_id' => $order->id,
                    'merchant_order_id' => $order->merchant_order_id,
                    'source' => 'inquiry',
                    'status' => $response->status(),
                    'result' => 'http_error',
                ]);

                return null;
            }

            $data = $response->json();
            if (! is_array($data) || ! $this->hasValidIntentionPayload($data)) {
                Log::warning('Paymob intention inquiry returned unexpected payload', [
                    'order_id' => $order->id,
                    'merchant_order_id' => $order->merchant_order_id,
                    'source' => 'inquiry',
                    'result' => 'invalid_payload',
                ]);

                return null;
            }

            return $this->mapIntentionToGatewayWebhookData($order, $data);
        } catch (Throwable $e) {
            Log::error('Paymob intention inquiry exception', [
                'order_id' => $order->id,
                'merchant_order_id' => $order->merchant_order_id,
                'source' => 'inquiry',
                'result' => 'exception',
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Refund a transaction
     */
    public function refundTransaction(string $transactionId, float $amount): RefundResult
    {
        $payload = [
            'transaction_id' => (int) $transactionId,
            'amount_cents' => $this->convertToSmallestUnit($amount),
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->secretKey,
                'Content-Type' => 'application/json',
            ])->post($this->baseUrl.'/api/acceptance/void_refund/refund', $payload);

            if ($response->successful()) {
                $data = $response->json();

                Log::info('Paymob refund successful', [
                    'transaction_id' => $transactionId,
                    'refund_id' => $data['id'] ?? null,
                    'amount' => $amount,
                ]);

                return RefundResult::success($data);
            }

            Log::error('Paymob refund failed', [
                'transaction_id' => $transactionId,
                'status' => $response->status(),
            ]);

            return RefundResult::failure($response->json()['detail'] ?? 'Refund failed');
        } catch (Exception $e) {
            Log::error('Paymob refund exception', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            return RefundResult::failure('Refund service error: '.$e->getMessage());
        }
    }

    /**
     * Convert from smallest currency unit to main unit
     */
    public function convertFromSmallestUnit(int $amountCents): float
    {
        return $amountCents / 100;
    }

    private function ensureConfigured(): void
    {
        if (mb_trim($this->hmacSecret) === '') {
            throw new PaymentGatewayNotConfiguredException('Paymob HMAC secret is not configured.');
        }
    }

    private function extractClientSecret(Order $order): ?string
    {
        /** @var mixed $paymentData */
        $paymentData = $order->payment_data;

        if (is_string($paymentData) && $paymentData !== '') {
            $decoded = json_decode($paymentData, true);
            $paymentData = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($paymentData)) {
            return null;
        }

        $clientSecret = $paymentData['client_secret'] ?? null;

        return is_string($clientSecret) && mb_trim($clientSecret) !== '' ? $clientSecret : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasValidIntentionPayload(array $data): bool
    {
        return array_key_exists('id', $data)
            || array_key_exists('intention_detail', $data)
            || array_key_exists('status', $data)
            || array_key_exists('paid', $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mapIntentionToGatewayWebhookData(Order $order, array $data): GatewayWebhookData
    {
        $intentionDetail = is_array($data['intention_detail'] ?? null) ? $data['intention_detail'] : [];
        $amountCents = (int) ($intentionDetail['amount'] ?? $data['amount_cents'] ?? $data['amount'] ?? 0);
        $currency = (string) ($intentionDetail['currency'] ?? $data['currency'] ?? $this->currency);
        $merchantOrderId = (string) (
            $data['special_reference']
            ?? $data['merchant_order_id']
            ?? ($data['order']['merchant_order_id'] ?? null)
            ?? $order->merchant_order_id
            ?? ''
        );

        $paymentStatus = $this->determineIntentionPaymentStatus($data);
        $successful = $paymentStatus === 'completed';

        $transactionId = $this->extractIntentionTransactionId($order, $data);

        $sanitizedSummary = array_filter([
            'gateway' => self::ID,
            'intention_id' => $data['id'] ?? null,
            'intention_order_id' => $data['order_id'] ?? $data['intention_order_id'] ?? null,
            'inquiry_status' => $data['status'] ?? null,
            'paid' => $data['paid'] ?? null,
            'confirmed' => $data['confirmed'] ?? null,
            'confirmation_source' => $successful ? 'inquiry' : null,
        ], static fn (mixed $value): bool => $value !== null);

        return new GatewayWebhookData(
            transactionId: $transactionId,
            merchantOrderId: $merchantOrderId,
            amountCents: $amountCents,
            currency: $currency,
            successful: $successful,
            paymentStatus: $paymentStatus,
            raw: $data,
            paymentData: json_encode($sanitizedSummary) ?: null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function determineIntentionPaymentStatus(array $data): string
    {
        if ((bool) ($data['is_refunded'] ?? false)) {
            return 'refunded';
        }

        if ((bool) ($data['is_voided'] ?? false)) {
            return 'failed';
        }

        $status = mb_strtolower((string) ($data['status'] ?? ''));
        $paid = $data['paid'] ?? null;

        if ($paid === true || in_array($status, ['paid', 'completed', 'succeeded', 'success'], true)) {
            return 'completed';
        }

        if (in_array($status, ['failed', 'declined', 'canceled', 'cancelled', 'expired', 'voided', 'rejected'], true)) {
            return 'failed';
        }

        if (array_key_exists('success', $data)) {
            $pending = (bool) ($data['pending'] ?? false);
            if ($data['success'] === false && ! $pending) {
                return 'failed';
            }

            if ($data['success'] === true && ! $pending) {
                return 'completed';
            }
        }

        // Anything else (Paymob returns "intended" until the card is charged) stays pending:
        // an unknown status never marks an order paid.
        return 'pending';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractIntentionTransactionId(Order $order, array $data): string
    {
        $directId = $data['transaction_id'] ?? $data['trx_id'] ?? null;
        if ($directId !== null && (string) $directId !== '') {
            return (string) $directId;
        }

        $transactions = $data['transactions'] ?? null;
        if (is_array($transactions) && $transactions !== []) {
            $latest = end($transactions);
            if (is_array($latest) && isset($latest['id']) && (string) $latest['id'] !== '') {
                return (string) $latest['id'];
            }
        }

        if ($order->transaction_id !== null && $order->transaction_id !== '') {
            return (string) $order->transaction_id;
        }

        $fallback = $data['order_id'] ?? $data['id'] ?? '';

        return (string) $fallback;
    }

    /**
     * Build HMAC string from webhook transaction data
     */
    private function buildHmacStringForWebhook(array $data): string
    {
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
            $value = $this->getNestedValue($data, $key);
            $concatenated .= $this->convertValueToString($value);
        }

        return $concatenated;
    }

    /**
     * Build HMAC string from callback redirect data
     */
    private function buildHmacStringForCallback(array $data): string
    {
        // Keys for callback redirect as per Paymob documentation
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
            'order',
            'owner',
            'pending',
            'source_data_pan',
            'source_data_sub_type',
            'source_data_type',
            'success',
        ];

        $concatenated = '';
        foreach ($keys as $key) {
            $value = $data[$key] ?? '';
            $concatenated .= $this->convertValueToString($value);
        }

        return $concatenated;
    }

    /**
     * Get nested value from array using dot notation
     */
    private function getNestedValue(array $data, string $key): mixed
    {
        $keys = explode('.', $key);
        $value = $data;

        foreach ($keys as $k) {
            if (isset($value[$k])) {
                $value = $value[$k];
            } else {
                return '';
            }
        }

        return $value;
    }

    /**
     * Convert value to string for HMAC calculation
     */
    private function convertValueToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return '';
        }

        return (string) $value;
    }

    /**
     * Determine payment status based on transaction flags
     */
    private function determinePaymentStatus(bool $success, bool $pending, bool $isRefunded, bool $isVoided): string
    {
        if ($isRefunded) {
            return 'refunded';
        }

        if ($isVoided) {
            return 'failed';
        }

        if ($success && ! $pending) {
            return 'completed';
        }

        if ($pending) {
            return 'processing';
        }

        return 'failed';
    }

    /**
     * Convert amount to smallest currency unit (cents/piasters)
     */
    private function convertToSmallestUnit(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * Generate unique merchant order ID
     */
    private function generateMerchantOrderId(Order $order): string
    {
        return 'ORD_'.$order->order_number.'_'.time();
    }

    /**
     * Prepare billing data with required fields
     */
    private function prepareBillingData(array $billingData): array
    {
        return [
            'first_name' => $billingData['first_name'] ?? 'NA',
            'last_name' => $billingData['last_name'] ?? 'NA',
            'email' => $billingData['email'] ?? 'customer@example.com',
            'phone_number' => $billingData['phone_number'] ?? '+201000000000',
            'apartment' => $billingData['apartment'] ?? 'NA',
            'floor' => $billingData['floor'] ?? 'NA',
            'street' => $billingData['street'] ?? 'NA',
            'building' => $billingData['building'] ?? 'NA',
            'city' => $billingData['city'] ?? 'Cairo',
            'country' => $billingData['country'] ?? 'EG',
            'postal_code' => $billingData['postal_code'] ?? 'NA',
        ];
    }
}
