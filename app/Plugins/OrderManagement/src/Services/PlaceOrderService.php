<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Services;

use App\Models\User;
use App\Plugins\CartEngine\src\DTOs\CartLine;
use App\Plugins\CartEngine\src\Services\Contracts\CartServiceInterface;
use App\Plugins\OrderManagement\src\DTOs\OrderPlacementResult;
use App\Plugins\OrderManagement\src\DTOs\PlaceOrderData;
use App\Plugins\OrderManagement\src\Enums\PaymentMethod;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Events\OrderCreated;
use App\Plugins\OrderManagement\src\Events\OrderFinalized;
use App\Plugins\OrderManagement\src\Exceptions\OrderValidationException;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Pipelines\Context\OrderValidationContext;
use App\Plugins\OrderManagement\src\Pipelines\Context\PricingCalculationContext;
use App\Plugins\OrderManagement\src\Pipelines\OrderValidationPipeline;
use App\Plugins\OrderManagement\src\Pipelines\PricingCalculationPipeline;
use App\Plugins\OrderManagement\src\Services\Contracts\OrderPaymentDispatcherInterface;
use App\Plugins\OrderManagement\src\Services\Contracts\OrderRepositoryInterface;
use App\Plugins\OrderManagement\src\Services\Contracts\PlaceOrderServiceInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PlaceOrderService implements PlaceOrderServiceInterface
{
    public function __construct(
        private CartServiceInterface $cartService,
        private OrderValidationPipeline $validationPipeline,
        private PricingCalculationPipeline $pricingPipeline,
        private OrderRepositoryInterface $orderRepository,
        private OrderPaymentDispatcherInterface $paymentDispatcher
    ) {}

    public function placeOrder(PlaceOrderData $data): OrderPlacementResult
    {
        $cartUser = $data->user instanceof User && ! $data->isGuest() ? $data->user : null;

        try {
            if ($data->idempotencyKey !== null) {
                $existingOrder = $this->orderRepository->findByIdempotencyKeyForCustomer(
                    $data->idempotencyKey,
                    $data->user,
                );

                if ($existingOrder !== null) {
                    return $this->buildIdempotentReplayResult($existingOrder);
                }
            }

            // Distinguish an empty cart at entry ("Cart is empty") from a cart
            // emptied while waiting for the row lock ("تم تقديم هذا الطلب بالفعل.").
            $initialLines = $this->cartService->getLines($cartUser);
            if ($initialLines === []) {
                if ($data->idempotencyKey !== null) {
                    $existingOrder = $this->orderRepository->findByIdempotencyKeyForCustomer(
                        $data->idempotencyKey,
                        $data->user,
                    );

                    if ($existingOrder !== null) {
                        return $this->buildIdempotentReplayResult($existingOrder);
                    }
                }

                $this->validationPipeline->process(new OrderValidationContext($data, []));
            }

            try {
                /** @var array{order: Order, lines: list<CartLine>, validationContext: OrderValidationContext}|OrderPlacementResult $transactionResult */
                $transactionResult = DB::transaction(function () use ($data, $cartUser): array|OrderPlacementResult {
                    $lines = $this->cartService->lockAndGetLines($cartUser);

                    if ($lines === []) {
                        if ($data->idempotencyKey !== null) {
                            $existingOrder = $this->orderRepository->findByIdempotencyKeyForCustomer(
                                $data->idempotencyKey,
                                $data->user,
                                lockForUpdate: true,
                            );

                            if ($existingOrder !== null) {
                                return $this->buildIdempotentReplayResult($existingOrder);
                            }
                        }

                        throw OrderValidationException::withMessage('تم تقديم هذا الطلب بالفعل.');
                    }

                    $validationContext = new OrderValidationContext($data, $lines);
                    $validationContext = $this->validationPipeline->process($validationContext);

                    $pricingContext = new PricingCalculationContext(
                        data: $data,
                        lines: $lines,
                        attributes: $validationContext->attributes()
                    );
                    $pricingContext = $this->pricingPipeline->process($pricingContext);
                    $totals = $pricingContext->toOrderTotals();

                    $order = $this->orderRepository->createOrderWithItems(
                        data: $data,
                        lines: $lines,
                        totals: $totals,
                        validationContext: $validationContext
                    );

                    return [
                        'order' => $order,
                        'lines' => $lines,
                        'validationContext' => $validationContext,
                    ];
                });
            } catch (UniqueConstraintViolationException) {
                if ($data->idempotencyKey !== null) {
                    $existingOrder = $this->orderRepository->findByIdempotencyKeyForCustomer(
                        $data->idempotencyKey,
                        $data->user,
                    );

                    if ($existingOrder !== null) {
                        return $this->buildIdempotentReplayResult($existingOrder);
                    }
                }

                return OrderPlacementResult::failure('تم تقديم هذا الطلب بالفعل.');
            }

            if ($transactionResult instanceof OrderPlacementResult) {
                return $transactionResult;
            }

            $order = $transactionResult['order'];
            $lines = $transactionResult['lines'];
            $validationContext = $transactionResult['validationContext'];

            OrderCreated::dispatch($order, $validationContext);

            if (! $data->paymentMethod->requiresOnlinePayment()) {
                $finalizedOrder = $this->orderRepository->finalizeOfflineOrder($order);
                OrderFinalized::dispatch($finalizedOrder);

                return OrderPlacementResult::success(
                    order: $finalizedOrder,
                    requiresPayment: false
                );
            }

            $paymentResult = $this->paymentDispatcher->dispatchPayment($order, $data);
            if ($paymentResult->isSuccessful() && ! empty($paymentResult->checkoutUrl)) {
                $this->cartService->removePurchasedLines($cartUser, $lines);
            }

            return $paymentResult;
        } catch (OrderValidationException $e) {
            return OrderPlacementResult::failure($e->getMessage());
        } catch (Throwable $e) {
            Log::error('Failed to place order', [
                'user_id' => $data->isGuest() ? 'guest' : ($data->user->id ?? 'unknown'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return OrderPlacementResult::failure('Failed to place order');
        }
    }

    private function buildIdempotentReplayResult(Order $order): OrderPlacementResult
    {
        $paymentMethod = $order->payment_method instanceof PaymentMethod
            ? $order->payment_method
            : PaymentMethod::tryFrom((string) $order->payment_method);

        if ($paymentMethod === null || ! $paymentMethod->requiresOnlinePayment()) {
            return OrderPlacementResult::success(
                order: $order,
                requiresPayment: false,
            );
        }

        $paymentStatus = $order->payment_status instanceof PaymentStatus
            ? $order->payment_status
            : PaymentStatus::tryFrom((string) $order->payment_status);

        if ($paymentStatus === PaymentStatus::COMPLETED || $paymentStatus === PaymentStatus::PROCESSING) {
            return OrderPlacementResult::success(
                order: $order,
                requiresPayment: false,
            );
        }

        $checkoutUrl = is_array($order->payment_data) ? ($order->payment_data['checkout_url'] ?? null) : null;
        if (is_string($checkoutUrl) && $checkoutUrl !== '') {
            return OrderPlacementResult::success(
                order: $order,
                requiresPayment: true,
                checkoutUrl: $checkoutUrl,
            );
        }

        return OrderPlacementResult::success(
            order: $order,
            requiresPayment: false,
        );
    }
}
