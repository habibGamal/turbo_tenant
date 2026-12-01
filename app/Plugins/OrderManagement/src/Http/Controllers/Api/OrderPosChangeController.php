<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Plugins\OrderManagement\src\Http\Requests\OrderPosReturnRequest;
use App\Plugins\OrderManagement\src\Http\Requests\OrderPosUpdateRequest;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Services\OrderPosChangeService;
use Illuminate\Http\JsonResponse;

/**
 * POS → website updates after accept (ADR 0001, ADR 0002). Same answers as /api/order-status:
 * JSON 404 for an unknown order, 409 when the change does not fit the order, 200 otherwise
 * (also when the same change was already received).
 */
final class OrderPosChangeController extends Controller
{
    public function __construct(
        private readonly OrderPosChangeService $changes,
    ) {}

    public function storeReturn(OrderPosReturnRequest $request): JsonResponse
    {
        $order = $this->findOrder((string) $request->validated('orderNumber'));
        if ($order === null) {
            return $this->notFound();
        }

        /** @var array{returnId: string, type: string, refundAmount: float|int|string, lines?: list<array<string, mixed>>} $data */
        $data = $request->validated();
        $result = $this->changes->applyReturn($order, $data, $request->ip());

        return $this->answer($result, 'تم تسجيل المرتجع');
    }

    public function storeUpdate(OrderPosUpdateRequest $request): JsonResponse
    {
        $order = $this->findOrder((string) $request->validated('orderNumber'));
        if ($order === null) {
            return $this->notFound();
        }

        /** @var array{updateId: string, subTotal: float|int|string, discount: float|int|string, total: float|int|string, lines?: list<array<string, mixed>>} $data */
        $data = $request->validated();
        $result = $this->changes->applyUpdate($order, $data);

        return $this->answer($result, 'تم تحديث الطلب');
    }

    private function findOrder(string $orderNumber): ?Order
    {
        return Order::query()->where('order_number', $orderNumber)->first();
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'الطلب غير موجود'], 404);
    }

    /**
     * @param  array{applied: bool, error: ?string}  $result
     */
    private function answer(array $result, string $okMessage): JsonResponse
    {
        if ($result['error'] !== null) {
            return response()->json(['message' => $result['error']], 409);
        }

        return response()->json([
            'message' => $okMessage,
            'already_received' => ! $result['applied'],
        ]);
    }
}
