<?php

declare(strict_types=1);

namespace App\Plugins\PaymentProcessing\src\Filament\Contributors;

use App\Core\Plugins\Services\PluginManager;
use App\Plugins\OrderManagement\src\Contracts\OrderViewHeaderActionContributor;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PaymentProcessing\src\DTOs\PaymentProcessingConfig;
use App\Plugins\PaymentProcessing\src\Services\PaymentInquiryService;
use App\Plugins\PaymentProcessing\src\Services\PaymobService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

final class PaymobCheckPaymentActionContributor implements OrderViewHeaderActionContributor
{
    public function pluginId(): string
    {
        return 'payment-processing';
    }

    /**
     * @return array<Action>
     */
    public function actions(): array
    {
        return [
            Action::make('check_payment')
                ->label('تحقق من الدفع')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->color('info')
                ->authorize(fn (): bool => $this->isAuthorized())
                ->visible(fn (Order $record): bool => $this->isVisibleFor($record))
                ->action(function (Order $record, mixed $livewire): void {
                    $outcome = app(PaymentInquiryService::class)->inquireOrder($record, respectCooldown: false);
                    $record->refresh();

                    $notification = Notification::make();
                    match ($outcome->status) {
                        'confirmed' => $notification->success()->title('تم تأكيد الدفع وإرسال الطلب.'),
                        'pending' => $notification->warning()->title('لم يكتمل الدفع بعد لدى Paymob.'),
                        'failed' => $notification->danger()->title('تم رفض الدفع لدى Paymob.'),
                        'already_final' => $record->payment_status === PaymentStatus::COMPLETED
                            ? $notification->success()->title('تم تأكيد الدفع وإرسال الطلب.')
                            : $notification->warning()->title('لم يكتمل الدفع بعد لدى Paymob.'),
                        default => $notification->danger()->title('تعذر الاستعلام من Paymob، حاول لاحقاً.'),
                    };
                    $notification->send();

                    if (is_object($livewire) && method_exists($livewire, 'refreshPosDelivery')) {
                        $livewire->refreshPosDelivery();
                    }
                }),
        ];
    }

    private function isAuthorized(): bool
    {
        return tenancy()->initialized
            && app(PluginManager::class)->isPluginActive($this->pluginId())
            && (bool) (Filament::auth()->user()?->getAttributes()['is_admin'] ?? false);
    }

    private function isVisibleFor(Order $record): bool
    {
        if (! $this->isAuthorized()) {
            return false;
        }

        $paymentMethod = $record->payment_method;
        $isOnline = $paymentMethod instanceof PaymentMethod
            ? $paymentMethod->requiresOnlinePayment()
            : (PaymentMethod::tryFrom((string) $paymentMethod)?->requiresOnlinePayment() ?? false);

        if (! $isOnline) {
            return false;
        }

        $paymentStatus = $record->payment_status;
        $isFinal = $paymentStatus instanceof PaymentStatus
            ? $paymentStatus->isFinal()
            : (PaymentStatus::tryFrom((string) $paymentStatus)?->isFinal() ?? false);

        if ($isFinal) {
            return false;
        }

        $paymentData = is_array($record->payment_data) ? $record->payment_data : [];
        $orderGateway = $paymentData['gateway'] ?? null;

        if (is_string($orderGateway) && $orderGateway !== '') {
            return $orderGateway === PaymobService::ID;
        }

        return app(PaymentProcessingConfig::class)->activeGateway === PaymobService::ID;
    }
}
