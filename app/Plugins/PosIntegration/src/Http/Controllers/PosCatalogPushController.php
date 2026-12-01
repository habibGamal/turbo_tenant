<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Plugins\PosIntegration\src\Http\Requests\PosCatalogPushRequest;
use App\Plugins\PosIntegration\src\Services\PosCatalogPushReceiver;
use Illuminate\Http\JsonResponse;

/** POS → website: price and on/off of POS items (ADR 0003). */
final class PosCatalogPushController extends Controller
{
    public function __invoke(PosCatalogPushRequest $request, PosCatalogPushReceiver $receiver): JsonResponse
    {
        /** @var list<array{productRef: string, price?: float|int|string|null, isActive?: bool|null}> $items */
        $items = $request->validated('items');

        return response()->json(['message' => 'تم تحديث المنتجات'] + $receiver->apply($items));
    }
}
