<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\DTOs;

use App\Plugins\OrderManagement\src\Models\Order;

final readonly class PaymentInquiryOutcome
{
    public function __construct(
        public string $status,
        public ?Order $order = null,
        public ?WebhookResult $webhookResult = null,
    ) {}
}
