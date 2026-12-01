<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Contracts;

use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\DTOs\GatewayWebhookData;

interface PaymentInquiryGatewayInterface
{
    /**
     * Determine whether this gateway has the credentials and order metadata required to inquire.
     */
    public function canInquire(Order $order): bool;

    /**
     * Query the payment gateway server-to-server for the current state of an order's payment.
     * Returns null when the inquiry could not be completed (network error, 5xx, missing credentials/reference).
     */
    public function inquire(Order $order): ?GatewayWebhookData;
}
