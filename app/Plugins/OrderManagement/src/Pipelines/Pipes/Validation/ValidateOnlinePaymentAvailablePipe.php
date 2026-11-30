<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Pipelines\Pipes\Validation;

use App\Plugins\OrderManagement\src\Exceptions\OrderValidationException;
use App\Plugins\OrderManagement\src\Pipelines\Context\OrderValidationContext;
use App\Plugins\OrderManagement\src\Pipelines\Contracts\OrderValidationPipeInterface;
use App\Plugins\OrderManagement\src\Services\OnlinePaymentAvailabilityChecker;
use Closure;

final class ValidateOnlinePaymentAvailablePipe implements OrderValidationPipeInterface
{
    public function __construct(
        private readonly OnlinePaymentAvailabilityChecker $availabilityChecker,
    ) {}

    public function handle(OrderValidationContext $context, Closure $next): mixed
    {
        if ($context->data->paymentMethod->requiresOnlinePayment() && ! $this->availabilityChecker->isAvailable()) {
            throw OrderValidationException::withMessage('الدفع الإلكتروني غير متاح حالياً.');
        }

        return $next($context);
    }
}
