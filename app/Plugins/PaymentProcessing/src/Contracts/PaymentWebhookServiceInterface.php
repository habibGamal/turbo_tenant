<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Contracts;

use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\DTOs\GatewayWebhookData;
use App\Plugins\PaymentProcessing\src\DTOs\WebhookResult;

interface PaymentWebhookServiceInterface
{
    /**
     * Handle webhook notification from payment gateway.
     *
     * @param  array<string, mixed>  $webhookData
     */
    public function handleWebhook(array $webhookData, string $signature, PaymentGatewayInterface $gateway): WebhookResult;

    /**
     * Apply a server-to-server payment inquiry result through the same state machine and audit path as webhooks.
     */
    public function applyInquiry(Order $order, GatewayWebhookData $processedData, PaymentGatewayInterface $gateway): WebhookResult;
}
