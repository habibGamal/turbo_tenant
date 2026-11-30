<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;

/**
 * Reports whether online/gateway payment methods are available for order placement.
 * Tag: 'order.payment.availability'
 */
interface OnlinePaymentAvailability extends PluginContribution
{
    public function isOnlinePaymentEnabled(): bool;
}
