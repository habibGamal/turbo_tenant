<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Pipelines\Pipes\Validation;

use App\Plugins\CartEngine\src\DTOs\CartLine;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\OrderManagement\src\Exceptions\OrderValidationException;
use App\Plugins\OrderManagement\src\Pipelines\Context\OrderValidationContext;
use App\Plugins\OrderManagement\src\Pipelines\Contracts\OrderValidationPipeInterface;
use Closure;

/**
 * A product's minimum order quantity is also checked when the order is placed,
 * because the minimum may have been raised after the item went into the cart.
 */
final class ValidateMinimumQuantityPipe implements OrderValidationPipeInterface
{
    public function handle(OrderValidationContext $context, Closure $next): mixed
    {
        $productLines = array_filter(
            $context->lines,
            fn (CartLine $line): bool => $line->productId !== null && ! $line->sellByWeight,
        );

        if ($productLines !== []) {
            $products = Product::query()
                ->whereIn('id', array_map(fn (CartLine $line): int => (int) $line->productId, $productLines))
                ->get()
                ->keyBy('id');

            foreach ($productLines as $line) {
                $product = $products->get($line->productId);

                if ($product !== null && $line->quantity < $product->minimumOrderQuantity()) {
                    throw OrderValidationException::withMessage(
                        "الحد الأدنى لطلب «{($product->name_ar ?: $product->name)}» هو {$product->minimumOrderQuantity()}.",
                    );
                }
            }
        }

        return $next($context);
    }
}
