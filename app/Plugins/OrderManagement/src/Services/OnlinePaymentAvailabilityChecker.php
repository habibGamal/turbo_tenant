<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Services;

use App\Core\Plugins\Services\PluginContributions;
use App\Plugins\OrderManagement\src\Contracts\OnlinePaymentAvailability;

final class OnlinePaymentAvailabilityChecker
{
    public function __construct(
        private readonly PluginContributions $contributions,
    ) {}

    public function isAvailable(): bool
    {
        /** @var list<OnlinePaymentAvailability> $providers */
        $providers = $this->contributions->active('order.payment.availability');

        if ($providers === []) {
            return false;
        }

        foreach ($providers as $provider) {
            if (! $provider->isOnlinePaymentEnabled()) {
                return false;
            }
        }

        return true;
    }
}
