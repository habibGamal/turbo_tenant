<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Services;

use App\Core\Contracts\SettingsRepository;
use App\Plugins\OrderManagement\src\Contracts\OnlinePaymentAvailability;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;

final class PaymentProcessingOnlineAvailability implements OnlinePaymentAvailability
{
    public function __construct(
        private readonly SettingsRepository $settingService,
    ) {}

    public function pluginId(): string
    {
        return 'payment-processing';
    }

    public function isOnlinePaymentEnabled(): bool
    {
        return (bool) $this->settingService->get(PaymentSettingKey::ONLINE_PAYMENTS_ENABLED, true);
    }
}
