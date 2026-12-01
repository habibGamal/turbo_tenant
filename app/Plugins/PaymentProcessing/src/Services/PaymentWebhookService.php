<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Services;

use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentGatewayInterface;
use App\Plugins\PaymentProcessing\src\Contracts\PaymentWebhookServiceInterface;
use App\Plugins\PaymentProcessing\src\DTOs\GatewayWebhookData;
use App\Plugins\PaymentProcessing\src\DTOs\WebhookResult;
use App\Plugins\PaymentProcessing\src\Models\PaymentEvent;
use Illuminate\Support\Facades\Log;

final readonly class PaymentWebhookService implements PaymentWebhookServiceInterface
{
    public function __construct(
        private PaymentStateMachine $stateMachine
    ) {}

    public function handleWebhook(array $webhookData, string $signature, PaymentGatewayInterface $gateway): WebhookResult
    {
        $gatewayId = $gateway->getGatewayId();

        if (! $gateway->validateHmac($webhookData, $signature)) {
            Log::warning('Payment webhook signature invalid', [
                'gateway' => $gatewayId,
                'result' => 'invalid_signature',
            ]);

            return WebhookResult::failed('Invalid webhook signature');
        }

        $processedData = $gateway->processWebhook($webhookData);
        $transactionId = $processedData->transactionId;
        $merchantOrderId = $processedData->merchantOrderId;
        $targetStatus = $processedData->paymentStatus !== '' ? $processedData->paymentStatus : PaymentStatus::PENDING->value;
        $eventType = isset($webhookData['type']) || isset($webhookData['event'])
            ? (string) ($webhookData['type'] ?? $webhookData['event'])
            : null;

        if ($this->isDuplicate($gatewayId, $transactionId)) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'duplicate', 'info', 'webhook');

            $order = $this->findOrder($merchantOrderId);

            return WebhookResult::success($order, $processedData, duplicate: true);
        }

        $order = $this->findOrder($merchantOrderId);
        if (! $order) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'order_not_found', 'warning', 'webhook');

            return WebhookResult::failed('Order not found');
        }

        return $this->applyProcessedData($order, $processedData, $gateway, $eventType, 'webhook');
    }

    public function applyInquiry(Order $order, GatewayWebhookData $processedData, PaymentGatewayInterface $gateway): WebhookResult
    {
        $gatewayId = $gateway->getGatewayId();
        $transactionId = $processedData->transactionId;
        $merchantOrderId = $processedData->merchantOrderId !== ''
            ? $processedData->merchantOrderId
            : (string) ($order->merchant_order_id ?? '');

        if ($order->payment_status instanceof PaymentStatus && $order->payment_status->isFinal()) {
            $this->logResult(
                $gatewayId,
                $merchantOrderId,
                $transactionId,
                $order->payment_status->value,
                'ignored_final',
                'info',
                'inquiry'
            );

            return WebhookResult::success($order, $processedData);
        }

        return $this->applyProcessedData($order, $processedData, $gateway, 'INQUIRY', 'inquiry');
    }

    private function applyProcessedData(
        Order $order,
        GatewayWebhookData $processedData,
        PaymentGatewayInterface $gateway,
        ?string $eventType,
        string $source
    ): WebhookResult {
        $gatewayId = $gateway->getGatewayId();
        $transactionId = $processedData->transactionId;
        $merchantOrderId = $processedData->merchantOrderId !== ''
            ? $processedData->merchantOrderId
            : (string) ($order->merchant_order_id ?? '');
        $targetStatus = $processedData->paymentStatus !== '' ? $processedData->paymentStatus : PaymentStatus::PENDING->value;
        $amountCents = $processedData->amountCents;
        $currency = $processedData->currency;

        if ($this->isDuplicate($gatewayId, $transactionId)) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'duplicate', 'info', $source);

            return WebhookResult::success($order, $processedData, duplicate: true);
        }

        if (! $this->amountMatches($order, $amountCents)) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'amount_mismatch', 'warning', $source);

            return WebhookResult::failed('Amount mismatch');
        }

        if (! $this->currencyMatches($gateway, $currency)) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'currency_mismatch', 'warning', $source);

            return WebhookResult::failed('Currency mismatch');
        }

        if ($source === 'inquiry' && $targetStatus === PaymentStatus::PENDING->value) {
            $this->logResult($gatewayId, $merchantOrderId, $transactionId, $targetStatus, 'pending', 'info', $source);

            return WebhookResult::success($order->fresh() ?? $order, $processedData);
        }

        $extraAttributes = [
            'payment_data' => $this->mergePaymentData($order, $processedData->paymentData, $source, $targetStatus),
        ];

        if ($transactionId !== '') {
            $extraAttributes['transaction_id'] = $transactionId;
        }

        $transitioned = $this->stateMachine->transition(
            $order,
            $targetStatus,
            $extraAttributes,
            $gatewayId
        );

        $eventResult = $transitioned ? $targetStatus : 'ignored_transition';
        $this->recordEvent($gatewayId, $transactionId, $merchantOrderId, $eventType, $amountCents, $eventResult);

        $freshOrder = $order->fresh() ?? $order;
        $finalStatus = $freshOrder->payment_status instanceof PaymentStatus
            ? $freshOrder->payment_status->value
            : (string) ($freshOrder->payment_status ?? $targetStatus);

        $this->logResult($gatewayId, $merchantOrderId, $transactionId, $finalStatus, $transitioned ? 'success' : 'ignored_transition', 'info', $source);

        return WebhookResult::success($freshOrder, $processedData);
    }

    /**
     * @return array<string, mixed>|string|null
     */
    private function mergePaymentData(Order $order, ?string $newPaymentData, string $source, string $targetStatus): array|string|null
    {
        $existing = is_array($order->payment_data) ? $order->payment_data : [];
        $decoded = null;

        if ($newPaymentData !== null && $newPaymentData !== '') {
            $parsed = json_decode($newPaymentData, true);
            $decoded = is_array($parsed) ? $parsed : null;
        }

        if ($existing === [] && $decoded === null) {
            return $newPaymentData;
        }

        $merged = array_merge($existing, $decoded ?? []);
        if ($targetStatus === PaymentStatus::COMPLETED->value) {
            $merged['confirmation_source'] = $source;
        }

        return $merged;
    }

    private function isDuplicate(string $gatewayId, string $transactionId): bool
    {
        if ($transactionId === '') {
            return false;
        }

        return PaymentEvent::where('gateway', $gatewayId)
            ->where('transaction_id', $transactionId)
            ->exists();
    }

    private function findOrder(string $merchantOrderId): ?Order
    {
        if ($merchantOrderId === '') {
            return null;
        }

        return Order::where('merchant_order_id', $merchantOrderId)->first();
    }

    private function amountMatches(Order $order, int $webhookAmountCents): bool
    {
        $expectedAmountCents = (int) round(((float) $order->total) * 100);

        return $webhookAmountCents === $expectedAmountCents;
    }

    private function currencyMatches(PaymentGatewayInterface $gateway, string $webhookCurrency): bool
    {
        if ($webhookCurrency === '') {
            return true;
        }

        return mb_strtoupper($webhookCurrency) === mb_strtoupper($gateway->getCurrency());
    }

    private function recordEvent(
        string $gatewayId,
        string $transactionId,
        string $merchantOrderId,
        ?string $eventType,
        int $amountCents,
        string $result
    ): void {
        if ($transactionId === '') {
            return;
        }

        PaymentEvent::create([
            'gateway' => $gatewayId,
            'transaction_id' => $transactionId,
            'merchant_order_id' => $merchantOrderId,
            'event_type' => $eventType,
            'amount_cents' => $amountCents,
            'result' => $result,
        ]);
    }

    /**
     * @return array{gateway: string, merchant_order_id: string, transaction_id: string, status: string, result: string, source: string}
     */
    private function buildLogContext(
        string $gateway,
        string $merchantOrderId,
        string $transactionId,
        string $status,
        string $result,
        string $source
    ): array {
        return [
            'gateway' => $gateway,
            'merchant_order_id' => $merchantOrderId,
            'transaction_id' => $transactionId,
            'status' => $status,
            'result' => $result,
            'source' => $source,
        ];
    }

    private function logResult(
        string $gateway,
        string $merchantOrderId,
        string $transactionId,
        string $status,
        string $result,
        string $level = 'info',
        string $source = 'webhook'
    ): void {
        $context = $this->buildLogContext($gateway, $merchantOrderId, $transactionId, $status, $result, $source);

        if ($level === 'warning') {
            Log::warning("Payment {$source} {$result}", $context);
        } else {
            Log::info("Payment {$source} {$result}", $context);
        }
    }
}
